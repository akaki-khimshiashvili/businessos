<?php

use Anthropic\Client;
use App\Jobs\ReadPostsForProducts;
use App\Models\AccountPost;
use App\Models\ChannelConnection;
use App\Models\Post;
use App\Models\PostProductScan;
use App\Models\PostTarget;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Setting up a store from its posts: the latest posts of an Instagram account are read for the products they sell
| (Claude when a key is set, simple caption patterns otherwise), the owner picks, and the picks become products.
*/

beforeEach(function () {
    Storage::fake('local');
    config(['services.anthropic.api_key' => '']);
});

/**
 * A small real JPEG, as a post's photo on Meta's servers.
 */
function postJpeg(int $width = 40): string
{
    $image = imagecreatetruecolor($width, 30);
    ob_start();
    imagejpeg($image);

    return (string) ob_get_clean();
}

/**
 * Instagram's media list and its photo server, faked with the given posts.
 *
 * @param  list<array{id: string, caption: string|null}>  $posts
 */
function fakeInstagramPosts(array $posts): void
{
    Http::fake([
        'graph.facebook.com/*/media*' => Http::response(['data' => array_map(fn (array $post): array => $post + [
            'media_type' => 'IMAGE',
            'media_url' => "https://cdn.test/{$post['id']}.jpg",
            'permalink' => "https://www.instagram.com/p/{$post['id']}AAAAA/",
            'timestamp' => '2026-12-01T10:00:00+0000',
        ], $posts)]),
        'cdn.test/*' => Http::response(postJpeg(), 200, ['Content-Type' => 'image/jpeg']),
    ]);
}

/**
 * Claude answers with the given JSON documents, in order. Returns the requests the app sent to Claude.
 *
 * @param  list<array<string, mixed>>  $answers
 */
function claudeReadsPosts(array $answers): ArrayObject
{
    $requests = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler(array_map(fn (array $answer): Response => new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_'.uniqid(),
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-haiku-5-5',
        'content' => [['type' => 'text', 'text' => json_encode($answer, JSON_UNESCAPED_UNICODE)]],
        'stop_reason' => 'end_turn',
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 900, 'output_tokens' => 40],
    ])), $answers)));
    $stack->push(Middleware::history($requests));

    config(['services.anthropic.api_key' => 'test-key']);
    app()->instance(Client::class, new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]));

    return $requests;
}

/**
 * @return array{0: User, 1: Shop, 2: ChannelConnection}
 */
function ownerWithInstagram(): array
{
    [$owner, $shop] = ownerWithShop();
    $account = inShop($shop, fn () => ChannelConnection::factory()->create(['shop_id' => $shop->id, 'external_id' => 'ig-1']));

    return [$owner, $shop, $account];
}

function startScan(Shop $shop, ChannelConnection $account): PostProductScan
{
    return inShop($shop, fn () => PostProductScan::factory()->create(['shop_id' => $shop->id, 'channel_connection_id' => $account->id]));
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function scanItem(array $overrides = []): array
{
    return $overrides + [
        'key' => 'key000000001',
        'postIds' => ['p1'],
        'permalink' => null,
        'photoChoices' => [],
        'photos' => [],
        'name' => 'შავი კაბა',
        'nameEn' => 'Black dress',
        'price' => 8900,
        'sizes' => [],
        'colors' => [],
        'category' => null,
        'description' => null,
        'existingProductId' => null,
        'addedProductId' => null,
    ];
}

it('keeps staff without products access out', function () {
    [, $shop, $account] = ownerWithInstagram();
    $scan = startScan($shop, $account);
    $staff = staffWith($shop, ['products' => false]);

    $this->actingAs($staff)->get('/products/from-posts')->assertForbidden();
    $this->actingAs($staff)->post('/products/from-posts', ['account' => $account->id])->assertForbidden();
    $this->actingAs($staff)->get("/products/from-posts/{$scan->id}")->assertForbidden();
    $this->actingAs($staff)->post("/products/from-posts/{$scan->id}/add", ['items' => [['key' => 'x']]])->assertForbidden();
});

it('lists the active accounts and the latest read', function () {
    [$owner, $shop, $account] = ownerWithInstagram();
    inShop($shop, function () use ($shop) {
        ChannelConnection::factory()->whatsapp()->create(['shop_id' => $shop->id]);
        ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id, 'status' => ChannelConnection::STATUS_ERROR]);
    });
    startScan($shop, $account)->forceFill(['status' => PostProductScan::READY, 'items' => [scanItem()]])->save();

    $this->actingAs($owner)->get('/products/from-posts')->assertInertia(fn (Assert $page) => $page
        ->component('Products/FromPosts')
        ->has('accounts', 1)
        ->where('accounts.0.name', '@ninos.boutique')
        ->where('scan', null)
        ->where('recent.status', 'ready')
        ->where('recent.itemCount', 1));
});

