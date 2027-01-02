<?php

use App\Models\AccountPost;
use App\Models\ChannelConnection;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Product;
use App\Models\Shop;
use App\Services\Posts\PostCatalog;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('opens an Instagram post with its media and comment threads', function () {
    [$owner, $shop] = ownerWithShop();
    $account = ChannelConnection::factory()->create(['shop_id' => $shop->id, 'external_id' => 'ig-1', 'username' => 'ninos']);
    Http::fake([
        'graph.facebook.com/*/m-1/comments*' => Http::response(['data' => [[
            'id' => '11', 'text' => 'ფასი?', 'username' => 'buyer', 'timestamp' => '2026-12-01T10:00:00+0000', 'like_count' => 2,
            'replies' => ['data' => [['id' => '13', 'text' => 'second', 'username' => 'ninos'], ['id' => '12', 'text' => 'first', 'username' => 'ninos']]],
        ]]]),
        'graph.facebook.com/*/m-1?*' => Http::response(['media_type' => 'VIDEO', 'media_url' => 'https://cdn/v.mp4', 'thumbnail_url' => 'https://cdn/v.jpg', 'is_comment_enabled' => false]),
    ]);

    $this->actingAs($owner)->getJson("/posts/feed/post?account={$account->id}&post=m-1")
        ->assertOk()
        ->assertJsonPath('media.0.type', 'video')
        ->assertJsonPath('commentsEnabled', false)
        ->assertJsonPath('liked', null)
        ->assertJsonPath('comments.0.author', 'buyer')
        ->assertJsonPath('comments.0.own', false)
        ->assertJsonPath('comments.0.replies.0.text', 'first')
        ->assertJsonPath('comments.0.replies.0.own', true);
});

it('replies, hides and deletes a comment on Instagram', function () {
    [$owner, $shop] = ownerWithShop();
    $account = ChannelConnection::factory()->create(['shop_id' => $shop->id, 'external_id' => 'ig-1']);
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => '99', 'data' => []])]);
    $target = ['account' => $account->id, 'post' => 'm-1'];

    $this->actingAs($owner)->postJson('/posts/feed/comments', $target + ['comment' => '11', 'message' => 'გამარჯობა'])->assertOk();
    $this->patchJson('/posts/feed/comments', $target + ['comment' => '11', 'hidden' => true])->assertOk();
    $this->deleteJson('/posts/feed/comments', $target + ['comment' => '11'])->assertOk();

    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/11/replies') && $request['message'] === 'გამარჯობა');
    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/11') && $request['hide'] === true);
    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/11'));
});

it('never deletes something that is not a comment through the comment action', function () {
    [$owner, $shop] = ownerWithShop();
    $account = ChannelConnection::factory()->create(['shop_id' => $shop->id]);
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Tried accessing nonexisting field (text)', 'code' => 100]], 400)]);

    $this->actingAs($owner)->deleteJson('/posts/feed/comments', ['account' => $account->id, 'post' => 'm-1', 'comment' => 'm-2'])->assertStatus(502);

    Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');
});

it('tries a demo post’s comments without calling Meta, and deletes it from the demo feed', function () {
    [$owner, $shop] = ownerWithShop();
    $account = ChannelConnection::factory()->create(['shop_id' => $shop->id, 'is_demo' => true]);
    $target = inShop($shop, fn () => PostTarget::factory()->create([
        'post_id' => Post::factory()->create(['shop_id' => $shop->id, 'status' => Post::PUBLISHED]),
        'channel_connection_id' => $account->id, 'status' => PostTarget::PUBLISHED, 'external_id' => 'demo-seed:1',
    ]));
    Http::fake();
    $query = ['account' => $account->id, 'post' => 'demo-seed:1'];

    $first = $this->actingAs($owner)->getJson('/posts/feed/post?'.http_build_query($query))->assertOk()->json('comments.0.id');
    $this->postJson('/posts/feed/comments', $query + ['comment' => $first, 'message' => '45₾'])
        ->assertOk()
        ->assertJsonPath('comments.0.replies.0.text', '45₾');
    $this->deleteJson('/posts/feed/post', $query)->assertOk();

    expect(PostTarget::query()->whereKey($target->id)->exists())->toBeFalse();
    Http::assertNothingSent();
});

