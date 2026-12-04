<?php

use App\Models\ChannelConnection;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Product;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Everything on the shop's Instagram account and Facebook Page, made here or in Meta's apps, ten posts at a time.
*/

it('lists the accounts whose posts the page shows', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, function () use ($shop) {
        ChannelConnection::factory()->create(['shop_id' => $shop->id, 'username' => 'ninos.boutique']);
        ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id, 'name' => 'Nino Boutique']);
        ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id, 'name' => 'Broken', 'status' => ChannelConnection::STATUS_ERROR]);
    });

    $this->actingAs($owner)->get('/posts')->assertInertia(fn (Assert $page) => $page
        ->component('Posts/Index')
        ->has('accounts', 2)
        ->where('accounts.0.provider', 'instagram')
        ->where('accounts.0.name', 'ninos.boutique')
        ->where('accounts.1.name', 'Nino Boutique'));
});

it('loads Instagram posts a page at a time, marking the ones posted from here', function () {
    [$owner, $shop] = ownerWithShop();
    $instagram = inShop($shop, function () use ($shop) {
        $account = ChannelConnection::factory()->create(['shop_id' => $shop->id, 'external_id' => 'ig-1']);
        PostTarget::factory()->create([
            'post_id' => Post::factory()->create(['shop_id' => $shop->id, 'status' => Post::PUBLISHED]),
            'channel_connection_id' => $account->id, 'status' => PostTarget::PUBLISHED, 'external_id' => 'm-2',
        ]);

        return $account;
    });

    Http::fake([
        'graph.facebook.com/*/ig-1/media*' => fn (Request $request) => Http::response(($request['after'] ?? null) === 'CUR2'
            ? ['data' => [['id' => 'm-3', 'media_type' => 'IMAGE', 'media_url' => 'https://cdn/3.jpg', 'timestamp' => '2026-11-01T10:00:00+0000']], 'paging' => ['cursors' => ['after' => 'END']]]
            : ['data' => [
                ['id' => 'm-1', 'caption' => 'ახალი კაბა', 'media_type' => 'CAROUSEL_ALBUM', 'media_url' => 'https://cdn/1.jpg', 'permalink' => 'https://instagram.com/p/1', 'timestamp' => '2026-12-01T10:00:00+0000', 'like_count' => 42, 'comments_count' => 5, 'children' => ['data' => [['id' => 'a'], ['id' => 'b'], ['id' => 'c']]]],
                ['id' => 'm-2', 'caption' => 'Reel', 'media_type' => 'VIDEO', 'media_url' => 'https://cdn/v.mp4', 'thumbnail_url' => 'https://cdn/v.jpg', 'timestamp' => '2026-11-20T10:00:00+0000'],
            ], 'paging' => ['cursors' => ['after' => 'CUR2'], 'next' => 'https://graph.facebook.com/next']]),
        'graph.facebook.com/*/ig-1?*' => Http::response(['profile_picture_url' => 'https://cdn/me.jpg']),
    ]);

    $this->actingAs($owner)->getJson("/posts/feed?account={$instagram->id}")
        ->assertOk()
        ->assertJsonPath('next', 'CUR2')
        ->assertJsonPath('picture', 'https://cdn/me.jpg')
        ->assertJsonPath('items.0.photos', 3)
        ->assertJsonPath('items.0.likes', 42)
        ->assertJsonPath('items.0.fromApp', false)
        ->assertJsonPath('items.1.video', true)
        ->assertJsonPath('items.1.imageUrl', 'https://cdn/v.jpg')
        ->assertJsonPath('items.1.fromApp', true);

    $this->getJson("/posts/feed?account={$instagram->id}&after=CUR2")
        ->assertOk()
        ->assertJsonPath('items.0.id', 'm-3')
        ->assertJsonPath('next', null)
        ->assertJsonPath('picture', null);
});

it('loads Facebook Page posts with reactions, comments and shares', function () {
    [$owner, $shop] = ownerWithShop();
    $page = inShop($shop, fn () => ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id, 'external_id' => 'page-1']));

    Http::fake([
        'graph.facebook.com/*/page-1/published_posts*' => Http::response(['data' => [[
            'id' => 'page-1_9', 'message' => 'Sale!', 'full_picture' => 'https://cdn/fb.jpg', 'permalink_url' => 'https://facebook.com/9',
            'created_time' => '2026-12-02T09:00:00+0000', 'reactions' => ['summary' => ['total_count' => 17]],
            'comments' => ['summary' => ['total_count' => 3]], 'shares' => ['count' => 2],
            'attachments' => ['data' => [['type' => 'album', 'subattachments' => ['data' => [['type' => 'photo'], ['type' => 'photo']]]]]],
        ]]]),
        'graph.facebook.com/*/page-1?*' => Http::response(['picture' => ['data' => ['url' => 'https://cdn/page.jpg']]]),
    ]);

    $this->actingAs($owner)->getJson("/posts/feed?account={$page->id}")
        ->assertOk()
        ->assertJsonPath('items.0.caption', 'Sale!')
        ->assertJsonPath('items.0.likes', 17)
        ->assertJsonPath('items.0.comments', 3)
        ->assertJsonPath('items.0.shares', 2)
        ->assertJsonPath('items.0.photos', 2)
        ->assertJsonPath('next', null)
        ->assertJsonPath('picture', 'https://cdn/page.jpg');
});