it('queues a read and clears the older ones', function () {
    Queue::fake();
    [$owner, $shop, $account] = ownerWithInstagram();
    $old = startScan($shop, $account);
    Storage::disk('local')->put($old->folder().'/a.jpg', 'x');

    $this->actingAs($owner)->post('/products/from-posts', ['account' => $account->id])->assertRedirect();

    $scan = PostProductScan::withoutGlobalScopes()->latest('id')->firstOrFail();
    expect($scan->id)->not->toBe($old->id)
        ->and($scan->status)->toBe(PostProductScan::READING)
        ->and($scan->user_id)->toBe($owner->id)
        ->and(PostProductScan::withoutGlobalScopes()->count())->toBe(1);
    Storage::disk('local')->assertMissing($old->folder().'/a.jpg');
    Queue::assertPushed(ReadPostsForProducts::class, fn (ReadPostsForProducts $job): bool => $job->scanId === $scan->id);
});

it('refuses an account that is not the shops or is WhatsApp', function () {
    Queue::fake();
    [$owner, $shop] = ownerWithShop();
    $whatsapp = inShop($shop, fn () => ChannelConnection::factory()->whatsapp()->create(['shop_id' => $shop->id]));
    [, , $foreign] = ownerWithInstagram();

    $this->actingAs($owner)->post('/products/from-posts', ['account' => $whatsapp->id])->assertNotFound();
    $this->actingAs($owner)->post('/products/from-posts', ['account' => $foreign->id])->assertNotFound();
    Queue::assertNothingPushed();
});

it('keeps the posts the owner chose and limits how many', function () {
    Queue::fake();
    [$owner, , $account] = ownerWithInstagram();

    $this->actingAs($owner)->post('/products/from-posts', ['account' => $account->id, 'posts' => ['m2', 'm5']])->assertRedirect();

    $scan = PostProductScan::withoutGlobalScopes()->latest('id')->firstOrFail();
    expect($scan->post_ids)->toBe(['m2', 'm5']);

    $this->actingAs($owner)->get("/products/from-posts/{$scan->id}")->assertInertia(fn (Assert $page) => $page
        ->where('scan.selectedCount', 2)
        ->where('scan.limit', 2));

    $tooMany = array_map(fn (int $number): string => "m{$number}", range(1, PostProductScan::POST_LIMIT + 1));
    $this->actingAs($owner)->post('/products/from-posts', ['account' => $account->id, 'posts' => $tooMany])->assertSessionHasErrors('posts');
});

it('reads only the chosen posts', function () {
    [, $shop, $account] = ownerWithInstagram();
    fakeInstagramPosts([
        ['id' => 'm1', 'caption' => 'ლურჯი კაბა 89₾'],
        ['id' => 'm2', 'caption' => 'ახალი ჩანთა 45 ლარი'],
        ['id' => 'm3', 'caption' => 'წითელი ქუდი 30₾'],
    ]);
    $scan = startScan($shop, $account);
    $scan->forceFill(['post_ids' => ['m3', 'm1']])->save();

    ReadPostsForProducts::dispatchSync($scan->id);

    $scan->refresh();
    expect($scan->posts_read)->toBe(2)
        ->and(array_column($scan->items, 'name'))->toBe(['ლურჯი კაბა', 'წითელი ქუდი']);
});

