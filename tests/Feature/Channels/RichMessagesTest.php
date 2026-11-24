<?php

use App\Enums\HandoffReason;
use App\Jobs\ProcessMetaWebhook;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\User;
use App\Services\Catalog\ImageFingerprint;
use App\Services\Catalog\ProductPhotoMatcher;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Every kind of message a buyer sends: photos, story replies and mentions, shared posts, ads, and comments under posts.
*/

/**
 * A picture with its own pattern (different seeds look different to the fingerprint).
 */
function pictureBytes(int $seed, int $width = 480, int $height = 480, string $format = 'png'): string
{
    $image = imagecreatetruecolor($width, $height);
    mt_srand($seed);

    for ($i = 0; $i < 14; $i++) {
        $color = imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
        $x = mt_rand(0, $width);
        $y = mt_rand(0, $height);
        imagefilledrectangle($image, $x, $y, $x + mt_rand(40, $width / 2), $y + mt_rand(40, $height / 2), $color);
    }

    ob_start();
    $format === 'png' ? imagepng($image) : imagejpeg($image, null, 70);

    return (string) ob_get_clean();
}

/**
 * The same picture as a buyer would send it back: smaller and recompressed.
 */
function resent(string $bytes): string
{
    $image = imagecreatefromstring($bytes);
    $small = imagescale($image, 320);
    ob_start();
    imagejpeg($small, null, 60);

    return (string) ob_get_clean();
}

/**
 * @return array{0: User, 1: Shop, 2: ChannelConnection, 3: Product}
 */
function shopWithPhotographedProduct(ChannelProviderState $state = ChannelProviderState::Instagram): array
{
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true]]);
    $factory = ChannelConnection::factory()->state(['shop_id' => $shop->id]);
    $connection = ($state === ChannelProviderState::Facebook ? $factory->facebook() : $factory)->create();

    $product = inShop($shop, function () use ($shop): Product {
        Storage::put('products/dress.png', pictureBytes(1));
        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი საღამოს კაბა', 'sell_price' => 12000, 'image_path' => 'products/dress.png']);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => 'M', 'color' => null, 'stock_qty' => 3]);
        // Another product with a different photo, so a match has to be clear.
        Storage::put('products/bag.png', pictureBytes(2));
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'ტყავის ჩანთა', 'image_path' => 'products/bag.png']);
        Product::query()->each(fn (Product $product) => app(ProductPhotoMatcher::class)->remember($product));

        return $product->fresh();
    });

    return [$owner, $shop, $connection, $product];
}

enum ChannelProviderState
{
    case Instagram;
    case Facebook;
}

/**
 * @param  array<string, mixed>  $message
 * @param  array<string, mixed>  $event  Extra event keys (referral)
 */
function dm(ChannelConnection $connection, array $message, string $buyer = 'igsid-1', array $event = []): void
{
    ProcessMetaWebhook::dispatchSync([
        'object' => $connection->provider->webhookObject(),
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => $buyer], 'recipient' => ['id' => $connection->external_id], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => 'm_'.fake()->uuid(), ...$message],
            ...$event,
        ]]]],
    ]);
}

function sentTexts(): array
{
    return Http::recorded(fn (HttpRequest $request) => str_ends_with($request->url(), '/messages'))
        ->map(fn ($pair) => $pair[0]['message']['text'])->values()->all();
}

beforeEach(function () {
    Notification::fake();
    Storage::fake(config('filesystems.default'));
    config(['businessos.assistant.reply_delay' => 0]);
});

it('fingerprints the same photo alike after resizing, and different photos apart', function () {
    $fingerprint = app(ImageFingerprint::class);
    $original = $fingerprint->of(pictureBytes(1));

    expect($fingerprint->distance($original, $fingerprint->of(resent(pictureBytes(1)))))->toBeLessThanOrEqual(ImageFingerprint::MAX_DISTANCE)
        ->and($fingerprint->distance($original, $fingerprint->of(pictureBytes(2))))->toBeGreaterThan(ImageFingerprint::MAX_DISTANCE);
});

it('keeps a buyer’s photo, recognises the product in it, and answers with its price', function () {
    [$owner, $shop, $connection, $product] = shopWithPhotographedProduct();
    Http::fake([
        'cdn.example.com/*' => Http::response(resent(pictureBytes(1)), 200, ['Content-Type' => 'image/jpeg']),
        'graph.instagram.com/*/me/messages' => Http::response(['message_id' => 'm_out']),
        'graph.instagram.com/*' => Http::response(['name' => 'Nino', 'username' => 'nino.b_92']),
    ]);

    dm($connection, ['attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example.com/photo.jpg']]]]);

    $chat = inShop($shop, fn () => ChatConversation::sole());
    $photo = $chat->messages[0]['media'][0];

    expect($photo['type'])->toBe('image')
        ->and(Storage::exists($photo['path']))->toBeTrue()
        ->and($chat->extracted['items'][0]['productId'])->toBe($product->id)
        ->and(sentTexts()[0])->toContain('120');

    // The chat page shows it through a private link, with what it was recognised as.
    $this->actingAs($owner)->get("/inbox/{$chat->id}")->assertInertia(fn (Assert $page) => $page
        ->where('conversation.messages.0.recognised.by', 'photo')
        ->where('conversation.messages.0.recognised.names', ['შავი საღამოს კაბა'])
        ->where('conversation.messages.0.media.0.url', fn (string $url) => str_contains($url, 'signature='))
        ->missing('conversation.messages.0.media.0.path'));
});

