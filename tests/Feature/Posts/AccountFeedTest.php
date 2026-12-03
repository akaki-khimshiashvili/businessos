<?php

use App\Models\ChannelConnection;
use App\Models\Post;
use App\Models\PostTarget;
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
