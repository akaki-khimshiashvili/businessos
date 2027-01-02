<?php

use Anthropic\Client;
use App\Jobs\ProcessMetaWebhook;
use App\Jobs\SyncAccountPosts;
use App\Models\AccountPost;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Services\Catalog\ImageFingerprint;
use App\Services\Catalog\ProductPhotoMatcher;
use App\Services\Posts\PostCatalog;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
| The shop's own posts with the product each shows: a buyer who answers a post, shares it, pastes its link or sends a
| screenshot of it gets that product's price and stock, without any AI call.
*/

/**
 * A picture with its own pattern (different seeds look different to the fingerprint).
 */
function catalogPicture(int $seed): string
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
 * A shop with an Instagram account, a dress (in stock in M, with a product photo) and a bag.
 *
 * @return array{0: Shop, 1: ChannelConnection, 2: Product, 3: Product}
 */
function shopWithPostedProducts(bool $aiReplies = false, string $account = 'ig-1'): array
{
    [, $shop] = ownerWithShop();
    $shop->update(['settings' => ['type' => 'clothing', 'ai_replies' => $aiReplies, 'payment_methods' => ['cod']]]);
    $connection = ChannelConnection::factory()->create(['shop_id' => $shop->id, 'external_id' => $account]);

    [$dress, $bag] = inShop($shop, function () use ($shop): array {
        Storage::put('products/dress.png', catalogPicture(1));
        $dress = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Black evening dress', 'sell_price' => 12000, 'image_path' => 'products/dress.png']);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $dress->id, 'size' => 'M', 'color' => null, 'stock_qty' => 3]);
        $bag = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Leather bag', 'sell_price' => 9000, 'image_path' => null]);
        app(ProductPhotoMatcher::class)->remember($dress);

        return [$dress->fresh(), $bag->fresh()];
    });

    return [$shop, $connection, $dress, $bag];
}

/**
 * A stored post of the shop's account showing the product (its picture is the given seed's pattern).
 */
function storedPost(Shop $shop, ChannelConnection $connection, ?Product $product, array $attributes = []): AccountPost
{
    return inShop($shop, fn () => AccountPost::factory()->create([
        'shop_id' => $shop->id,
        'channel_connection_id' => $connection->id,
        'product_id' => $product?->id,
        'product_source' => $product === null ? null : AccountPost::SOURCE_CAPTION,
        ...$attributes,
    ]));
}

function buyerMessages(ChannelConnection $connection, array $message): void
{
    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => 'igsid-1'], 'recipient' => ['id' => $connection->external_id], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => 'm_'.fake()->uuid(), 'text' => '', ...$message],
        ]]]],
    ]);
}

/**
 * Claude is reachable (so a test sees whether it would be asked): returns the requests sent to it.
 */
function claudeRequests(): ArrayObject
{
    $requests = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler([]));
    $stack->push(Middleware::history($requests));
    config(['services.anthropic.api_key' => 'test-key']);
    app()->instance(Client::class, new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]));

    return $requests;
}

beforeEach(function () {
    Notification::fake();
    Storage::fake(config('filesystems.default'));
    config(['businessos.assistant.reply_delay' => 0]);
});