it('gives the post picker bigger pages of the feed', function () {
    [$owner, , $account] = ownerWithInstagram();
    // The first page also brings the account's picture.
    Http::fake(['graph.facebook.com/*/ig-1?*' => Http::response(['profile_picture_url' => 'https://cdn.test/me.jpg'])]);
    fakeInstagramPosts([['id' => 'm1', 'caption' => 'ლურჯი კაბა 89₾']]);

    $this->actingAs($owner)->getJson("/posts/feed?account={$account->id}&limit=24")->assertOk()->assertJsonPath('items.0.id', 'm1');
    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/media') && str_contains($request->url(), 'limit=24'));
    $this->actingAs($owner)->getJson("/posts/feed?account={$account->id}&limit=26")->assertUnprocessable();
});

it('reads captions with patterns when there is no AI key, skipping posts without a price', function () {
    [, $shop, $account] = ownerWithInstagram();
    fakeInstagramPosts([
        ['id' => 'm1', 'caption' => "ლურჯი კაბა ✨ #dress @nino\nფასი: 89₾\nზომები: S M L"],
        ['id' => 'm2', 'caption' => 'ახალი ჩანთა 45.50 ლარი'],
        ['id' => 'm3', 'caption' => 'დილა მშვიდობისა, ვართ სახლში'],
    ]);
    $scan = startScan($shop, $account);

    ReadPostsForProducts::dispatchSync($scan->id);

    $scan->refresh();
    expect($scan->status)->toBe(PostProductScan::READY)
        ->and($scan->by_ai)->toBeFalse()
        ->and($scan->posts_read)->toBe(3)
        ->and($scan->items)->toHaveCount(2)
        ->and($scan->items[0]['name'])->toBe('ლურჯი კაბა')
        ->and($scan->items[0]['price'])->toBe(8900)
        ->and($scan->items[0]['sizes'])->toBe(['S', 'M', 'L'])
        ->and($scan->items[0]['postIds'])->toBe(['m1'])
        ->and($scan->items[1]['name'])->toBe('ახალი ჩანთა')
        ->and($scan->items[1]['price'])->toBe(4550);
    expect($scan->items[0]['photoChoices'])->toHaveCount(1)
        ->and($scan->items[0]['photos'])->toBe([0])
        ->and($scan->items[0]['photoChoices'][0])->toStartWith("post-scans/{$shop->id}/{$scan->id}/");
    Storage::disk('local')->assertExists($scan->items[0]['photoChoices'][0]);
});

it('reads products with Claude, merging the same product from several posts', function () {
    [, $shop, $account] = ownerWithInstagram();
    inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'ჩანთა', 'is_active' => true]));
    fakeInstagramPosts([['id' => 'm1', 'caption' => 'შავი კაბა 120₾ M'], ['id' => 'm2', 'caption' => 'იგივე კაბა L, და ჩანთა']]);
    $requests = claudeReadsPosts([['posts' => [
        ['post' => 1, 'products' => [['name' => 'შავი კაბა', 'name_en' => 'Black dress', 'price' => 120, 'sizes' => ['M'], 'colors' => ['black'], 'category' => 'Dresses', 'description' => 'Cotton.']]],
        ['post' => 2, 'products' => [
            ['name' => 'შავი  კაბა', 'name_en' => 'Black dress', 'price' => null, 'sizes' => ['L'], 'colors' => [], 'category' => '', 'description' => ''],
            ['name' => 'ჩანთა', 'name_en' => 'Bag', 'price' => null, 'sizes' => [], 'colors' => [], 'category' => '', 'description' => ''],
        ]],
    ]]]);
    $scan = startScan($shop, $account);

    ReadPostsForProducts::dispatchSync($scan->id);

    $scan->refresh();
    expect($scan->status)->toBe(PostProductScan::READY)
        ->and($scan->by_ai)->toBeTrue()
        ->and($scan->items)->toHaveCount(2)
        ->and($scan->items[0]['postIds'])->toBe(['m1', 'm2'])
        ->and($scan->items[0]['price'])->toBe(12000)
        ->and($scan->items[0]['nameEn'])->toBe('Black dress')
        ->and($scan->items[0]['sizes'])->toBe(['M', 'L'])
        ->and($scan->items[0]['colors'])->toBe(['black'])
        ->and($scan->items[0]['category'])->toBe('Dresses')
        ->and($scan->items[0]['photoChoices'])->toHaveCount(2)
        ->and($scan->items[0]['photos'])->toBe([0, 1])
        ->and($scan->items[0]['existingProductId'])->toBeNull()
        ->and($scan->items[1]['name'])->toBe('ჩანთა')
        ->and($scan->items[1]['existingProductId'])->not->toBeNull();

    $content = json_decode((string) $requests[0]['request']->getBody(), true)['messages'][0]['content'];
    expect(array_column($content, 'type'))->toBe(['text', 'text', 'image', 'text', 'text', 'image'])
        ->and($content[0]['text'])->toContain('Post 1 (1 photos)')
        ->and($content[1]['text'])->toBe('Post 1, photo 1:');
});

