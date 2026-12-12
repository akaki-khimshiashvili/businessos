<?php

use App\Enums\ShopType;
use App\Models\ChannelConnection;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Services\Catalog\ProductCategories;
use App\Services\Website\StorefrontBundle;
use App\Services\Website\StorefrontLinks;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
| The buyer's side: the public catalog a shop website reads, its photos and pages, and links from it pasted into chats.
*/

function boutiqueWithWebsite(): array
{
    $shop = Shop::factory()->create(['name' => 'ნინოს ბუტიკი', 'phone' => '+995555000111', 'settings' => ['type' => 'clothing', 'delivery_fee' => 500]]);
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'subdomain' => 'ninos-butiki']);

    $products = inShop($shop, function () use ($shop) {
        $dress = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი საღამოს კაბა', 'category' => 'კაბები', 'sell_price' => 11900, 'cost_price' => 4000]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $dress->id, 'size' => 'M', 'color' => 'შავი', 'stock_qty' => 2]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $dress->id, 'size' => 'L', 'color' => 'შავი', 'stock_qty' => 0]);

        $bag = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'ტყავის ჩანთა', 'category' => 'ჩანთები', 'sell_price' => 13900]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $bag->id, 'size' => null, 'color' => 'შავი', 'stock_qty' => 0]);

        $hidden = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'პიჟამა', 'is_active' => false]);

        return compact('dress', 'bag', 'hidden');
    });

    return [$shop, $website, $products];
}

it('gives the website the active products with prices and availability, never costs or stock counts', function () {
    [, $website, $products] = boutiqueWithWebsite();

    $response = $this->getJson('/storefront/ninos-butiki/catalog.json')
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*');

    $dress = collect($response->json('products'))->firstWhere('id', $products['dress']->id);
    expect(collect($response->json('products'))->pluck('id')->all())->not->toContain($products['hidden']->id)
        ->and($dress)->toMatchArray(['name' => 'შავი საღამოს კაბა', 'category' => 'კაბები', 'price' => 11900, 'regularPrice' => null, 'available' => true, 'fewLeft' => true])
        ->and($dress['slug'])->toBe($products['dress']->id.'-shavi-saghamos-kaba')
        ->and($dress['variants'])->toBe([['size' => 'M', 'color' => 'შავი', 'available' => true], ['size' => 'L', 'color' => 'შავი', 'available' => false]])
        ->and($response->getContent())->not->toContain('cost_price')->not->toContain('4000')->not->toContain('stock_qty')
        ->and($response->json('shop'))->toMatchArray(['name' => 'ნინოს ბუტიკი', 'deliveryFee' => 500])
        ->and($response->json('contacts.whatsapp.url'))->toBe('https://wa.me/995555000111')
        ->and($response->json('template'))->toBe($website->template->value);
});

it('shows sale prices from running promotions', function () {
    [$shop, , $products] = boutiqueWithWebsite();
    inShop($shop, fn () => Promotion::factory()->create(['shop_id' => $shop->id, 'name' => 'ზამთრის ფასდაკლება', 'type' => 'percent', 'settings' => ['percent' => 20], 'all_products' => true]));

    $dress = collect($this->getJson('/storefront/ninos-butiki/catalog.json')->json('products'))->firstWhere('id', $products['dress']->id);

    expect($dress)->toMatchArray(['price' => 9520, 'regularPrice' => 11900, 'sale' => 'ზამთრის ფასდაკლება']);
});

it('leaves sold-out items out when the owner hides them', function () {
    [, $website, $products] = boutiqueWithWebsite();
    $website->update(['settings' => ['show_sold_out' => false]]);

    $ids = collect($this->getJson('/storefront/ninos-butiki/catalog.json')->json('products'))->pluck('id');

    expect($ids->all())->toContain($products['dress']->id)->not->toContain($products['bag']->id);
});

it('links the order buttons to the connected accounts the owner left on', function () {
    [$shop, $website] = boutiqueWithWebsite();
    inShop($shop, function () use ($shop) {
        ChannelConnection::factory()->create(['shop_id' => $shop->id, 'provider' => 'instagram', 'username' => 'ninos.butiki', 'is_demo' => false]);
        ChannelConnection::factory()->create(['shop_id' => $shop->id, 'provider' => 'facebook', 'external_id' => '1457', 'name' => 'Nino', 'is_demo' => false]);
    });
    $website->update(['settings' => ['contacts' => ['messenger' => false]]]);

    $contacts = $this->getJson('/storefront/ninos-butiki/catalog.json')->json('contacts');

    expect($contacts['instagram'])->toBe(['name' => '@ninos.butiki', 'url' => 'https://ig.me/m/ninos.butiki'])
        ->and($contacts['messenger'])->toBeNull();
});

it('answers closed for a site that is offline or never published, and not found for an unknown one', function () {
    ShopWebsite::factory()->create(['subdomain' => 'draft-shop']);

    $this->getJson('/storefront/draft-shop/catalog.json')->assertStatus(410);
    $this->getJson('/storefront/nobody/catalog.json')->assertNotFound();
});

it('serves this app’s own copy of the site at /s/{name}', function () {
    [, $website] = boutiqueWithWebsite();
    $website->update(['host' => 'local']);

    $this->withoutVite()->get('/s/ninos-butiki/p/1-anything')->assertOk()->assertSee('ნინოს ბუტიკი')->assertSee('store-data', false);
    $this->get('/s/someone-else')->assertNotFound();
});