it('brings the account’s posts and links each to the product it shows', function () {
    [$shop, $connection, $dress, $bag] = shopWithPostedProducts();
    $madeHere = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Silk scarf']));
    inShop($shop, fn () => PostTarget::factory()->create([
        'post_id' => Post::factory()->create(['shop_id' => $shop->id, 'product_id' => $madeHere->id, 'status' => Post::PUBLISHED]),
        'channel_connection_id' => $connection->id, 'status' => PostTarget::PUBLISHED, 'external_id' => 'm-app',
    ]));
    storedPost($shop, $connection, $dress, ['external_id' => 'm-owner', 'product_source' => AccountPost::SOURCE_OWNER]);

    Http::fake([
        'graph.facebook.com/*/ig-1/media*' => Http::response(['data' => [
            ['id' => 'm-app', 'caption' => 'New in', 'media_type' => 'IMAGE', 'media_url' => 'https://cdn.example.com/app.png', 'permalink' => 'https://www.instagram.com/p/APPCODE1/', 'timestamp' => '2026-12-01T10:00:00+0000'],
            ['id' => 'm-caption', 'caption' => "Our LEATHER BAG is back ✨\n90 ₾", 'media_type' => 'IMAGE', 'media_url' => 'https://cdn.example.com/other.png', 'permalink' => 'https://www.instagram.com/p/BAGCODE1/', 'timestamp' => '2026-11-30T10:00:00+0000'],
            ['id' => 'm-photo', 'caption' => 'ახალი კოლექცია', 'media_type' => 'IMAGE', 'media_url' => 'https://cdn.example.com/dress.png', 'permalink' => 'https://www.instagram.com/reel/DRESSCODE/', 'timestamp' => '2026-11-29T10:00:00+0000'],
            ['id' => 'm-owner', 'caption' => 'Leather bag', 'media_type' => 'IMAGE', 'media_url' => 'https://cdn.example.com/other.png', 'permalink' => 'https://www.instagram.com/p/OWNERCODE/', 'timestamp' => '2026-11-28T10:00:00+0000'],
        ]]),
        'cdn.example.com/dress.png' => Http::response(catalogPicture(1), 200, ['Content-Type' => 'image/png']),
        'cdn.example.com/*' => Http::response(catalogPicture(50), 200, ['Content-Type' => 'image/png']),
    ]);

    SyncAccountPosts::dispatchSync($connection->id);

    $posts = inShop($shop, fn () => AccountPost::query()->get()->keyBy('external_id'));
    expect($posts)->toHaveCount(4)
        ->and($posts['m-app']->only(['product_id', 'product_source']))->toBe(['product_id' => $madeHere->id, 'product_source' => 'app'])
        ->and($posts['m-caption']->only(['product_id', 'product_source', 'shortcode']))->toBe(['product_id' => $bag->id, 'product_source' => 'caption', 'shortcode' => 'BAGCODE1'])
        ->and($posts['m-photo']->only(['product_id', 'product_source', 'shortcode']))->toBe(['product_id' => $dress->id, 'product_source' => 'photo', 'shortcode' => 'DRESSCODE'])
        // The owner's choice stays, even though the caption names the bag.
        ->and($posts['m-owner']->only(['product_id', 'product_source']))->toBe(['product_id' => $dress->id, 'product_source' => 'owner'])
        ->and($posts['m-photo']->image_hash)->not->toBeNull();

    // A post's picture is fetched once.
    $downloads = fn () => count(Http::recorded(fn (Request $request) => str_contains($request->url(), 'cdn.example.com')));
    $before = $downloads();
    SyncAccountPosts::dispatchSync($connection->id);
    expect($downloads())->toBe($before);
});

it('answers a reply to the shop’s post with that post’s product', function () {
    [$shop, $connection, $dress] = shopWithPostedProducts();
    storedPost($shop, $connection, $dress, ['external_id' => '1789']);
    Http::fake(['cdn.example.com/*' => Http::response(catalogPicture(77), 200, ['Content-Type' => 'image/png']), 'graph.facebook.com/*' => Http::response([])]);
    $claude = claudeRequests();

    buyerMessages($connection, ['text' => 'რა ღირს?', 'reply_to' => ['story' => ['url' => 'https://cdn.example.com/story.jpg', 'id' => '1789']]]);

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($claude)->toHaveCount(0)
        ->and($chat->messages[0]['productIds'])->toBe([$dress->id])
        ->and($chat->messages[0]['matchedBy'])->toBe('post')
        ->and($chat->extracted['items'][0]['productId'])->toBe($dress->id);
});

it('recognises a shared post of the shop by its id, whatever its picture or caption', function () {
    [$shop, $connection, , $bag] = shopWithPostedProducts();
    storedPost($shop, $connection, $bag, ['external_id' => '1801']);
    Http::fake(['cdn.example.com/*' => Http::response(catalogPicture(1), 200, ['Content-Type' => 'image/png']), 'graph.facebook.com/*' => Http::response([])]);

    // The picture looks like the dress, but the post is the bag's.
    buyerMessages($connection, ['attachments' => [['type' => 'ig_post', 'payload' => ['url' => 'https://cdn.example.com/p.png', 'ig_post_media_id' => '1801']]]]);

    $message = inShop($shop, fn () => ChatConversation::sole()->messages[0]);
    expect($message['productIds'])->toBe([$bag->id])->and($message['matchedBy'])->toBe('post');
});

