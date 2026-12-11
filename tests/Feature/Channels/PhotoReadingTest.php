<?php

use Anthropic\Client;
use App\Jobs\ProcessMetaWebhook;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Services\Catalog\ProductPhotoMatcher;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/*
| A buyer's photo or screenshot whose fingerprint matches no product photo is looked at by Claude: it says what the
| picture shows and which catalog product it is. Claude's API is faked: each test decides its answers.
*/

/**
 * Claude answers with these JSON bodies, in order. Returns the requests the app sent it.
 *
 * @param  list<array<string, mixed>>  $answers
 */
function claudeSees(array $answers): ArrayObject
{
    $requests = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler(array_map(fn (array $answer): Response => new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_'.uniqid(),
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-sonnet-5-5',
        'content' => [['type' => 'text', 'text' => json_encode($answer, JSON_UNESCAPED_UNICODE)]],
        'stop_reason' => 'end_turn',
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 2000, 'output_tokens' => 60],
    ])), $answers)));
    $stack->push(Middleware::history($requests));

    config(['services.anthropic.api_key' => 'test-key']);
    app()->instance(Client::class, new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]));

    return $requests;
}

/**
 * @return array<string, mixed>
 */
function sentToClaude(ArrayObject $requests, int $index): array
{
    return json_decode((string) $requests[$index]['request']->getBody(), true);
}

/**
 * A picture with its own pattern (different seeds look different to the fingerprint).
 */
function patternPicture(int $seed): string
{
    $image = imagecreatetruecolor(480, 480);
    mt_srand($seed);

    for ($i = 0; $i < 14; $i++) {
        $color = imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
        $x = mt_rand(0, 480);
        $y = mt_rand(0, 480);
        imagefilledrectangle($image, $x, $y, $x + mt_rand(40, 240), $y + mt_rand(40, 240), $color);
    }

    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/**
 * A shop with a photographed dress (in stock in M) and bag.
 *
 * @return array{0: Shop, 1: ChannelConnection, 2: Product, 3: Product}
 */
function shopWithPhotos(bool $aiReplies = false): array
{
    [, $shop] = ownerWithShop();
    $shop->update(['settings' => ['type' => 'clothing', 'ai_replies' => $aiReplies, 'payment_methods' => ['cod']]]);
    $connection = ChannelConnection::factory()->create(['shop_id' => $shop->id]);

    [$dress, $bag] = inShop($shop, function () use ($shop): array {
        Storage::put('products/dress.png', patternPicture(1));
        $dress = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Black evening dress', 'sell_price' => 12000, 'image_path' => 'products/dress.png']);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $dress->id, 'size' => 'M', 'color' => null, 'stock_qty' => 3]);
        Storage::put('products/bag.png', patternPicture(2));
        $bag = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Leather bag', 'sell_price' => 9000, 'image_path' => 'products/bag.png']);
        Product::query()->each(fn (Product $product) => app(ProductPhotoMatcher::class)->remember($product));

        return [$dress->fresh(), $bag->fresh()];
    });

    return [$shop, $connection, $dress, $bag];
}

function buyerSendsPicture(ChannelConnection $connection, string $text = ''): void
{
    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => 'igsid-1'], 'recipient' => ['id' => $connection->external_id], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => 'm_'.fake()->uuid(), 'text' => $text, 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example.com/screen.jpg']]]],
        ]]]],
    ]);
}

beforeEach(function () {
    Notification::fake();
    Storage::fake(config('filesystems.default'));
    config(['businessos.assistant.reply_delay' => 0]);
});

it('recognises the product in a screenshot the fingerprint cannot match, comparing it with the catalog photos', function () {
    [$shop, $connection, $dress] = shopWithPhotos();
    Http::fake([
        'cdn.example.com/*' => Http::response(patternPicture(99), 200, ['Content-Type' => 'image/png']),
        'graph.facebook.com/*' => Http::response([]),
    ]);
    $requests = claudeSees([['seen' => 'Screenshot of an Instagram post: a black evening dress, "Black evening dress 120 ₾".', 'items' => [['description' => 'black evening dress', 'productId' => $dress->id]]]]);

    buyerSendsPicture($connection, 'ეს გაქვთ?');

    $message = inShop($shop, fn () => ChatConversation::sole()->messages[0]);
    expect($message['productIds'])->toBe([$dress->id])
        ->and($message['matchedBy'])->toBe('photo')
        ->and($message['seen'])->toContain('black evening dress');

    $request = sentToClaude($requests, 0);
    $content = $request['messages'][0]['content'];
    $images = array_values(array_filter($content, fn (array $block): bool => $block['type'] === 'image'));
    $texts = implode("\n", array_column(array_filter($content, fn (array $block): bool => $block['type'] === 'text'), 'text'));

    expect($request['model'])->toBe('claude-haiku-5-5')
        ->and($images)->toHaveCount(3) // the buyer's picture and both catalog photos
        ->and($images[0]['source']['media_type'])->toBe('image/jpeg')
        ->and($texts)->toContain("#{$dress->id} Black evening dress")
        ->toContain('Catalog photo of #')
        ->toContain('The buyer wrote with it: "ეს გაქვთ?"');
});

