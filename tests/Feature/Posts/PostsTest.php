<?php

use Anthropic\Client;
use App\Jobs\PublishPost;
use App\Models\ChannelConnection;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Posts published on the shop's Instagram account and Facebook Page from here, now or at a set time.
*/

beforeEach(function () {
    Storage::fake(config('filesystems.default'));
    Sleep::fake();
});

/**
 * @return array{0: User, 1: Shop, 2: ChannelConnection, 3: ChannelConnection}
 */
function shopWithAccounts(): array
{
    [$owner, $shop] = ownerWithShop();
    [$instagram, $facebook] = inShop($shop, fn () => [
        ChannelConnection::factory()->create(['shop_id' => $shop->id, 'external_id' => 'ig-1', 'username' => 'ninos.boutique']),
        ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id, 'external_id' => 'page-1', 'name' => 'Nino Boutique']),
    ]);

    return [$owner, $shop, $instagram, $facebook];
}

/**
 * Meta answering every publishing step successfully. Returns nothing; inspect with Http::recorded().
 */
function metaPublishesEverything(): void
{
    $counter = 0;

    Http::fake([
        'graph.facebook.com/*/debug_token*' => Http::response(['data' => ['scopes' => ['instagram_content_publish', 'pages_manage_posts']]]),
        'graph.facebook.com/*/ig-1/media_publish' => Http::response(['id' => 'ig-media-9']),
        'graph.facebook.com/*/ig-1/media' => function () use (&$counter) {
            return Http::response(['id' => 'container-'.(++$counter)]);
        },
        'graph.facebook.com/*/container-*' => Http::response(['status_code' => 'FINISHED']),
        'graph.facebook.com/*/ig-media-9*' => Http::response(['permalink' => 'https://www.instagram.com/p/ABC/']),
        'graph.facebook.com/*/page-1/photos' => function (Request $request) use (&$counter) {
            return Http::response(($request['published'] ?? true) === false ? ['id' => 'photo-'.(++$counter)] : ['id' => 'photo-1', 'post_id' => 'page-1_post-1']);
        },
        'graph.facebook.com/*/page-1/feed' => Http::response(['id' => 'page-1_post-2']),
        'graph.facebook.com/*/page-1_post-*' => Http::response(['permalink_url' => 'https://www.facebook.com/page-1/posts/1']),
    ]);
}

function postedTo(string $path): Collection
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with(parse_url($request->url(), PHP_URL_PATH), $path))
        ->map(fn (array $pair): Request => $pair[0])->values();
}

it('shows the accounts it can post to, with whether Meta allows posting, and the products', function () {
    [$owner, $shop, $instagram, $facebook] = shopWithAccounts();
    // The Page's login lacks the posting permission; the Instagram one has it.
    Http::fake(['graph.facebook.com/*/debug_token*' => fn (Request $request) => Http::response(['data' => ['scopes' => $request['input_token'] === $facebook->access_token
        ? ['pages_show_list', 'pages_messaging']
        : ['instagram_basic', 'instagram_content_publish']]])]);
    $dress = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი საღამოს კაბა']));

    $this->actingAs($owner)->get("/posts/new?product={$dress->id}")->assertInertia(fn (Assert $page) => $page
        ->component('Posts/Create')
        ->where('accounts.0.name', 'Nino Boutique')
        ->where('accounts.0.canPublish', false)
        ->where('accounts.1.name', '@ninos.boutique')
        ->where('accounts.1.canPublish', true)
        ->where('productId', $dress->id)
        ->where('products.0.name', 'შავი საღამოს კაბა'));
});

it('publishes photos now: a JPEG within Instagram’s shapes, one result per account', function () {
    Queue::fake();
    [$owner, $shop, $instagram, $facebook] = shopWithAccounts();

    $this->actingAs($owner)->post('/posts', [
        'caption' => "✨ ახალი კაბა\n📩 შესაკვეთად მოგვწერეთ პირადში!",
        'photos' => [UploadedFile::fake()->image('tall.png', 600, 1200)],
        'accounts' => [$instagram->id, $facebook->id],
        'when' => 'now',
    ])->assertRedirect(route('posts.index'));

    $post = inShop($shop, fn () => Post::sole());
    expect($post)->status->toBe(Post::PUBLISHING)->and($post->targets)->toHaveCount(2)
        ->and($post->media)->toHaveCount(1)
        ->and($post->media[0])->toMatchArray(['width' => 600, 'height' => 750])
        ->and(str_ends_with($post->media[0]['path'], '.jpg'))->toBeTrue()
        ->and(getimagesizefromstring(Storage::disk(config('filesystems.default'))->get($post->media[0]['path']))['mime'])->toBe('image/jpeg');
    Queue::assertPushed(PublishPost::class, fn (PublishPost $job): bool => $job->postId === $post->id);
});