it('marks suggestions that come from a post already linked to a product', function () {
    [, $shop, $account] = ownerWithInstagram();
    $linked = inShop($shop, function () use ($shop, $account) {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Something else']);
        AccountPost::factory()->create(['shop_id' => $shop->id, 'channel_connection_id' => $account->id, 'external_id' => 'm1', 'product_id' => $product->id]);

        return $product;
    });
    fakeInstagramPosts([['id' => 'm1', 'caption' => 'ქურთუკი 200₾']]);
    $scan = startScan($shop, $account);

    ReadPostsForProducts::dispatchSync($scan->id);

    expect($scan->refresh()->items[0]['existingProductId'])->toBe($linked->id);
});

it('fails the read with a message when Meta does not answer', function () {
    [, $shop, $account] = ownerWithInstagram();
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Boom', 'code' => 2]], 500)]);
    $scan = startScan($shop, $account);

    ReadPostsForProducts::dispatchSync($scan->id);

    expect($scan->refresh()->status)->toBe(PostProductScan::FAILED)
        ->and($scan->error)->toBe(__('Instagram or Facebook did not answer. Try again in a minute.'));
});

it('fails the read and marks the account when its login expired', function () {
    [, $shop, $account] = ownerWithInstagram();
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Expired', 'code' => 190, 'type' => 'OAuthException']], 401)]);
    $scan = startScan($shop, $account);

    ReadPostsForProducts::dispatchSync($scan->id);

    expect($scan->refresh()->status)->toBe(PostProductScan::FAILED)
        ->and($scan->error)->toBe(__('The login to this account expired. Reconnect it in Connected accounts.'))
        ->and($account->refresh()->status)->toBe(ChannelConnection::STATUS_ERROR);
});

/**
 * A finished scan with one suggestion (two photos, two posts) whose files exist.
 */
function readyScan(Shop $shop, ChannelConnection $account): PostProductScan
{
    $scan = startScan($shop, $account);
    Storage::disk('local')->put($scan->folder().'/p1.jpg', postJpeg(40));
    Storage::disk('local')->put($scan->folder().'/p2.jpg', postJpeg(60));
    $scan->forceFill(['status' => PostProductScan::READY, 'items' => [scanItem([
        'postIds' => ['p1', 'p2'],
        'permalink' => 'https://www.instagram.com/p/ABCDE12345/',
        'photoChoices' => [$scan->folder().'/p1.jpg', $scan->folder().'/p2.jpg'],
        'photos' => [0, 1],
    ])]])->save();

    return $scan;
}