it('finds the product from a website link a buyer pasted into a chat', function () {
    [$shop, , $products] = boutiqueWithWebsite();
    $other = ShopWebsite::factory()->live()->create(['subdomain' => 'other-shop']);

    $ids = inShop($shop, fn () => app(StorefrontLinks::class)->productIds(
        "გამარჯობა! მინდა შევუკვეთო:\nშავი საღამოს კაბა (ზომა: M)\nhttps://ninos-butiki.netlify.app/p/{$products['dress']->id}-shavi-saghamos-kaba\n"
        ."https://other-shop.netlify.app/p/{$products['bag']->id}-x https://ninos-butiki.netlify.app/p/999999-gone",
    ));

    expect($ids)->toBe([$products['dress']->id]);
});

it('guesses categories from product names, in the shop’s kind of shelves', function (string $name, ShopType $type, ?string $category) {
    expect(app(ProductCategories::class)->guess($name, $type, 'en'))->toBe($category);
})->with([
    ['შავი საღამოს კაბა', ShopType::Clothing, 'Dresses'],
    ['ბავშვის კომბინეზონი', ShopType::Clothing, 'Kids'],
    ['პიჟამის კომპლექტი', ShopType::Clothing, 'Sleepwear'],
    ['Oversized hoodie', ShopType::Clothing, 'Knitwear and hoodies'],
    ['Laptop stand', ShopType::Clothing, null],
    ['Gaming laptop', ShopType::Electronics, 'Computers'],
    ['ვერცხლის საყურე', ShopType::Jewelry, 'Earrings'],
    ['წაბლის თაფლი', ShopType::Food, 'Honey and jam'],
    ['Something', ShopType::Other, null],
]);

it('gives a new product a category from its name when none is picked, and keeps a picked one', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['type' => 'clothing']]);
    $variants = [['size' => 'M', 'color' => '', 'stock_qty' => 1]];

    $this->actingAs($owner)->post('/products', ['name' => 'ლინის კაბა', 'sell_price' => '79', 'variants' => $variants])->assertRedirect();
    $this->actingAs($owner)->post('/products', ['name' => 'ლინის მაისური', 'category' => 'ზაფხული', 'sell_price' => '29', 'variants' => $variants])->assertRedirect();

    $categories = inShop($shop, fn () => Product::query()->pluck('category', 'name'));
    expect($categories['ლინის კაბა'])->toBe(__('Dresses'))
        ->and($categories['ლინის მაისური'])->toBe('ზაფხული');
});

it('offers buyers exactly the payment methods the owner chose, named as the platform names them', function () {
    [$shop] = boutiqueWithWebsite();
    $shop->update(['settings' => [...$shop->settings, 'payment_methods' => ['bank_transfer', 'cod'], 'payment_details' => 'GE00TB0000000000000000']]);

    $response = $this->getJson('/storefront/ninos-butiki/catalog.json');

    expect($response->json('shop.paymentMethods'))->toBe(['bank_transfer', 'cod'])
        ->and($response->json('shop.paymentLabels.cod'))->toBe(['ka' => __('Cash on delivery', [], 'ka'), 'en' => 'Cash on delivery'])
        ->and($response->json('shop.paymentLabels.bank_transfer.en'))->toBe('Bank transfer')
        // Bank details go to buyers in the chat, never onto the public website.
        ->and($response->getContent())->not->toContain('GE00TB0000000000000000');
});

it('carries the shop currency in the catalog and opens foreign sites in English', function () {
    [$shop] = boutiqueWithWebsite();

    $this->getJson('/storefront/ninos-butiki/catalog.json')
        ->assertOk()
        ->assertJsonPath('shop.currency', 'GEL')
        ->assertJsonPath('shop.isGeorgian', true);

    $shop->update(['country' => 'US', 'currency' => 'USD']);

    $this->getJson('/storefront/ninos-butiki/catalog.json')
        ->assertOk()
        ->assertJsonPath('shop.currency', 'USD')
        ->assertJsonPath('shop.isGeorgian', false);
});

it('writes product page descriptions in the shop currency', function () {
    [$shop, $website] = boutiqueWithWebsite();
    $shop->update(['country' => 'US', 'currency' => 'USD']);

    $files = app(StorefrontBundle::class)->files($website);
    $page = collect($files)->first(fn (string $contents, string $path): bool => str_starts_with($path, 'p/'));

    expect($page)->toContain('name="description" content="$')->not->toContain('₾ ·');
});

it('uploads the photos with the site, so they show when the app cannot be reached', function () {
    Storage::fake(config('filesystems.default'));
    [$shop, $website] = boutiqueWithWebsite();
    $product = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'image_path' => "products/{$shop->id}/dress.jpg"]));
    Storage::disk(config('filesystems.default'))->put($product->image_path, UploadedFile::fake()->image('dress.jpg', 900, 1200)->getContent());

    $files = app(StorefrontBundle::class)->files($website);
    preg_match('#<script id="store-data" type="application/json">(.*?)</script>#s', $files['index.html'], $match);
    $photos = json_decode($match[1], true)['config']['photos'];
    $key = "/storefront/ninos-butiki/images/{$product->id}?v=".substr(md5($product->image_path), 0, 8);

    expect($photos)->toHaveKey($key);

    foreach ([400, 800, 1200] as $width) {
        expect($files)->toHaveKey("photos/{$photos[$key]}-{$width}.webp")
            ->and($files["photos/{$photos[$key]}-{$width}.webp"])->toStartWith('RIFF');
    }
});