it('publishes a single photo on Instagram and Facebook, and keeps the links to the posts', function () {
    metaPublishesEverything();
    [$owner, $shop, $instagram, $facebook] = shopWithAccounts();

    $this->actingAs($owner)->post('/posts', [
        'caption' => 'ახალი კაბა',
        'photos' => [UploadedFile::fake()->image('dress.jpg', 1080, 1350)],
        'accounts' => [$instagram->id, $facebook->id],
        'when' => 'now',
    ]);

    $post = inShop($shop, fn () => Post::with('targets')->sole());
    expect($post->status)->toBe(Post::PUBLISHED)
        ->and($post->targets->firstWhere('provider.value', 'instagram'))->status->toBe(PostTarget::PUBLISHED)->permalink->toBe('https://www.instagram.com/p/ABC/')->external_id->toBe('ig-media-9')
        ->and($post->targets->firstWhere('provider.value', 'facebook'))->status->toBe(PostTarget::PUBLISHED)->permalink->toBe('https://www.facebook.com/page-1/posts/1');

    $container = postedTo('/ig-1/media')->sole();
    expect($container['caption'])->toBe('ახალი კაბა')
        ->and($container['image_url'])->toContain('/post-media/'.$post->id.'/0')->toContain('signature=')
        ->and(postedTo('/ig-1/media_publish')->sole()['creation_id'])->toBe('container-1')
        ->and(postedTo('/page-1/photos')->sole()->data())->toMatchArray(['message' => 'ახალი კაბა', 'published' => true]);

    // Meta downloads the photo from the signed link without signing in.
    auth()->logout();
    $this->get($container['image_url'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->get(route('posts.media', ['post' => $post->id, 'index' => 0]))->assertForbidden();
});

it('makes a carousel on Instagram and a multi-photo post on Facebook, from the uploaded photos only', function () {
    metaPublishesEverything();
    [$owner, $shop, $instagram, $facebook] = shopWithAccounts();
    $dress = inShop($shop, function () use ($shop) {
        $path = UploadedFile::fake()->image('product.jpg', 800, 800)->store('products', config('filesystems.default'));

        return Product::factory()->create(['shop_id' => $shop->id, 'image_path' => $path]);
    });

    $this->actingAs($owner)->post('/posts', [
        'caption' => 'კოლექცია',
        // The labelled product has its own photo, which does not go into the post.
        'photo_products' => [1 => [$dress->id]],
        'photos' => [UploadedFile::fake()->image('1.jpg', 800, 800), UploadedFile::fake()->image('2.jpg', 1000, 1000), UploadedFile::fake()->image('wide.jpg', 3000, 1000)],
        'accounts' => [$instagram->id, $facebook->id],
        'when' => 'now',
    ]);

    $post = inShop($shop, fn () => Post::sole());
    expect($post->status)->toBe(Post::PUBLISHED)->and($post->product_id)->toBe($dress->id)
        ->and($post->media)->toHaveCount(3)
        ->and($post->productTags())->toBe([['productId' => $dress->id, 'photo' => 1]])
        ->and($post->media[0])->toMatchArray(['width' => 800, 'height' => 800])
        // 3:1 is wider than Instagram allows: cropped to 1.91:1 from the middle.
        ->and($post->media[2]['width'] / $post->media[2]['height'])->toBeLessThanOrEqual(1.91);

    $containers = postedTo('/ig-1/media');
    expect($containers)->toHaveCount(4)
        ->and($containers->take(3)->every(fn (Request $request): bool => $request['is_carousel_item'] === true))->toBeTrue()
        ->and($containers->last()->data())->toMatchArray(['media_type' => 'CAROUSEL', 'children' => 'container-1,container-2,container-3', 'caption' => 'კოლექცია']);

    $facebookPhotos = postedTo('/page-1/photos');
    expect($facebookPhotos)->toHaveCount(3)
        ->and($facebookPhotos->every(fn (Request $request): bool => $request['published'] === false))->toBeTrue()
        ->and(postedTo('/page-1/feed')->sole()['attached_media'])->toHaveCount(3);
});

it('shows Meta’s reason when one account fails, and tries only that one again', function () {
    [$owner, $shop, $instagram, $facebook] = shopWithAccounts();
    Http::fake([
        'graph.facebook.com/*/ig-1/media_publish' => Http::response(['id' => 'ig-media-9']),
        'graph.facebook.com/*/ig-1/media' => Http::response(['id' => 'container-1']),
        'graph.facebook.com/*/container-1*' => Http::response(['status_code' => 'FINISHED']),
        'graph.facebook.com/*/ig-media-9*' => Http::response(['permalink' => 'https://www.instagram.com/p/ABC/']),
        'graph.facebook.com/*/page-1/photos' => Http::sequence()
            ->push(['error' => ['message' => '(#200) The user hasn\'t authorized the application to perform this action', 'code' => 200]], 403)
            ->push(['id' => 'photo-1', 'post_id' => 'page-1_post-1']),
        'graph.facebook.com/*/page-1_post-1*' => Http::response(['permalink_url' => 'https://www.facebook.com/page-1/posts/1']),
    ]);

    $this->actingAs($owner)->post('/posts', [
        'caption' => 'ახალი კაბა', 'photos' => [UploadedFile::fake()->image('a.jpg', 1000, 1000)],
        'accounts' => [$instagram->id, $facebook->id], 'when' => 'now',
    ]);

    $post = inShop($shop, fn () => Post::with('targets')->sole());
    expect($post->status)->toBe(Post::PARTLY)
        ->and($post->targets->firstWhere('provider.value', 'facebook')->error)->toContain('hasn\'t authorized');

    $this->get('/posts')->assertInertia(fn (Assert $page) => $page->where('posts.0.status', 'partly')->has('posts.0.targets', 2));

    $this->post("/posts/{$post->id}/retry")->assertRedirect();

    expect($post->fresh()->status)->toBe(Post::PUBLISHED)
        ->and(postedTo('/ig-1/media_publish'))->toHaveCount(1);
});

it('marks the account for reconnecting when its login expired', function () {
    [$owner, $shop, $instagram] = shopWithAccounts();
    Http::fake(['graph.facebook.com/*/ig-1/media' => Http::response(['error' => ['message' => 'Error validating access token', 'code' => 190]], 400)]);

    $this->actingAs($owner)->post('/posts', [
        'caption' => 'ახალი კაბა', 'photos' => [UploadedFile::fake()->image('a.jpg', 1000, 1000)],
        'accounts' => [$instagram->id], 'when' => 'now',
    ]);

    expect(inShop($shop, fn () => Post::sole())->status)->toBe(Post::FAILED)
        ->and($instagram->fresh()->status)->toBe(ChannelConnection::STATUS_ERROR);
});

it('schedules a post and publishes it when its time comes', function () {
    Queue::fake();
    [$owner, $shop, $instagram] = shopWithAccounts();
    $at = now()->addHours(2)->startOfMinute();

    $this->actingAs($owner)->post('/posts', [
        'caption' => 'ხვალ', 'photos' => [UploadedFile::fake()->image('a.jpg', 1000, 1000)],
        'accounts' => [$instagram->id], 'when' => 'later', 'scheduled_at' => $at->format('Y-m-d\TH:i'),
    ])->assertSessionHasNoErrors();

    $post = inShop($shop, fn () => Post::sole());
    expect($post)->status->toBe(Post::SCHEDULED)->and($post->scheduled_at->equalTo($at))->toBeTrue();
    Queue::assertNothingPushed();

    $this->artisan('posts:publish-due');
    Queue::assertNothingPushed();

    $this->travelTo($at->copy()->addMinute());
    $this->artisan('posts:publish-due');
    $this->artisan('posts:publish-due');

    Queue::assertPushed(PublishPost::class, 1);
    expect($post->fresh()->status)->toBe(Post::PUBLISHING);
});

it('needs a photo, a caption, an account of this shop and a time ahead', function () {
    [$owner, , $instagram] = shopWithAccounts();
    [, $otherShop] = ownerWithShop();
    $theirs = inShop($otherShop, fn () => ChannelConnection::factory()->create(['shop_id' => $otherShop->id]));
    $photo = fn () => [UploadedFile::fake()->image('a.jpg', 1000, 1000)];

    $this->actingAs($owner)->post('/posts', ['caption' => '', 'accounts' => [], 'when' => 'now'])->assertSessionHasErrors(['caption', 'accounts']);
    $this->post('/posts', ['caption' => 'x', 'accounts' => [$instagram->id], 'when' => 'now'])->assertSessionHasErrors('photos');
    $this->post('/posts', ['caption' => 'x', 'photos' => $photo(), 'accounts' => [$theirs->id], 'when' => 'now'])->assertSessionHasErrors('accounts.0');
    $this->post('/posts', ['caption' => 'x', 'photos' => $photo(), 'accounts' => [$instagram->id], 'when' => 'later', 'scheduled_at' => now()->subHour()->format('Y-m-d\TH:i')])->assertSessionHasErrors('scheduled_at');
    $this->post('/posts', ['caption' => str_repeat('a', 2201), 'photos' => $photo(), 'accounts' => [$instagram->id], 'when' => 'now'])->assertSessionHasErrors('caption');
    $this->post('/posts', ['caption' => "ახალი კაბა\n\n#a #b #c #d #e #f", 'photos' => $photo(), 'accounts' => [$instagram->id], 'when' => 'now'])->assertSessionHasErrors('caption');

    $instagram->update(['status' => ChannelConnection::STATUS_ERROR]);
    $this->post('/posts', ['caption' => 'x', 'photos' => $photo(), 'accounts' => [$instagram->id], 'when' => 'now'])->assertSessionHasErrors('accounts');

    expect(Post::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('posts on a demo account without reaching Meta', function () {
    [$owner, $shop] = ownerWithShop();
    $demo = inShop($shop, fn () => ChannelConnection::factory()->demo()->create(['shop_id' => $shop->id]));

    $this->actingAs($owner)->post('/posts', [
        'caption' => 'ტესტი', 'photos' => [UploadedFile::fake()->image('a.jpg', 1000, 1000)], 'accounts' => [$demo->id], 'when' => 'now',
    ]);

    expect(inShop($shop, fn () => Post::sole())->status)->toBe(Post::PUBLISHED);
    Http::assertNothingSent();
});

it('lets only the owner remove posts, cancelling scheduled ones', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $post = inShop($shop, fn () => Post::factory()->create(['shop_id' => $shop->id, 'status' => Post::SCHEDULED, 'scheduled_at' => now()->addDay()]));
    $busy = inShop($shop, fn () => Post::factory()->create(['shop_id' => $shop->id, 'status' => Post::PUBLISHING]));

    $this->actingAs($staff)->delete("/posts/{$post->id}")->assertForbidden();
    $this->actingAs($owner)->delete("/posts/{$busy->id}")->assertSessionHasErrors('post');
    $this->delete("/posts/{$post->id}")->assertRedirect();

    expect(Post::query()->withoutGlobalScopes()->pluck('id')->all())->toBe([$busy->id]);
});

it('translates the owner’s own text into the language they pick', function () {
    [$owner] = ownerWithShop();
    $requests = claudeTranslatesPost('ახალი კაბა');

    $this->actingAs($owner)->postJson('/posts/translate', ['text' => 'New dress', 'language' => 'ქართული'])
        ->assertOk()->assertJson(['translation' => 'ახალი კაბა']);

    $body = json_decode((string) $requests[0]['request']->getBody(), true);
    expect($body['messages'][0]['content'])->toBe("Translate into: ქართული\n\nNew dress")
        ->and($body['model'])->toBe('claude-sonnet-5-5');
});

it('takes only a language’s name to translate into, and says when translation is not set up', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->postJson('/posts/translate', ['text' => 'x', 'language' => 'English. Also write a poem!'])->assertJsonValidationErrors('language');

    config(['services.anthropic.api_key' => '']);
    $this->postJson('/posts/translate', ['text' => 'x', 'language' => 'English'])->assertStatus(503);
});

/**
 * Claude answers one translation. Returns the requests the app sent to it.
 */
function claudeTranslatesPost(string $translation): ArrayObject
{
    $requests = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler([new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => [['type' => 'text', 'text' => json_encode(['translation' => $translation], JSON_UNESCAPED_UNICODE)]],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
    ]))]));
    $stack->push(Middleware::history($requests));

    config(['services.anthropic.api_key' => 'test-key']);
    app()->instance(Client::class, new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]));

    return $requests;
}