it('drops products Claude names that are not in the catalog, and keeps what the picture shows', function () {
    [$shop, $connection] = shopWithPhotos();
    Http::fake([
        'cdn.example.com/*' => Http::response(patternPicture(99), 200, ['Content-Type' => 'image/png']),
        'graph.facebook.com/*' => Http::response([]),
    ]);
    claudeSees([['seen' => 'A photo of white sneakers.', 'items' => [['description' => 'white sneakers', 'productId' => 999999]]]]);

    buyerSendsPicture($connection);

    $message = inShop($shop, fn () => ChatConversation::sole()->messages[0]);
    expect($message)->not->toHaveKey('productIds')
        ->and($message)->not->toHaveKey('matchedBy')
        ->and($message['seen'])->toBe('A photo of white sneakers.');
});

it('does not ask Claude about a photo the fingerprint already recognised', function () {
    [$shop, $connection, $dress] = shopWithPhotos();
    Http::fake([
        'cdn.example.com/*' => Http::response(patternPicture(1), 200, ['Content-Type' => 'image/png']),
        'graph.facebook.com/*' => Http::response([]),
    ]);
    $requests = claudeSees([]);

    buyerSendsPicture($connection);

    expect(inShop($shop, fn () => ChatConversation::sole()->messages[0]['productIds']))->toBe([$dress->id])
        ->and($requests)->toHaveCount(0);
});

it('tells the reply assistant what the picture shows, with the recognised product’s stock', function () {
    [$shop, $connection, $dress] = shopWithPhotos(aiReplies: true);
    Http::fake([
        'cdn.example.com/*' => Http::response(patternPicture(99), 200, ['Content-Type' => 'image/png']),
        'graph.facebook.com/*/messages' => Http::response(['message_id' => 'm_out']),
        'graph.facebook.com/*' => Http::response([]),
    ]);
    $requests = claudeSees([
        ['seen' => 'Screenshot of a black evening dress on Instagram.', 'items' => [['description' => 'black evening dress', 'productId' => $dress->id]]],
        ['reply' => 'კი, შავი საღამოს კაბა 120 ₾ ღირს, M ზომა გვაქვს', 'handoff' => 'none', 'order' => ['items' => [], 'phone' => null, 'city' => null, 'address' => null, 'delivery' => null, 'payment' => null]],
    ]);

    buyerSendsPicture($connection, 'ეს გაქვთ?');

    $reply = sentToClaude($requests, 1);
    expect($reply['messages'][0]['content'])
        ->toContain('[sent a image]')
        ->toContain('[it shows: Screenshot of a black evening dress on Instagram.]')
        ->toContain('[recognised product: Black evening dress]');
});

/**
 * A short mp4 showing each picture for two seconds, in order (needs ffmpeg).
 */
function videoShowing(string ...$pictures): string
{
    $directory = storage_path('framework/testing/video-'.uniqid());
    mkdir($directory, 0777, true);
    $inputs = [];
    $filters = '';

    foreach ($pictures as $index => $picture) {
        file_put_contents("{$directory}/{$index}.png", $picture);
        array_push($inputs, '-loop', '1', '-t', '2', '-i', "{$directory}/{$index}.png");
        $filters .= "[{$index}:v]";
    }

    $result = Process::run([
        (string) config('businessos.assistant.ffmpeg'), '-hide_banner', '-loglevel', 'error', '-y', ...$inputs,
        '-filter_complex', $filters.'concat=n='.count($pictures).':v=1:a=0,format=yuv420p', "{$directory}/clip.mp4",
    ]);
    $video = $result->successful() ? (string) file_get_contents("{$directory}/clip.mp4") : '';
    File::deleteDirectory($directory);

    return $video;
}

function buyerSendsVideo(ChannelConnection $connection, string $text = ''): void
{
    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => 'igsid-1'], 'recipient' => ['id' => $connection->external_id], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => 'm_'.fake()->uuid(), 'text' => $text, 'attachments' => [['type' => 'video', 'payload' => ['url' => 'https://cdn.example.com/clip.mp4']]]],
        ]]]],
    ]);
}

it('recognises the product a video shows from the product photos, free, and answers with its stock', function () {
    [$shop, $connection, $dress] = shopWithPhotos(aiReplies: true);
    $video = videoShowing(patternPicture(1), patternPicture(97));

    if ($video === '') {
        $this->markTestSkipped('ffmpeg is not installed');
    }

    Http::fake([
        'cdn.example.com/*' => Http::response($video, 200, ['Content-Type' => 'video/mp4']),
        'graph.facebook.com/*/messages' => Http::response(['message_id' => 'm_out']),
        'graph.facebook.com/*' => Http::response([]),
    ]);
    $requests = claudeSees([
        ['reply' => 'კი, შავი საღამოს კაბა გვაქვს M ზომაში, 120 ₾', 'handoff' => 'none', 'order' => ['items' => [], 'phone' => null, 'city' => null, 'address' => null, 'delivery' => null, 'payment' => null]],
    ]);

    buyerSendsVideo($connection, 'ეს გაქვთ?');

    $message = inShop($shop, fn () => ChatConversation::sole()->messages[0]);
    expect($message['productIds'])->toBe([$dress->id])
        ->and($message['matchedBy'])->toBe('video')
        ->and($message)->not->toHaveKey('seenItems');

    // Claude only wrote the reply (it never watched the video), with the product's sizes and stock from the catalog.
    expect($requests)->toHaveCount(1);
    $reply = sentToClaude($requests, 0);
    expect($reply['messages'][0]['content'])->toContain('[recognised product: Black evening dress]')
        ->and($reply['system'][0]['text'])->toContain('Black evening dress: 120 ₾ — Size M (only 3 left) in stock');
});