it('recognises a pasted link to one of the shop’s posts', function (string $text) {
    [$shop, $connection, , $bag] = shopWithPostedProducts();
    storedPost($shop, $connection, $bag, ['shortcode' => 'C9xYz_ab-1', 'permalink' => 'https://www.instagram.com/p/C9xYz_ab-1/']);
    Http::fake(['graph.facebook.com/*' => Http::response([])]);

    buyerMessages($connection, ['text' => $text]);

    $message = inShop($shop, fn () => ChatConversation::sole()->messages[0]);
    expect($message['productIds'])->toBe([$bag->id])->and($message['matchedBy'])->toBe('post');
})->with([
    'post link' => 'ფასი? https://www.instagram.com/p/C9xYz_ab-1/?igsh=MTc4',
    'reel link' => 'how much https://instagram.com/reel/C9xYz_ab-1',
    'link with the account name' => 'https://www.instagram.com/ninos.boutique/p/C9xYz_ab-1/ ეს მინდა',
]);

it('recognises a link to a post made here before the posts were brought in', function () {
    [$shop, $connection, $dress] = shopWithPostedProducts();
    inShop($shop, fn () => PostTarget::factory()->create([
        'post_id' => Post::factory()->create(['shop_id' => $shop->id, 'product_id' => $dress->id, 'status' => Post::PUBLISHED]),
        'channel_connection_id' => $connection->id, 'status' => PostTarget::PUBLISHED, 'external_id' => 'm-9', 'permalink' => 'https://www.instagram.com/p/FRESH123/',
    ]));
    Http::fake(['graph.facebook.com/*' => Http::response([])]);

    buyerMessages($connection, ['text' => 'https://www.instagram.com/p/FRESH123/']);

    expect(inShop($shop, fn () => ChatConversation::sole()->messages[0]['productIds']))->toBe([$dress->id]);
});

it('does not recognise another shop’s post from its link', function () {
    [$shop, $connection] = shopWithPostedProducts();
    [$otherShop, $otherConnection, , $otherBag] = shopWithPostedProducts(account: 'ig-2');
    storedPost($otherShop, $otherConnection, $otherBag, ['shortcode' => 'THEIRS1', 'permalink' => 'https://www.instagram.com/p/THEIRS1/']);
    Http::fake(['graph.facebook.com/*' => Http::response([])]);

    buyerMessages($connection, ['text' => 'https://www.instagram.com/p/THEIRS1/']);

    expect(inShop($shop, fn () => ChatConversation::sole()->messages[0]))->not->toHaveKey('productIds');
});

it('recognises a screenshot of the shop’s post even when its picture is not a product photo', function () {
    [$shop, $connection, , $bag] = shopWithPostedProducts();
    $hash = app(ImageFingerprint::class)->of(catalogPicture(60));
    storedPost($shop, $connection, $bag, ['image_hash' => $hash]);
    Http::fake(['cdn.example.com/*' => Http::response(catalogPicture(60), 200, ['Content-Type' => 'image/png']), 'graph.facebook.com/*' => Http::response([])]);
    $claude = claudeRequests();

    buyerMessages($connection, ['text' => 'ეს გაქვთ?', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example.com/screen.png']]]]);

    $message = inShop($shop, fn () => ChatConversation::sole()->messages[0]);
    expect($claude)->toHaveCount(0)
        ->and($message['productIds'])->toBe([$bag->id])->and($message['matchedBy'])->toBe('post');
});

it('recognises a link to the shop’s Facebook post', function () {
    [$shop, , , $bag] = shopWithPostedProducts();
    $page = ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id]);
    storedPost($shop, $page, $bag, ['external_id' => '1055_8812345', 'shortcode' => null, 'permalink' => 'https://www.facebook.com/ninos.boutique/posts/pfbid02abc']);

    $catalog = app(PostCatalog::class);

    expect(inShop($shop, fn () => $catalog->productsForLinks('ფასი? https://m.facebook.com/ninos.boutique/posts/pfbid02abc?mibextid=xyz')))->toBe([$bag->id])
        ->and(inShop($shop, fn () => $catalog->productsForLinks('https://www.facebook.com/permalink.php?story_fbid=8812345&id=1055')))->toBe([$bag->id])
        ->and(inShop($shop, fn () => $catalog->productsForLinks('https://www.facebook.com/permalink.php?story_fbid=88123456&id=1055')))->toBe([]);
});