it('says so when Meta refuses, and marks an expired login for reconnecting', function () {
    [$owner, $shop] = ownerWithShop();
    $instagram = inShop($shop, fn () => ChannelConnection::factory()->create(['shop_id' => $shop->id, 'external_id' => 'ig-1']));
    Http::fake(['graph.facebook.com/*/ig-1/media*' => Http::response(['error' => ['message' => 'Error validating access token', 'code' => 190]], 400)]);

    $this->actingAs($owner)->getJson("/posts/feed?account={$instagram->id}")
        ->assertStatus(502)
        ->assertJsonPath('message', 'The login to this account expired. Reconnect it in Connected accounts.');

    expect($instagram->fresh()->status)->toBe(ChannelConnection::STATUS_ERROR);
});

it('shows a demo account’s posts from here, without reaching Meta', function () {
    [$owner, $shop] = ownerWithShop();
    $demo = inShop($shop, function () use ($shop) {
        $account = ChannelConnection::factory()->demo()->create(['shop_id' => $shop->id]);

        foreach (range(1, 12) as $day) {
            PostTarget::factory()->create([
                'post_id' => Post::factory()->create(['shop_id' => $shop->id, 'status' => Post::PUBLISHED, 'caption' => "Post {$day}"]),
                'channel_connection_id' => $account->id, 'status' => PostTarget::PUBLISHED, 'external_id' => "demo-{$day}", 'published_at' => now()->subDays(13 - $day),
            ]);
        }

        return $account;
    });
    Http::fake();

    $this->actingAs($owner)->getJson("/posts/feed?account={$demo->id}")
        ->assertOk()
        ->assertJsonCount(10, 'items')
        ->assertJsonPath('items.0.caption', 'Post 12')
        ->assertJsonPath('items.0.fromApp', true)
        ->assertJsonPath('next', '10');

    $this->getJson("/posts/feed?account={$demo->id}&after=10")
        ->assertJsonCount(2, 'items')
        ->assertJsonPath('items.1.caption', 'Post 1')
        ->assertJsonPath('next', null);

    Http::assertNothingSent();
});

it('keeps other shops’ accounts out of reach', function () {
    [$owner] = ownerWithShop();
    [, $other] = ownerWithShop();
    $theirs = inShop($other, fn () => ChannelConnection::factory()->create(['shop_id' => $other->id]));
    Http::fake();

    $this->actingAs($owner)->getJson("/posts/feed?account={$theirs->id}")->assertNotFound();
    Http::assertNothingSent();
});

it('still shows a Page’s posts when its login may not read reaction and comment counts', function () {
    [$owner, $shop] = ownerWithShop();
    $page = inShop($shop, fn () => ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id, 'external_id' => 'page-1']));

    Http::fake([
        'graph.facebook.com/*/page-1/published_posts*' => fn (Request $request) => str_contains($request['fields'], 'reactions')
            ? Http::response(['error' => ['message' => "(#10) This endpoint requires the 'pages_read_user_content' permission", 'code' => 10]], 400)
            : Http::response(['data' => [['id' => 'page-1_9', 'message' => 'Sale!', 'created_time' => '2026-12-02T09:00:00+0000']]]),
        'graph.facebook.com/*/page-1?*' => Http::response([]),
    ]);

    $this->actingAs($owner)->getJson("/posts/feed?account={$page->id}")
        ->assertOk()
        ->assertJsonPath('items.0.caption', 'Sale!')
        ->assertJsonPath('items.0.likes', null)
        ->assertJsonPath('items.0.comments', null);

    // It remembers, so the next page goes straight to what the login may read.
    $this->getJson("/posts/feed?account={$page->id}")->assertOk();
    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'published_posts'))->count())->toBe(3);
});