it('keeps every product picked for a post, and gives them all to whoever asks about it', function () {
    [$owner, $shop] = ownerWithShop();
    $account = ChannelConnection::factory()->create(['shop_id' => $shop->id, 'external_id' => 'ig-1']);
    [$bag, $belt] = inShop($shop, fn () => [
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Leather bag']),
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Leather belt']),
    ]);
    inShop($shop, fn () => AccountPost::factory()->create(['shop_id' => $shop->id, 'channel_connection_id' => $account->id, 'external_id' => 'm-1']));

    $this->actingAs($owner)->putJson('/posts/feed/product', ['account' => $account->id, 'post' => 'm-1', 'products' => [$belt->id, $bag->id]])
        ->assertOk()
        ->assertJsonPath('productIds', [$belt->id, $bag->id]);

    expect(inShop($shop, fn () => app(PostCatalog::class)->productsForPost($account, 'm-1', null)))->toBe([$belt->id, $bag->id]);

    $this->putJson('/posts/feed/product', ['account' => $account->id, 'post' => 'm-1', 'products' => []])
        ->assertOk()
        ->assertJsonPath('productIds', []);
});

it('keeps each photo’s products apart, several on one photo', function () {
    [$owner, $shop] = ownerWithShop();
    $account = ChannelConnection::factory()->create(['shop_id' => $shop->id]);
    [$bag, $belt, $ring] = inShop($shop, fn () => Product::factory()->count(3)->create(['shop_id' => $shop->id])->all());
    // A product found automatically counts as the first photo's.
    inShop($shop, fn () => AccountPost::factory()->create(['shop_id' => $shop->id, 'channel_connection_id' => $account->id, 'external_id' => 'm-1', 'product_id' => $bag->id]));
    $save = fn (int $photo, array $products) => $this->actingAs($owner)->putJson('/posts/feed/product', ['account' => $account->id, 'post' => 'm-1', 'photo' => $photo, 'products' => $products])->assertOk();

    $save(1, [$belt->id, $ring->id])
        ->assertJsonPath('productTags', [['productId' => $bag->id, 'photo' => 0], ['productId' => $belt->id, 'photo' => 1], ['productId' => $ring->id, 'photo' => 1]]);
    $save(0, [$ring->id])
        ->assertJsonPath('productTags', [['productId' => $ring->id, 'photo' => 0], ['productId' => $belt->id, 'photo' => 1], ['productId' => $ring->id, 'photo' => 1]])
        ->assertJsonPath('productIds', [$ring->id, $belt->id]);
    $save(1, [])->assertJsonPath('productIds', [$ring->id]);
});

it('says to delete the post on Facebook when Meta does not let the app, instead of asking for a new login', function () {
    [$owner, $shop] = ownerWithShop();
    $page = ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id]);
    $post = AccountPost::factory()->create(['shop_id' => $shop->id, 'channel_connection_id' => $page->id, 'external_id' => 'page_1']);
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => '(#200) Permissions error', 'code' => 200]], 403)]);

    $this->actingAs($owner)->deleteJson('/posts/feed/post', ['account' => $page->id, 'post' => 'page_1'])
        ->assertStatus(502)
        ->assertJsonPath('message', 'Facebook did not let BusinessOS delete this post. Open it on Facebook and delete it there.');

    $this->assertModelExists($post);
});

it('still knows a post was made here after its account was connected again', function () {
    [$owner, $shop] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    $page = ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id]);
    $made = fn (Shop $of, string $id) => PostTarget::factory()->create([
        'post_id' => Post::factory()->create(['shop_id' => $of->id, 'status' => Post::PUBLISHED]),
        'channel_connection_id' => null, 'provider' => 'facebook', 'status' => PostTarget::PUBLISHED, 'external_id' => $id,
    ]);
    $made($shop, 'page_ours');
    $made($otherShop, 'page_theirs');
    Http::fake([
        'graph.facebook.com/*/published_posts*' => Http::response(['data' => [['id' => 'page_ours', 'message' => 'a'], ['id' => 'page_theirs', 'message' => 'b'], ['id' => 'page_old', 'message' => 'c']]]),
        'graph.facebook.com/*' => Http::response(['success' => true]),
    ]);

    $items = collect($this->actingAs($owner)->getJson("/posts/feed?account={$page->id}")->assertOk()->json('items'))->pluck('fromApp', 'id');
    expect($items->all())->toBe(['page_ours' => true, 'page_theirs' => false, 'page_old' => false]);

    $this->patchJson('/posts/feed/post', ['account' => $page->id, 'post' => 'page_ours', 'caption' => 'New text'])->assertOk();
    $this->patchJson('/posts/feed/post', ['account' => $page->id, 'post' => 'page_theirs', 'caption' => 'New text'])->assertForbidden();
});