it('shows each post’s product on the Posts page, and the owner can set it', function () {
    [$owner, $shop] = ownerWithShop();
    $connection = ChannelConnection::factory()->create(['shop_id' => $shop->id, 'external_id' => 'ig-1']);
    [$bag, $dress] = inShop($shop, fn () => [
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Leather bag']),
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Black evening dress']),
    ]);
    $foreign = Product::factory()->create(['shop_id' => Shop::factory()->create()->id]);
    Http::fake([
        'graph.facebook.com/*/ig-1/media*' => Http::response(['data' => [
            ['id' => 'm-1', 'caption' => 'Leather bag 90 ₾', 'media_type' => 'IMAGE', 'media_url' => 'https://cdn.example.com/1.jpg', 'permalink' => 'https://www.instagram.com/p/ONE1abcdefg/', 'timestamp' => '2026-12-01T10:00:00+0000'],
            ['id' => 'm-2', 'caption' => 'ახალი', 'media_type' => 'IMAGE', 'media_url' => 'https://cdn.example.com/2.jpg', 'permalink' => 'https://www.instagram.com/p/TWO2abcdefg/', 'timestamp' => '2026-11-30T10:00:00+0000'],
        ]]),
        'graph.facebook.com/*' => Http::response([]),
    ]);

    $this->actingAs($owner)->get('/posts')->assertInertia(fn ($page) => $page->has('products', 2));

    $this->actingAs($owner)->getJson("/posts/feed?account={$connection->id}")
        ->assertOk()
        ->assertJsonPath('items.0.productId', $bag->id)
        ->assertJsonPath('items.1.productId', null);

    $this->actingAs($owner)->putJson('/posts/feed/product', ['account' => $connection->id, 'post' => 'm-2', 'products' => [$dress->id]])
        ->assertOk()
        ->assertJsonPath('productIds', [$dress->id]);
    $this->actingAs($owner)->putJson('/posts/feed/product', ['account' => $connection->id, 'post' => 'm-1', 'products' => [$foreign->id]])
        ->assertJsonValidationErrors('products.0');
    $this->actingAs($owner)->putJson('/posts/feed/product', ['account' => $connection->id, 'post' => 'unknown', 'products' => [$dress->id]])
        ->assertNotFound();

    // Kept on the next load, and buyers pasting its link get the dress.
    $this->actingAs($owner)->getJson("/posts/feed?account={$connection->id}")->assertJsonPath('items.1.productId', $dress->id);
    expect(inShop($shop, fn () => app(PostCatalog::class)->productsForLinks('https://www.instagram.com/p/TWO2abcdefg/')))->toBe([$dress->id]);
});

it('does not let one shop set the product of another shop’s post', function () {
    [$owner] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    $otherConnection = ChannelConnection::factory()->create(['shop_id' => $otherShop->id]);
    $post = storedPost($otherShop, $otherConnection, null, ['external_id' => 'theirs']);

    $this->actingAs($owner)->putJson('/posts/feed/product', ['account' => $otherConnection->id, 'post' => 'theirs', 'products' => []])
        ->assertNotFound();

    expect($post->fresh()->product_source)->toBeNull();
});

it('queues a sync for every connected Instagram account and Facebook Page each hour', function () {
    Queue::fake();
    [, $shop] = ownerWithShop();
    ChannelConnection::factory()->create(['shop_id' => $shop->id]);
    ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id]);
    ChannelConnection::factory()->create(['shop_id' => $shop->id, 'is_demo' => true]);
    ChannelConnection::factory()->create(['shop_id' => $shop->id, 'status' => ChannelConnection::STATUS_ERROR]);

    $this->artisan('posts:sync-catalog')->assertSuccessful();

    Queue::assertPushed(SyncAccountPosts::class, 2);
});

it('carries the labels of a post made here to the account’s post, photo by photo', function () {
    [, $shop] = ownerWithShop();
    [$account, $dress, $bag] = inShop($shop, function () use ($shop): array {
        $account = ChannelConnection::factory()->create(['shop_id' => $shop->id]);
        [$dress, $bag] = [Product::factory()->create(['shop_id' => $shop->id]), Product::factory()->create(['shop_id' => $shop->id])];
        $post = Post::factory()->create(['shop_id' => $shop->id, 'status' => Post::PUBLISHED, 'product_id' => $dress->id, 'media' => [
            ['path' => 'posts/1.jpg', 'width' => 100, 'height' => 100, 'productIds' => [$dress->id]],
            ['path' => 'posts/2.jpg', 'width' => 100, 'height' => 100, 'productIds' => [$bag->id, $dress->id]],
        ]]);
        PostTarget::factory()->create(['post_id' => $post->id, 'channel_connection_id' => $account->id, 'external_id' => 'm-new', 'status' => PostTarget::PUBLISHED]);

        return [$account, $dress, $bag];
    });

    inShop($shop, function () use ($account, $dress, $bag): void {
        $catalog = app(PostCatalog::class);
        // A buyer replies before the posts are brought in: every product is already known.
        expect($catalog->productsForPost($account, 'm-new', null))->toBe([$dress->id, $bag->id]);

        $catalog->listed($account, [['id' => 'm-new', 'caption' => null, 'permalink' => null, 'imageUrl' => null, 'publishedAt' => null]]);
        $post = AccountPost::query()->where('external_id', 'm-new')->sole();

        expect($post->product_source)->toBe(AccountPost::SOURCE_APP)
            ->and($post->productTags())->toBe([
                ['productId' => $dress->id, 'photo' => 0],
                ['productId' => $bag->id, 'photo' => 1],
                ['productId' => $dress->id, 'photo' => 1],
            ]);
    });
});

