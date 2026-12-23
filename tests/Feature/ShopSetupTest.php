<?php

use App\Models\ChannelConnection;
use App\Models\KnowledgeEntry;
use App\Models\Product;
use App\Models\ProductPhoto;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Models\User;
use App\Services\Catalog\PromotionPricer;
use App\Support\BookingRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
| What a new shop sets up before it sells: product descriptions and extra photos, answers to common questions,
| delivery prices by place and delivery times, and the first-steps guide that walks the owner through all of it.
*/

/**
 * @return array<string, mixed>
 */
function setupProductPayload(array $overrides = []): array
{
    return [
        'name' => 'ვარდების თაიგული',
        'sell_price' => '120',
        'cost_price' => '50',
        'is_active' => true,
        'variants' => [['size' => '', 'color' => '', 'stock_qty' => 5]],
        ...$overrides,
    ];
}

it('saves a product description and extra photos, and removes photos the owner takes away', function () {
    Storage::fake('local');
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/products', setupProductPayload([
        'description' => "11 წითელი ვარდი\nშეფუთვით",
        'photos' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')],
    ]))->assertSessionHasNoErrors();

    $product = inShop($shop, fn () => Product::with('photos', 'variants')->sole());
    expect($product->description)->toBe("11 წითელი ვარდი\nშეფუთვით")
        ->and($product->photos)->toHaveCount(2)
        ->and($product->photos->every(fn (ProductPhoto $photo) => $photo->shop_id === $shop->id))->toBeTrue();
    $removed = $product->photos[0];
    Storage::disk('local')->assertExists($removed->path);

    $this->get("/products/{$product->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->where('product.description', "11 წითელი ვარდი\nშეფუთვით")
        ->has('product.photos', 2));

    $this->put("/products/{$product->id}", setupProductPayload([
        'remove_photos' => [$removed->id],
        'variants' => [['id' => $product->variants[0]->id, 'size' => '', 'color' => '', 'stock_qty' => 5]],
    ]))->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => ProductPhoto::count()))->toBe(1);
    Storage::disk('local')->assertMissing($removed->path);
});

it('keeps a product to eight extra photos and deletes them all with the product', function () {
    Storage::fake('local');
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/products', setupProductPayload([
        'photos' => array_map(fn (int $i) => UploadedFile::fake()->image("p{$i}.jpg"), range(1, 9)),
    ]))->assertSessionHasErrors('photos');

    $this->post('/products', setupProductPayload(['photos' => [UploadedFile::fake()->image('a.jpg')]]))->assertSessionHasNoErrors();
    $product = inShop($shop, fn () => Product::with('photos')->sole());
    $path = $product->photos[0]->path;

    $this->delete("/products/{$product->id}")->assertRedirect('/products');

    expect(inShop($shop, fn () => ProductPhoto::count()))->toBe(0);
    Storage::disk('local')->assertMissing($path);
});

it('gives the website the description, the extra photos and the shop answers, and serves those photos', function () {
    Storage::fake('local');
    $shop = Shop::factory()->create(['settings' => ['faq' => "Do you deliver on Sunday?\nYes."]]);
    ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'subdomain' => 'flowers']);
    [$product, $photo] = inShop($shop, function () use ($shop) {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'description' => 'Fresh every morning']);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => null, 'color' => null, 'stock_qty' => 3]);
        Storage::disk('local')->put('products/extra.jpg', UploadedFile::fake()->image('extra.jpg')->getContent());

        return [$product, ProductPhoto::factory()->create(['product_id' => $product->id, 'path' => 'products/extra.jpg'])];
    });

    $response = $this->getJson('/storefront/flowers/catalog.json')->assertOk();
    $item = collect($response->json('products'))->firstWhere('id', $product->id);

    expect($item['description'])->toBe('Fresh every morning')
        ->and($item['gallery'])->toHaveCount(1)
        ->and($response->json('shop.faq'))->toBe("Do you deliver on Sunday?\nYes.");

    $this->get("/storefront/flowers/images/{$product->id}/photos/{$photo->id}")->assertOk()->assertHeader('Access-Control-Allow-Origin', '*');
    $this->get('/storefront/flowers/images/'.$product->id.'/photos/'.($photo->id + 1))->assertNotFound();
});