it('loads an Instagram post’s numbers, asking metric by metric when one does not apply, with its product', function () {
    [$owner, $shop] = ownerWithShop();
    [$instagram, $product] = inShop($shop, function () use ($shop) {
        $account = ChannelConnection::factory()->create(['shop_id' => $shop->id, 'external_id' => 'ig-1']);
        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი კაბა']);
        PostTarget::factory()->create([
            'post_id' => Post::factory()->create(['shop_id' => $shop->id, 'status' => Post::PUBLISHED, 'product_id' => $product->id]),
            'channel_connection_id' => $account->id, 'status' => PostTarget::PUBLISHED, 'external_id' => 'm-1',
        ]);

        return [$account, $product];
    });

    Http::fake(['graph.facebook.com/*/m-1/insights*' => function (Request $request) {
        $metric = $request['metric'];

        if (str_contains($metric, ',') || $metric === 'ig_reels_avg_watch_time') {
            return Http::response(['error' => ['code' => 100, 'message' => 'The Media Insights API does not support the ig_reels_avg_watch_time metric for this media product type.']], 400);
        }

        return Http::response(['data' => [['name' => $metric, 'period' => 'lifetime', 'values' => [['value' => ['reach' => 1200, 'views' => 1800, 'likes' => 64, 'saved' => 9][$metric] ?? 0]]]]]);
    }]);

    $this->actingAs($owner)->getJson("/posts/feed/stats?account={$instagram->id}&post=m-1")
        ->assertOk()
        ->assertJsonPath('stats.reach', 1200)
        ->assertJsonPath('stats.views', 1800)
        ->assertJsonPath('stats.likes', 64)
        ->assertJsonPath('stats.saves', 9)
        ->assertJsonPath('stats.avgWatchSeconds', null)
        ->assertJsonPath('product.name', 'შავი კაბა')
        ->assertJsonPath('product.url', route('products.edit', $product->id))
        ->assertJsonPath('demo', false);
});

it('loads a Facebook post’s reach, clicks and reactions', function () {
    [$owner, $shop] = ownerWithShop();
    $page = inShop($shop, fn () => ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id, 'external_id' => 'page-1']));

    Http::fake(['graph.facebook.com/*/page-1_9/insights*' => Http::response(['data' => [
        ['name' => 'post_total_media_view_unique', 'values' => [['value' => 900]]],
        ['name' => 'post_media_view', 'values' => [['value' => 1500]]],
        ['name' => 'post_clicks', 'values' => [['value' => 40]]],
        ['name' => 'post_clicks_by_type', 'values' => [['value' => ['photo view' => 30, 'link clicks' => 10]]]],
        ['name' => 'post_reactions_by_type_total', 'values' => [['value' => ['like' => 12, 'love' => 5, 'wow' => 0]]]],
    ]])]);

    $this->actingAs($owner)->getJson("/posts/feed/stats?account={$page->id}&post=page-1_9")
        ->assertOk()
        ->assertJsonPath('stats.reach', 900)
        ->assertJsonPath('stats.views', 1500)
        ->assertJsonPath('stats.clicks', 40)
        ->assertJsonPath('stats.likes', 17)
        ->assertJsonPath('clicks', ['photo view' => 30, 'link clicks' => 10])
        ->assertJsonPath('reactions', ['like' => 12, 'love' => 5])
        ->assertJsonPath('product', null);
});

it('says to reconnect when Meta does not share a post’s numbers', function () {
    [$owner, $shop] = ownerWithShop();
    $page = inShop($shop, fn () => ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id, 'external_id' => 'page-1']));

    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 10, 'message' => '(#10) Application does not have permission for this action']], 403)]);

    $this->actingAs($owner)->getJson("/posts/feed/stats?account={$page->id}&post=page-1_9")
        ->assertStatus(502)
        ->assertJsonPath('message', 'Meta does not share this post’s numbers yet. Reconnect the account in Connected accounts and allow access to insights.');
});

it('gives a demo account’s posts steady made-up numbers', function () {
    [$owner, $shop] = ownerWithShop();
    $demo = inShop($shop, fn () => ChannelConnection::factory()->create(['shop_id' => $shop->id, 'is_demo' => true]));
    Http::fake();

    $first = $this->actingAs($owner)->getJson("/posts/feed/stats?account={$demo->id}&post=12")->assertOk()->assertJsonPath('demo', true);

    expect($first->json('stats.reach'))->toBeGreaterThan(0)
        ->and($this->getJson("/posts/feed/stats?account={$demo->id}&post=12")->json('stats'))->toBe($first->json('stats'));
    Http::assertNothingSent();
});

it('says to reconnect when a Facebook Page login has no access to insights and Meta answers with nothing', function () {
    [$owner, $shop] = ownerWithShop();
    $page = inShop($shop, fn () => ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id, 'external_id' => 'page-1']));

    Http::fake([
        'graph.facebook.com/*/page-1_9/insights*' => Http::response(['data' => []]),
        'graph.facebook.com/*/debug_token*' => Http::response(['data' => ['scopes' => ['pages_show_list', 'pages_read_engagement']]]),
    ]);

    $this->actingAs($owner)->getJson("/posts/feed/stats?account={$page->id}&post=page-1_9")
        ->assertStatus(502)
        ->assertJsonPath('message', 'Meta does not share this post’s numbers yet. Reconnect the account in Connected accounts and allow access to insights.');
});