it('does not fail when another request saves the same new post while its picture downloads', function () {
    [$shop, $connection] = shopWithPostedProducts();

    Http::fake([
        'cdn.test/*' => function () use ($shop, $connection) {
            AccountPost::query()->insertOrIgnore(['shop_id' => $shop->id, 'channel_connection_id' => $connection->id, 'external_id' => 'raced-1']);

            return Http::response(catalogPicture(7), 200, ['Content-Type' => 'image/png']);
        },
    ]);

    $item = ['id' => 'raced-1', 'caption' => 'New', 'permalink' => null, 'imageUrl' => 'https://cdn.test/raced.png', 'publishedAt' => null];

    inShop($shop, fn () => (new ReflectionMethod(PostCatalog::class, 'remember'))->invoke(app(PostCatalog::class), $connection, $item, []));

    expect(inShop($shop, fn () => AccountPost::query()->where('external_id', 'raced-1')->pluck('caption')->all()))->toBe(['New']);
});

/**
 * @param  list<array<string, mixed>>  $values
 */
function pageFeedNotice(ChannelConnection $page, array ...$values): void
{
    ProcessMetaWebhook::dispatchSync(['object' => 'page', 'entry' => [[
        'id' => $page->external_id, 'time' => now()->getTimestamp(),
        'changes' => array_map(fn (array $value): array => ['field' => 'feed', 'value' => ['from' => ['id' => $page->external_id], ...$value]], $values),
    ]]]);
}

it('brings a Facebook Page’s posts when Facebook tells of a new or changed one, once per burst', function (string $item, string $verb) {
    Queue::fake([SyncAccountPosts::class]);
    [, $shop] = ownerWithShop();
    $page = ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id]);

    pageFeedNotice($page, ['item' => $item, 'verb' => $verb, 'post_id' => 'page_1'], ['item' => 'photo', 'verb' => 'add', 'post_id' => 'page_1']);

    Queue::assertPushed(SyncAccountPosts::class, 1);
    Queue::assertPushed(fn (SyncAccountPosts $job): bool => $job->connectionId === $page->id && $job->delay !== null);
})->with([['status', 'add'], ['photo', 'add'], ['video', 'add'], ['status', 'edited']]);

it('forgets a post deleted on Facebook, of that Page only', function () {
    Queue::fake([SyncAccountPosts::class]);
    [, $shop] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    $page = ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id]);
    $otherPage = ChannelConnection::factory()->facebook()->create(['shop_id' => $otherShop->id]);
    $deleted = storedPost($shop, $page, null, ['external_id' => 'page_1']);
    $kept = storedPost($shop, $page, null, ['external_id' => 'page_2']);
    $theirs = storedPost($otherShop, $otherPage, null, ['external_id' => 'page_1']);

    pageFeedNotice($page, ['item' => 'status', 'verb' => 'remove', 'post_id' => 'page_1']);

    $this->assertModelMissing($deleted);
    $this->assertModelExists($kept);
    $this->assertModelExists($theirs);
    Queue::assertNotPushed(SyncAccountPosts::class);
});

it('does not read the posts again for comments, reactions or a Page nobody connected', function () {
    Queue::fake([SyncAccountPosts::class]);
    [, $shop] = ownerWithShop();
    $page = ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id]);
    $post = storedPost($shop, $page, null, ['external_id' => 'page_1']);

    pageFeedNotice($page, ['item' => 'reaction', 'verb' => 'add', 'post_id' => 'page_1'], ['item' => 'comment', 'verb' => 'remove', 'post_id' => 'page_1', 'comment_id' => 'page_1_2']);
    pageFeedNotice(ChannelConnection::factory()->facebook()->make(['external_id' => 'unknown']), ['item' => 'status', 'verb' => 'add', 'post_id' => 'x_1']);

    Queue::assertNotPushed(SyncAccountPosts::class);
    $this->assertModelExists($post);
});