it('saves delivery prices by place, delivery times and answers, and keeps them when a form leaves them out', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/shop', [
        'name' => $shop->name,
        'delivery_fee' => '10',
        'delivery_zones' => [['name' => 'თბილისი', 'fee' => '5'], ['name' => 'რუსთავი', 'fee' => '8,50'], ['name' => '', 'fee' => '']],
        'delivery_slots' => ['10:00–13:00', ' ', '16:00–19:00'],
        'same_day_until' => '14:00',
        'faq' => [['question' => 'საჩუქრად შეფუთავთ?', 'answer' => 'ვაკეთებთ საჩუქრის შეფუთვას.']],
    ])->assertSessionHasNoErrors();

    $shop->refresh();
    expect($shop->deliveryZones())->toBe([['name' => 'თბილისი', 'fee' => 500], ['name' => 'რუსთავი', 'fee' => 850]])
        ->and($shop->deliverySlots())->toBe(['10:00–13:00', '16:00–19:00'])
        ->and($shop->sameDayUntil())->toBe('14:00')
        ->and($shop->faq())->toBe("საჩუქრად შეფუთავთ?\nვაკეთებთ საჩუქრის შეფუთვას.")
        ->and($shop->deliveryFeeFor('თბილისი, ვაკე'))->toBe(500)
        ->and($shop->deliveryFeeFor('რუსთავი'))->toBe(850)
        ->and($shop->deliveryFeeFor('ბათუმი'))->toBe(1000)
        ->and($shop->deliveryFeeFor(null))->toBe(1000);

    $this->put('/settings/shop', ['name' => $shop->name, 'delivery_fee' => '10'])->assertSessionHasNoErrors();
    expect($shop->fresh()->deliveryZones())->toHaveCount(2)->and($shop->fresh()->faq())->not->toBeNull();

    $this->put('/settings/shop', ['name' => $shop->name, 'delivery_zones' => [['name' => '', 'fee' => '5']]])->assertSessionHasErrors('delivery_zones.0.name');
    $this->put('/settings/shop', ['name' => $shop->name, 'delivery_zones' => [['name' => 'ვაკე', 'fee' => 'free']]])->assertSessionHasErrors('delivery_zones.0.fee');
});

it('prices courier delivery by the buyer’s city', function () {
    $shop = Shop::factory()->create(['settings' => ['delivery_fee' => 1000, 'delivery_zones' => [['name' => 'თბილისი', 'fee' => 500]]]]);
    $product = inShop($shop, fn () => Product::factory()->withVariants()->create(['shop_id' => $shop->id, 'sell_price' => 2000]));
    $quote = fn (?string $city) => inShop($shop, fn () => app(PromotionPricer::class)->quote([['productId' => $product->id, 'quantity' => 1]], $shop, delivery: 'courier', city: $city));

    expect($quote('თბილისი')['deliveryFee'])->toBe(500)
        ->and($quote('თბილისი')['total'])->toBe(2500)
        ->and($quote('ქუთაისი')['deliveryFee'])->toBe(1000)
        ->and($quote(null)['deliveryFee'])->toBe(1000);
});