it('adds the picked suggestions as products with variants, photos and linked posts', function () {
    [$owner, $shop, $account] = ownerWithInstagram();
    $scan = readyScan($shop, $account);
    $payload = ['items' => [[
        'key' => 'key000000001', 'name' => 'შავი კაბა', 'price' => '89,50', 'sizes' => ['S', 'M'], 'colors' => ['black', 'white'],
        'category' => '', 'description' => 'Soft cotton.', 'ai_notes' => 'Original.', 'stock' => 3, 'photos' => [1, 0],
    ]]];

    $this->actingAs($owner)->post("/products/from-posts/{$scan->id}/add", $payload)->assertRedirect('/products')->assertSessionHasNoErrors();

    $product = Product::withoutGlobalScopes()->where('shop_id', $shop->id)->where('name', 'შავი კაბა')->with('variants', 'photos')->firstOrFail();
    expect($product->sell_price)->toBe(8950)
        ->and($product->cost_price)->toBe(0)
        ->and($product->name_en)->toBe('Black dress')
        ->and($product->is_active)->toBeTrue()
        ->and($product->description)->toBe('Soft cotton.')
        ->and($product->ai_notes)->toBe('Original.')
        ->and($product->variants)->toHaveCount(4)
        ->and($product->variants->pluck('stock_qty')->unique()->all())->toBe([3])
        ->and($product->photos)->toHaveCount(1)
        ->and($product->image_path)->toStartWith("products/{$shop->id}/");
    Storage::disk('local')->assertExists($product->image_path);
    Storage::disk('local')->assertExists($product->photos[0]->path);
    // The first chosen photo (the second one found) is the main one, the other follows.
    expect(Storage::disk('local')->get($product->image_path))->toBe(Storage::disk('local')->get($scan->folder().'/p2.jpg'))
        ->and(Storage::disk('local')->get($product->photos[0]->path))->toBe(Storage::disk('local')->get($scan->folder().'/p1.jpg'));

    $posts = AccountPost::withoutGlobalScopes()->where('product_id', $product->id)->orderBy('external_id')->get();
    expect($posts->pluck('external_id')->all())->toBe(['p1', 'p2'])
        ->and($posts->pluck('product_source')->unique()->all())->toBe([AccountPost::SOURCE_OWNER])
        ->and($posts[0]->shortcode)->toBe('ABCDE12345')
        ->and($scan->refresh()->items[0]['addedProductId'])->toBe($product->id);

    $this->actingAs($owner)->post("/products/from-posts/{$scan->id}/add", $payload)->assertSessionHasErrors('items.0.key');
    expect(Product::withoutGlobalScopes()->where('shop_id', $shop->id)->count())->toBe(1);
});

it('adds a product without sizes or colors as one variant and checks what was typed', function () {
    [$owner, $shop, $account] = ownerWithInstagram();
    $scan = readyScan($shop, $account);
    $item = ['key' => 'key000000001', 'name' => 'კაბა', 'price' => '45', 'sizes' => [], 'colors' => [], 'stock' => 2];

    $this->actingAs($owner)->post("/products/from-posts/{$scan->id}/add", ['items' => []])->assertSessionHasErrors('items');
    $this->post("/products/from-posts/{$scan->id}/add", ['items' => [[...$item, 'price' => 'abc']]])->assertSessionHasErrors('items.0.price');
    $this->post("/products/from-posts/{$scan->id}/add", ['items' => [[...$item, 'key' => 'nope']]])->assertSessionHasErrors('items.0.key');

    $this->post("/products/from-posts/{$scan->id}/add", ['items' => [$item]])->assertSessionHasNoErrors();

    $product = Product::withoutGlobalScopes()->where('shop_id', $shop->id)->with('variants')->firstOrFail();
    expect($product->name_en)->toBeNull()
        ->and($product->variants)->toHaveCount(1)
        ->and($product->variants[0]->size)->toBeNull();
});

it('shows a scan with signed photo links and streams the photo only with the signature', function () {
    [$owner, $shop, $account] = ownerWithInstagram();
    $scan = readyScan($shop, $account);
    $url = null;

    $this->actingAs($owner)->get("/products/from-posts/{$scan->id}")->assertInertia(function (Assert $page) use (&$url) {
        $page->component('Products/FromPosts')
            ->where('scan.status', 'ready')
            ->where('scan.limit', 50)
            ->where('scan.items.0.price', '89')
            ->has('scan.items.0.photos', 2)
            ->where('scan.items.0.photos.0.chosen', true)
            ->where('scan.items.0.chosenOrder', [0, 1])
            ->where('scan.items.0.existingProduct', null)
            ->where('scan.accountName', '@ninos.boutique')
            ->where('recent', null);
        $url = $page->toArray()['props']['scan']['items'][0]['photos'][1]['url'];
    });

    expect($url)->toStartWith("/products/from-posts/{$scan->id}/photo/key000000001/1?");
    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->get("/products/from-posts/{$scan->id}/photo/key000000001/1")->assertForbidden();
});