it('asks which item an unrecognised photo shows, then passes the chat to a person', function () {
    [, $shop, $connection] = shopWithPhotographedProduct();
    Http::fake([
        'cdn.example.com/*' => Http::response(pictureBytes(99), 200, ['Content-Type' => 'image/png']),
        'graph.instagram.com/*/me/messages' => Http::response(['message_id' => 'm_out']),
        'graph.instagram.com/*' => Http::response(['name' => 'Nino', 'username' => 'nino.b_92']),
    ]);

    dm($connection, ['attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example.com/a.png']]]]);
    expect(sentTexts()[0])->toContain('რომელი ნივთია')
        ->and(inShop($shop, fn () => ChatConversation::sole()->handoff_reason))->toBeNull();

    dm($connection, ['attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example.com/b.png']]]]);
    expect(inShop($shop, fn () => ChatConversation::sole()->handoff_reason))->toBe(HandoffReason::Unsure)
        ->and(sentTexts())->toHaveCount(2);
});

it('understands a reply to a story showing the product', function () {
    [, $shop, $connection, $product] = shopWithPhotographedProduct();
    Http::fake([
        'lookaside.example.com/*' => Http::response(pictureBytes(1), 200, ['Content-Type' => 'image/png']),
        'graph.instagram.com/*/me/messages' => Http::response(['message_id' => 'm_out']),
        'graph.instagram.com/*' => Http::response([]),
    ]);

    dm($connection, ['text' => 'ეს რა ღირს?', 'reply_to' => ['story' => ['url' => 'https://lookaside.example.com/story.jpg', 'id' => '1789']]]);

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat->messages[0]['context']['kind'])->toBe('story_reply')
        ->and($chat->extracted['items'][0]['productId'])->toBe($product->id)
        ->and(sentTexts()[0])->toContain('120');
});

it('notes shared posts, story mentions and ads as what the message is about', function (array $message, array $event, string $kind) {
    [, $shop, $connection] = shopWithPhotographedProduct();
    Http::fake([
        'cdn.example.com/*' => Http::response(pictureBytes(1), 200, ['Content-Type' => 'image/png']),
        'graph.instagram.com/*/me/messages' => Http::response(['message_id' => 'm_out']),
        'graph.instagram.com/*' => Http::response([]),
    ]);

    dm($connection, $message, event: $event);

    expect(inShop($shop, fn () => ChatConversation::sole()->messages[0]['context']['kind']))->toBe($kind);
})->with([
    'shared post' => [['attachments' => [['type' => 'share', 'payload' => ['url' => 'https://cdn.example.com/p.png']]]], [], 'post_share'],
    'shared reel' => [['attachments' => [['type' => 'ig_reel', 'payload' => ['url' => 'https://cdn.example.com/r.png', 'title' => 'ახალი კოლექცია']]]], [], 'reel_share'],
    'story mention' => [['attachments' => [['type' => 'story_mention', 'payload' => ['url' => 'https://cdn.example.com/s.png']]]], [], 'story_mention'],
    'ad' => [['text' => 'გამარჯობა'], ['referral' => ['source' => 'ADS', 'ad_id' => '6045', 'ads_context_data' => ['ad_title' => 'შავი საღამოს კაბა -20%', 'photo_url' => 'https://cdn.example.com/ad.png']]], 'ad'],
]);