it('walks a new owner through the first steps, ticking them off from what the shop has', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['phone' => null, 'city' => null]);

    $this->actingAs($owner)->get('/start')->assertInertia(fn (Assert $page) => $page
        ->component('Start/Index')
        ->where('steps', collect(['shop', 'products', 'delivery', 'channels', 'assistant', 'website', 'answers'])->map(fn (string $key) => ['key' => $key, 'done' => false])->all())
        ->where('hidden', false));

    $this->get('/orders')->assertInertia(fn (Assert $page) => $page->where('setup', ['done' => 0, 'total' => 7, 'next' => 'shop']));

    $shop->update(['phone' => '+995555000111', 'city' => 'თბილისი', 'settings' => [...$shop->settings, 'delivery_fee' => 500, 'faq' => 'Yes.']]);
    inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id]));
    ChannelConnection::factory()->create(['shop_id' => $shop->id]);

    $this->get('/orders')->assertInertia(fn (Assert $page) => $page->where('setup', ['done' => 5, 'total' => 7, 'next' => 'assistant']));

    $this->put('/settings/ai/assistant', ['enabled' => true])->assertRedirect();
    $this->get('/orders')->assertInertia(fn (Assert $page) => $page->where('setup', ['done' => 6, 'total' => 7, 'next' => 'website']));

    ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]);
    $this->get('/orders')->assertInertia(fn (Assert $page) => $page->where('setup', null));
});

it('keeps the assistant step after the free trial ended without a plan', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->startTrial(eligible: false);

    $this->actingAs($owner)->get('/start')->assertInertia(fn (Assert $page) => $page
        ->where('steps', fn ($steps) => collect($steps)->pluck('key')->all() === ['shop', 'products', 'delivery', 'channels', 'assistant', 'website', 'answers']));
});

it('lets the owner hide the guide and bring it back from More, and keeps it from staff', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    $this->actingAs($staff)->get('/start')->assertForbidden();
    $this->actingAs($staff)->post('/start/hide')->assertForbidden();

    $this->actingAs($owner)->post('/start/hide')->assertRedirect();
    $this->get('/orders')->assertInertia(fn (Assert $page) => $page->where('setup', null));

    $this->post('/start/restart')->assertRedirect('/start');
    $this->get('/orders')->assertInertia(fn (Assert $page) => $page->whereNot('setup', null));
});

it('starts an owner on the first steps after signing in while the shop is still empty, and staff on the orders', function () {
    config(['businessos.auth.login_code' => false]);
    [$owner, $shop] = ownerWithShop(['email' => 'new@example.com']);
    $staff = staffOf($shop, ['email' => 'staff@example.com']);

    $this->post('/login', ['identifier' => 'new@example.com', 'password' => 'password'])->assertRedirect(route('start'));
    auth()->logout();
    $this->post('/login', ['identifier' => 'staff@example.com', 'password' => 'password'])->assertRedirect(route('orders.index'));
    auth()->logout();

    inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id]));
    $this->post('/login', ['identifier' => 'new@example.com', 'password' => 'password'])->assertRedirect(route('home'));
});

it('splits questions written as one text before into separate questions and answers', function () {
    $shop = Shop::factory()->create(['settings' => ['faq' => "Do you deliver on Sunday?\nYes.\n\nGift wrapping is free."]]);

    expect($shop->faqItems())->toBe([
        ['question' => 'Do you deliver on Sunday?', 'answer' => 'Yes.'],
        ['question' => '', 'answer' => 'Gift wrapping is free.'],
    ]);
});

it('saves question and answer pairs, dropping blank rows and asking for the missing half', function () {
    [$owner, $shop] = ownerWithShop();
    $save = fn (array $faq) => $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'faq' => $faq]);

    $save([['question' => '', 'answer' => ''], ['question' => 'Do you deliver?', 'answer' => '']])->assertSessionHasErrors('faq.1.answer');
    $save([['question' => '', 'answer' => ''], ['question' => 'Do you deliver?', 'answer' => "Yes.\nNext day."]])->assertSessionHasNoErrors();

    expect($shop->refresh()->faqItems())->toBe([['question' => 'Do you deliver?', 'answer' => "Yes.\nNext day."]]);

    $save([])->assertSessionHasNoErrors();

    expect($shop->refresh()->faq())->toBeNull();
});