it('does not show another shops scan', function () {
    [$owner] = ownerWithShop();
    [, $otherShop, $otherAccount] = ownerWithInstagram();
    $scan = readyScan($otherShop, $otherAccount);

    $this->actingAs($owner)->get("/products/from-posts/{$scan->id}")->assertNotFound();
    $this->post("/products/from-posts/{$scan->id}/add", ['items' => [['key' => 'key000000001', 'name' => 'x', 'price' => '1', 'stock' => 1]]])->assertNotFound();
});

it('keeps every photo of a carousel post', function () {
    [, $shop, $account] = ownerWithInstagram();
    fakeInstagramPosts([['id' => 'm1', 'caption' => 'ლურჯი კაბა 89₾', 'media_type' => 'CAROUSEL_ALBUM', 'children' => ['data' => [
        ['media_type' => 'IMAGE', 'media_url' => 'https://cdn.test/a.jpg'],
        ['media_type' => 'VIDEO', 'media_url' => 'https://cdn.test/v.mp4', 'thumbnail_url' => 'https://cdn.test/b.jpg'],
        ['media_type' => 'IMAGE', 'media_url' => 'https://cdn.test/c.jpg'],
    ]]]]);
    $scan = startScan($shop, $account);

    ReadPostsForProducts::dispatchSync($scan->id);

    $scan->refresh();
    expect($scan->items[0]['photoChoices'])->toHaveCount(3)
        ->and($scan->items[0]['photos'])->toBe([0, 1, 2]);
    array_map(fn (string $path) => Storage::disk('local')->assertExists($path), $scan->items[0]['photoChoices']);
    Http::assertSent(fn ($request): bool => $request->url() === 'https://cdn.test/b.jpg');
    Http::assertNotSent(fn ($request): bool => $request->url() === 'https://cdn.test/v.mp4');
    Http::assertNotSent(fn ($request): bool => $request->url() === 'https://cdn.test/m1.jpg');
});

it('gives each product the photos Claude assigned to it, not the first photo of the carousel', function () {
    [, $shop, $account] = ownerWithInstagram();
    fakeInstagramPosts([['id' => 'm1', 'caption' => 'კაბა და ჩანთა', 'media_type' => 'CAROUSEL_ALBUM', 'children' => ['data' => [
        ['media_type' => 'IMAGE', 'media_url' => 'https://cdn.test/a.jpg'],
        ['media_type' => 'IMAGE', 'media_url' => 'https://cdn.test/b.jpg'],
        ['media_type' => 'IMAGE', 'media_url' => 'https://cdn.test/c.jpg'],
    ]]]]);
    $requests = claudeReadsPosts([['posts' => [['post' => 1, 'products' => [
        ['name' => 'კაბა', 'name_en' => 'Dress', 'price' => null, 'sizes' => [], 'colors' => [], 'category' => '', 'description' => '', 'photos' => [1]],
        ['name' => 'ჩანთა', 'name_en' => 'Bag', 'price' => null, 'sizes' => [], 'colors' => [], 'category' => '', 'description' => '', 'photos' => [3, 2, 9]],
    ]]]]]);
    $scan = startScan($shop, $account);

    ReadPostsForProducts::dispatchSync($scan->id);

    $items = $scan->refresh()->items;
    $folder = $scan->folder();
    $chosenPaths = fn (array $item): array => array_map(fn (int $index): string => $item['photoChoices'][$index], $item['photos']);
    expect($items)->toHaveCount(2)
        ->and($chosenPaths($items[0]))->toBe(["{$folder}/m1-1.jpg"])
        ->and($chosenPaths($items[1]))->toBe(["{$folder}/m1-3.jpg", "{$folder}/m1-2.jpg"])
        ->and($items[0]['photoChoices'])->toHaveCount(3)
        ->and($items[1]['photoChoices'][0])->toBe("{$folder}/m1-3.jpg");

    $content = json_decode((string) $requests[0]['request']->getBody(), true)['messages'][0]['content'];
    expect($content[0]['text'])->toContain('Post 1 (3 photos)')
        ->and(array_column($content, 'type'))->toBe(['text', 'text', 'image', 'text', 'image', 'text', 'image'])
        ->and($content[5]['text'])->toBe('Post 1, photo 3:');
});