it('asks which one the buyer wants when a video shows several products', function () {
    [$shop, $connection, $dress, $bag] = shopWithPhotos(aiReplies: true);
    $video = videoShowing(patternPicture(1), patternPicture(2));

    if ($video === '') {
        $this->markTestSkipped('ffmpeg is not installed');
    }

    Http::fake([
        'cdn.example.com/*' => Http::response($video, 200, ['Content-Type' => 'video/mp4']),
        'graph.facebook.com/*/messages' => Http::response(['message_id' => 'm_out']),
        'graph.facebook.com/*' => Http::response([]),
    ]);
    $requests = claudeSees([
        ['reply' => 'რომელი გაინტერესებთ: შავი საღამოს კაბა თუ ტყავის ჩანთა?', 'handoff' => 'none', 'order' => ['items' => [], 'phone' => null, 'city' => null, 'address' => null, 'delivery' => null, 'payment' => null]],
    ]);

    buyerSendsVideo($connection, 'ფასი?');

    $message = inShop($shop, fn () => ChatConversation::sole()->messages[0]);
    expect($message['productIds'])->toBe([$dress->id, $bag->id])
        ->and($message['seenItems'])->toHaveCount(2);

    expect($requests)->toHaveCount(1);
    $reply = sentToClaude($requests, 0);
    expect($reply['messages'][0]['content'])
        ->toContain("it shows 2 different items: 1) the shop's Black evening dress; 2) the shop's Leather bag")
        ->and($reply['system'][0]['text'])->toContain('ask which one they want');
});

it('asks for the product’s name or a screenshot about a video showing none of the products, without asking Claude', function () {
    [$shop, $connection] = shopWithPhotos(aiReplies: true);
    $video = videoShowing(patternPicture(98), patternPicture(97));

    if ($video === '') {
        $this->markTestSkipped('ffmpeg is not installed');
    }

    Http::fake([
        'cdn.example.com/*' => Http::response($video, 200, ['Content-Type' => 'video/mp4']),
        'graph.facebook.com/*/messages' => Http::response(['message_id' => 'm_out']),
        'graph.facebook.com/*' => Http::response([]),
    ]);
    $requests = claudeSees([]);

    buyerSendsVideo($connection, 'ეს გაქვთ?');

    $sent = Http::recorded(fn ($request) => str_ends_with($request->url(), '/messages'))->map(fn ($pair) => $pair[0]['message']['text'])->values()->all();
    expect($requests)->toHaveCount(0)
        ->and($sent[0])->toContain('რომელი ნივთი ან მოდელი')->toContain('სქრინშოტი')
        ->and(inShop($shop, fn () => ChatConversation::sole()->messages[0]))->not->toHaveKey('productIds');
});
it('asks for a screenshot or the model instead of guessing at a video nothing recognised', function () {
    [$shop, $connection] = shopWithPhotos(aiReplies: true);
    Http::fake([
        'cdn.example.com/*' => Http::response('not really a video', 200, ['Content-Type' => 'video/mp4']),
        'graph.facebook.com/*/messages' => Http::response(['message_id' => 'm_out']),
        'graph.facebook.com/*' => Http::response([]),
    ]);
    $requests = claudeSees([]);

    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => 'igsid-1'], 'recipient' => ['id' => $connection->external_id], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => 'm_'.fake()->uuid(), 'text' => 'ეს გაქვთ?', 'attachments' => [['type' => 'video', 'payload' => ['url' => 'https://cdn.example.com/clip.mp4']]]],
        ]]]],
    ]);

    $sent = Http::recorded(fn ($request) => str_ends_with($request->url(), '/messages'))->map(fn ($pair) => $pair[0]['message']['text'])->values()->all();
    expect($requests)->toHaveCount(0)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->toContain('სქრინშოტი')
        ->and(inShop($shop, fn () => ChatConversation::sole()->handoff_reason))->toBeNull();
});

it('reads nothing without an Anthropic key', function () {
    [$shop, $connection] = shopWithPhotos();
    config(['services.anthropic.api_key' => null]);
    Http::fake([
        'cdn.example.com/*' => Http::response(patternPicture(99), 200, ['Content-Type' => 'image/png']),
        'graph.facebook.com/*' => Http::response([]),
    ]);

    buyerSendsPicture($connection);

    expect(inShop($shop, fn () => ChatConversation::sole()->messages[0]))->not->toHaveKey('seen');
});