it('turns an Instagram comment into a chat, answers privately with the post’s product, and replies publicly', function () {
    [$owner, $shop, $connection, $product] = shopWithPhotographedProduct();
    Http::fake([
        'graph.instagram.com/*/me/messages' => Http::response(['recipient_id' => 'igsid-7', 'message_id' => 'm_private']),
        'graph.instagram.com/*/c_100/replies' => Http::response(['id' => 'reply_1']),
        'graph.instagram.com/*/media_55*' => Http::response(['caption' => 'შავი საღამოს კაბა ✨ ყველა ზომა', 'permalink' => 'https://instagram.com/p/x', 'media_url' => 'https://cdn.example.com/post.png', 'media_type' => 'IMAGE']),
        'cdn.example.com/*' => Http::response(pictureBytes(3), 200, ['Content-Type' => 'image/png']),
    ]);

    ProcessMetaWebhook::dispatchSync(['object' => 'instagram', 'entry' => [['id' => $connection->external_id, 'time' => now()->timestamp, 'changes' => [[
        'field' => 'comments',
        'value' => ['id' => 'c_100', 'text' => 'ფასი?', 'from' => ['id' => 'igsid-7', 'username' => 'mari.k'], 'media' => ['id' => 'media_55']],
    ]]]]]);

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat)
        ->buyer_name->toBe('mari.k')
        ->and($chat->messages[0])->toMatchArray(['comment' => true, 'text' => 'ფასი?'])
        ->and($chat->messages[0]['context']['permalink'])->toBe('https://instagram.com/p/x')
        ->and($chat->extracted['items'][0]['productId'])->toBe($product->id)
        // Answered: the comment is no longer waiting.
        ->and($chat->pending_comment)->toBeNull();

    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/me/messages')
        && $request['recipient'] === ['comment_id' => 'c_100'] && str_contains($request['message']['text'], '120'));
    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/c_100/replies') && $request['message'] === 'მოგწერეთ პირადში 💌');
});

it('answers a Facebook comment privately and keeps the person in one chat when they then write in Messenger', function () {
    [, $shop, $connection] = shopWithPhotographedProduct(ChannelProviderState::Facebook);
    Http::fake([
        'graph.facebook.com/*/'.$connection->external_id.'/messages' => Http::response(['recipient_id' => 'psid-42', 'message_id' => 'm_private']),
        'graph.facebook.com/*/c_200/comments' => Http::response(['id' => 'reply_2']),
        'graph.facebook.com/*' => Http::response(['message' => 'შავი საღამოს კაბა', 'permalink_url' => 'https://facebook.com/x']),
    ]);

    ProcessMetaWebhook::dispatchSync(['object' => 'page', 'entry' => [['id' => $connection->external_id, 'time' => now()->timestamp, 'changes' => [[
        'field' => 'feed',
        'value' => ['item' => 'comment', 'verb' => 'add', 'comment_id' => 'c_200', 'post_id' => 'p_1', 'message' => 'რა ღირს?', 'from' => ['id' => 'fb-user-9', 'name' => 'მარიამ ლომიძე'], 'created_time' => now()->timestamp],
    ]]]]]);

    expect(inShop($shop, fn () => ChatConversation::sole()->external_thread_id))->toBe('psid-42');

    dm($connection, ['text' => 'M ზომა გაქვთ?'], buyer: 'psid-42');

    expect(inShop($shop, fn () => ChatConversation::count()))->toBe(1)
        ->and(inShop($shop, fn () => ChatConversation::sole()->messages))->toHaveCount(3);
});

it('ignores the shop’s own comments under its posts', function () {
    [, $shop, $connection] = shopWithPhotographedProduct();

    ProcessMetaWebhook::dispatchSync(['object' => 'instagram', 'entry' => [['id' => $connection->external_id, 'changes' => [[
        'field' => 'comments',
        'value' => ['id' => 'c_1', 'text' => 'გმადლობთ!', 'from' => ['id' => $connection->external_id, 'username' => 'shop'], 'media' => ['id' => 'm']],
    ]]]]]);

    expect(inShop($shop, fn () => ChatConversation::count()))->toBe(0);
});

it('downloads nothing again when Meta delivers the same photo twice', function () {
    [, $shop, $connection] = shopWithPhotographedProduct();
    $shop->update(['settings' => ['ai_replies' => false]]);
    Http::fake([
        'cdn.example.com/*' => Http::response(pictureBytes(1), 200, ['Content-Type' => 'image/png']),
        'graph.instagram.com/*' => Http::response(['name' => 'Nino', 'username' => 'nino.b_92']),
    ]);
    $message = ['mid' => 'm_same', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example.com/p.png']]]];

    dm($connection, $message);
    dm($connection, $message);

    expect(inShop($shop, fn () => ChatConversation::sole()->messages))->toHaveCount(1);
    Http::assertSentCount(2); // the profile once, the photo once
});

it('shows chat photos only to the shop they belong to', function () {
    [$owner, $shop, $connection] = shopWithPhotographedProduct();
    $shop->update(['settings' => ['ai_replies' => false]]);
    Http::fake([
        'cdn.example.com/*' => Http::response(pictureBytes(5), 200, ['Content-Type' => 'image/png']),
        'graph.instagram.com/*' => Http::response([]),
    ]);
    dm($connection, ['attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example.com/p.png']]]]);
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $mediaId = $chat->messages[0]['media'][0]['id'];
    $url = URL::temporarySignedRoute('inbox.media', now()->addMinutes(5), ['conversation' => $chat->id, 'media' => $mediaId]);

    $this->actingAs($owner)->get($url)->assertOk();
    [$stranger] = ownerWithShop();
    $this->actingAs($stranger)->get($url)->assertNotFound();
    $this->actingAs($owner)->get("/inbox/{$chat->id}/media/{$mediaId}")->assertForbidden();
});