it('adds a product with the chosen photos, the first one as the main photo', function () {
    [$owner, $shop, $account] = ownerWithInstagram();
    $scan = readyScan($shop, $account);
    $item = ['key' => 'key000000001', 'name' => 'კაბა', 'price' => '45', 'stock' => 1, 'photos' => [1]];

    $this->actingAs($owner)->post("/products/from-posts/{$scan->id}/add", ['items' => [$item]])->assertSessionHasNoErrors();

    $product = Product::withoutGlobalScopes()->where('shop_id', $shop->id)->with('photos')->firstOrFail();
    expect($product->photos)->toHaveCount(0)
        ->and(Storage::disk('local')->get($product->image_path))->toBe(Storage::disk('local')->get($scan->folder().'/p2.jpg'));
});

it('adds a product without any photo when none is chosen', function () {
    [$owner, $shop, $account] = ownerWithInstagram();
    $scan = readyScan($shop, $account);

    $this->actingAs($owner)->post("/products/from-posts/{$scan->id}/add", ['items' => [
        ['key' => 'key000000001', 'name' => 'კაბა', 'price' => '45', 'stock' => 1, 'photos' => []],
    ]])->assertSessionHasNoErrors();

    $product = Product::withoutGlobalScopes()->where('shop_id', $shop->id)->with('photos')->firstOrFail();
    expect($product->image_path)->toBeNull()->and($product->photos)->toHaveCount(0);
});

it('rejects a photo that is not one of the suggestion photos', function () {
    [$owner, $shop, $account] = ownerWithInstagram();
    $scan = readyScan($shop, $account);
    $item = ['key' => 'key000000001', 'name' => 'კაბა', 'price' => '45', 'stock' => 1];

    $this->actingAs($owner)->post("/products/from-posts/{$scan->id}/add", ['items' => [[...$item, 'photos' => [2]]]])->assertSessionHasErrors('items.0.photos');
    $this->post("/products/from-posts/{$scan->id}/add", ['items' => [[...$item, 'photos' => [0, 0]]]])->assertSessionHasErrors('items.0.photos');
    $this->post("/products/from-posts/{$scan->id}/add", ['items' => [[...$item, 'photos' => [-1]]]])->assertSessionHasErrors('items.0.photos.0');
    expect(Product::withoutGlobalScopes()->where('shop_id', $shop->id)->count())->toBe(0);
});

it('lets several products each choose their own first photo', function () {
    // Regression: a cross-product "distinct" rule refused photo 0 in more than one product.
    [$owner, $shop, $account] = ownerWithInstagram();
    $scan = readyScan($shop, $account);

    $this->actingAs($owner)->post("/products/from-posts/{$scan->id}/add", ['items' => [
        ['key' => 'key000000001', 'name' => 'შავი კაბა', 'price' => '89', 'stock' => 1, 'photos' => [0]],
        ['key' => 'key000000001~1', 'name' => 'წითელი კაბა', 'price' => '95', 'stock' => 1, 'photos' => [0]],
    ]])->assertSessionHasNoErrors();

    expect(Product::withoutGlobalScopes()->where('shop_id', $shop->id)->whereNotNull('image_path')->count())->toBe(2);
});