/**
 * @return array{done: int, total: int, next: string|null}|null
 */
function setupCardOn(string $page): ?array
{
    $setup = null;
    test()->get($page)->assertOk()->assertInertia(function (Assert $inertia) use (&$setup): void {
        $setup = $inertia->toArray()['props']['setup'];
    });

    return $setup;
}

it('gives an AI responder its own steps and ticks them off', function () {
    $shop = Shop::factory()->responder()->create(['phone' => null, 'city' => null]);
    $this->actingAs(User::factory()->owner($shop)->create());

    $this->get('/start')->assertInertia(fn (Assert $page) => $page->component('Start/Index')
        ->where('steps', fn ($steps) => collect($steps)->pluck('key')->all() === ['shop', 'channels', 'knowledge', 'assistant']));
    expect(setupCardOn('/inbox'))->toBe(['done' => 0, 'total' => 4, 'next' => 'shop']);

    $shop->update(['phone' => '+995555000111', 'city' => 'თბილისი']);
    ChannelConnection::factory()->create(['shop_id' => $shop->id]);
    expect(setupCardOn('/inbox'))->toBe(['done' => 2, 'total' => 4, 'next' => 'knowledge']);

    inShop($shop, fn () => KnowledgeEntry::factory()->create(['shop_id' => $shop->id]));
    $this->put('/settings/ai/assistant', ['enabled' => true]);
    expect(setupCardOn('/inbox'))->toBeNull();
});

it('gives a clinic and an appointments business the booking steps and ticks them off', function (string $type) {
    $shop = Shop::factory()->clinic()->create();
    $owner = User::factory()->owner($shop)->create();
    $shop->update(['business_type' => $type, 'phone' => '+995555000111', 'city' => 'თბილისი', 'settings' => []]);
    $this->actingAs($owner);

    $this->get('/start')->assertInertia(fn (Assert $page) => $page
        ->where('steps', fn ($steps) => collect($steps)->pluck('key')->all() === ['shop', 'hours', 'services', 'doctors', 'channels', 'assistant', 'knowledge', 'booking_page']));
    expect(setupCardOn('/calendar'))->toBe(['done' => 1, 'total' => 8, 'next' => 'hours']);

    BookingRules::save($shop, ['hours' => [['weekday' => 1, 'start' => '10:00', 'end' => '18:00']]]);
    $service = clinicService($shop, 30);
    expect(setupCardOn('/calendar')['next'])->toBe('doctors');

    clinicDoctor($shop, [$service]);
    expect(setupCardOn('/calendar'))->toBe(['done' => 4, 'total' => 8, 'next' => 'channels']);

    // A new service nobody does yet has no free times: the step is open again.
    clinicService($shop, 30);
    expect(setupCardOn('/calendar')['next'])->toBe('doctors');
})->with(['clinic', 'appointments']);

it('starts the owner of an empty clinic or responder on the first steps, until they hide them or add something', function () {
    config(['businessos.auth.login_code' => false]);
    $shop = Shop::factory()->responder()->create();
    User::factory()->owner($shop)->create(['email' => 'new@example.com']);
    $login = function () {
        auth()->logout();

        return $this->post('/login', ['identifier' => 'new@example.com', 'password' => 'password']);
    };

    $login()->assertRedirect(route('start'));
    $this->post('/start/hide')->assertRedirect(route('inbox.index'));
    $login()->assertRedirect(route('inbox.index'));

    $this->post('/start/restart')->assertRedirect(route('start'));
    inShop($shop, fn () => KnowledgeEntry::factory()->create(['shop_id' => $shop->id]));
    $login()->assertRedirect(route('inbox.index'));

    $shop->update(['business_type' => 'appointments']);
    $login()->assertRedirect(route('start'));
    clinicService($shop, 30);
    $login()->assertRedirect(route('calendar.index'));
});