it('adds an extra product made from the same post, even after the suggestion itself was added', function () {
    [$owner, $shop, $account] = ownerWithInstagram();
    $scan = readyScan($shop, $account);
    $base = ['key' => 'key000000001', 'name' => 'შავი კაბა', 'price' => '89', 'stock' => 1, 'photos' => [0]];
    $extra = ['key' => 'key000000001~1', 'name' => 'წითელი კაბა', 'price' => '95', 'stock' => 2, 'photos' => [1]];

    $this->actingAs($owner)->post("/products/from-posts/{$scan->id}/add", ['items' => [$base, $extra]])->assertSessionHasNoErrors();

    $dress = Product::withoutGlobalScopes()->where('name', 'შავი კაბა')->firstOrFail();
    $red = Product::withoutGlobalScopes()->where('name', 'წითელი კაბა')->firstOrFail();
    expect(Product::withoutGlobalScopes()->where('shop_id', $shop->id)->count())->toBe(2)
        ->and(Storage::disk('local')->get($red->image_path))->toBe(Storage::disk('local')->get($scan->folder().'/p2.jpg'))
        ->and($scan->refresh()->items[0]['addedProductId'])->toBe($dress->id)
        ->and(AccountPost::withoutGlobalScopes()->where('product_id', $dress->id)->count())->toBe(2);

    // The suggestion is added now, but another extra product from it is still welcome.
    $more = ['key' => 'key000000001~2', 'name' => 'ლურჯი კაბა', 'price' => '70', 'stock' => 1];
    $this->post("/products/from-posts/{$scan->id}/add", ['items' => [$more]])->assertSessionHasNoErrors();
    expect(Product::withoutGlobalScopes()->where('shop_id', $shop->id)->count())->toBe(3)
        ->and($scan->refresh()->items[0]['addedProductId'])->toBe($dress->id)
        ->and(AccountPost::withoutGlobalScopes()->where('product_id', $dress->id)->count())->toBe(2);

    $this->post("/products/from-posts/{$scan->id}/add", ['items' => [$base]])->assertSessionHasErrors('items.0.key');
    $this->post("/products/from-posts/{$scan->id}/add", ['items' => [[...$more, 'key' => 'key000000001~21']]])->assertSessionHasErrors('items.0.key');
    $this->post("/products/from-posts/{$scan->id}/add", ['items' => [[...$more, 'key' => 'nope~1']]])->assertSessionHasErrors('items.0.key');
    $this->post("/products/from-posts/{$scan->id}/add", ['items' => [$more, $more]])->assertSessionHasErrors('items.0.key');
});

it('reads every photo of a demo account post', function () {
    [, $shop] = ownerWithShop();
    $account = inShop($shop, fn () => ChannelConnection::factory()->demo()->create(['shop_id' => $shop->id]));
    Storage::disk('local')->put('posts/test/a.jpg', postJpeg(40));
    Storage::disk('local')->put('posts/test/b.jpg', postJpeg(50));
    inShop($shop, function () use ($shop, $account) {
        $post = Post::factory()->create(['shop_id' => $shop->id, 'status' => Post::PUBLISHED, 'caption' => 'ლურჯი კაბა 89₾', 'media' => [
            ['path' => 'posts/test/a.jpg', 'width' => 40, 'height' => 30],
            ['path' => 'posts/test/b.jpg', 'width' => 50, 'height' => 30],
        ]]);
        PostTarget::factory()->create(['post_id' => $post->id, 'channel_connection_id' => $account->id, 'status' => PostTarget::PUBLISHED, 'external_id' => 'demo-1', 'published_at' => now()]);
    });
    $scan = startScan($shop, $account);

    ReadPostsForProducts::dispatchSync($scan->id);

    $scan->refresh();
    expect($scan->status)->toBe(PostProductScan::READY)
        ->and($scan->items[0]['photoChoices'])->toHaveCount(2)
        ->and($scan->items[0]['photos'])->toBe([0, 1]);
    expect(imagesx(imagecreatefromstring(Storage::disk('local')->get($scan->items[0]['photoChoices'][1]))))->toBe(50);
});

it('adds none of the picks when they do not all fit the plan’s product limit', function () {
    config(['businessos.plans.start.products' => 1]);
    [$owner, $shop, $account] = ownerWithInstagram();
    $scan = readyScan($shop, $account);
    $item = ['key' => 'key000000001', 'name' => 'შავი კაბა', 'price' => '10', 'stock' => 1, 'photos' => []];

    $this->actingAs($owner)->post("/products/from-posts/{$scan->id}/add", ['items' => [$item, [...$item, 'key' => 'key000000001~1', 'name' => 'Second']]])
        ->assertSessionHasErrors('items');

    expect(inShop($shop, fn (): int => Product::query()->count()))->toBe(0);

    $this->post("/products/from-posts/{$scan->id}/add", ['items' => [$item]])->assertSessionHasNoErrors();

    expect(inShop($shop, fn (): int => Product::query()->where('is_active', true)->count()))->toBe(1);
});
