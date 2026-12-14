<?php

use App\Jobs\ImportShopifyProducts;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShopifyStore;
use App\Services\Shopify\ShopifyProductImporter;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

/*
| Importing a connected Shopify store's products into the catalog.
*/

beforeEach(function () {
    Storage::fake(config('filesystems.default'));
    config(['services.shopify.client_id' => 'sh-client', 'services.shopify.client_secret' => 'sh-secret']);
});

/**
 * @param  list<array<string, mixed>>  $variants
 * @param  list<string>  $images
 * @return array<string, mixed>
 */
function shopifyProductNode(string $id, string $title, array $variants, array $options = [['name' => 'Size', 'position' => 1], ['name' => 'Color', 'position' => 2]], array $images = [], string $status = 'ACTIVE'): array
{
    return [
        'id' => "gid://shopify/Product/{$id}",
        'title' => $title,
        'descriptionHtml' => '<p>Soft&nbsp;cotton</p><ul><li>100% cotton</li></ul>',
        'productType' => '',
        'status' => $status,
        'options' => $options,
        'media' => ['nodes' => array_map(fn (string $url): array => ['image' => ['url' => $url]], $images)],
        'variants' => ['nodes' => $variants],
    ];
}

/**
 * @return array<string, mixed>
 */
function shopifyVariantNode(string $id, string $sku, string $price, int $stock, array $selected, ?string $cost = null): array
{
    return [
        'id' => "gid://shopify/ProductVariant/{$id}",
        'sku' => $sku,
        'price' => $price,
        'inventoryQuantity' => $stock,
        'selectedOptions' => array_map(fn (string $name, string $value): array => ['name' => $name, 'value' => $value], array_keys($selected), array_values($selected)),
        'inventoryItem' => ['unitCost' => $cost !== null ? ['amount' => $cost] : null],
    ];
}

/**
 * @param  list<array<string, mixed>>  $products
 * @return array<string, mixed>
 */
function shopifyProductsPage(array $products, ?string $nextCursor = null): array
{
    return ['data' => ['products' => ['pageInfo' => ['hasNextPage' => $nextCursor !== null, 'endCursor' => $nextCursor], 'nodes' => $products]]];
}

/**
 * Answers the product count question apart, so a sequence of product pages is not used up by it.
 */
function shopifyPagesFake(ResponseSequence $pages, ?int $count = null): Closure
{
    return function ($request) use ($pages, $count) {
        $query = (string) ($request['query'] ?? '');

        return match (true) {
            str_contains($query, 'productsCount') => Http::response(['data' => ['productsCount' => ['count' => $count]]]),
            str_contains($query, 'locations(') => Http::response(shopifyLocationsData()),
            default => $pages($request),
        };
    };
}

/**
 * @return array<string, mixed>
 */
function shopifyLocationsData(): array
{
    return ['data' => ['locations' => ['nodes' => [
        ['id' => 'gid://shopify/Location/1', 'isActive' => true, 'fulfillsOnlineOrders' => false],
        ['id' => 'gid://shopify/Location/2', 'isActive' => true, 'fulfillsOnlineOrders' => true],
    ]]]];
}

function shopifyTestPng(): string
{
    $image = imagecreatetruecolor(20, 20);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

function shopifyImport(ShopifyStore $store): array
{
    return app(ShopifyProductImporter::class)->run($store);
}

it('imports products with variants, size and color, prices in tetri, stock and cost', function () {
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    Http::fake(['*/graphql.json' => Http::response(shopifyProductsPage([
        shopifyProductNode('1', 'Linen dress', [
            shopifyVariantNode('11', 'DRESS-1', '89.90', 3, ['Size' => 'M', 'Color' => 'Blue'], '40.00'),
            shopifyVariantNode('12', 'DRESS-1-L', '99.00', 0, ['Size' => 'L', 'Color' => 'Blue'], '45.50'),
            shopifyVariantNode('13', '', '99.00', -2, ['Size' => 'XL', 'Color' => 'Red']),
        ]),
        shopifyProductNode('2', 'Gift card', [shopifyVariantNode('21', '', '10', 5, ['Title' => 'Default Title'])], [['name' => 'Title', 'position' => 1]], status: 'DRAFT'),
    ]))]);

    expect(shopifyImport($store))->toBe(['created' => 2, 'updated' => 0, 'failed' => 0, 'photos' => 0, 'hidden' => 0]);

    inShop($shop, function () {
        $dress = Product::query()->where('name', 'Linen dress')->with('variants')->sole();

        expect($dress)
            ->shopify_id->toBe('gid://shopify/Product/1')
            ->sku->toBe('DRESS-1')
            ->sell_price->toBe(8990)
            ->cost_price->toBe(4000)
            ->is_active->toBeTrue()
            ->description->toBe('Soft cotton 100% cotton');
        expect($dress->variants->map(fn (ProductVariant $variant): array => [$variant->size, $variant->color, $variant->stock_qty, $variant->shopify_id])->all())->toBe([
            ['M', 'Blue', 3, 'gid://shopify/ProductVariant/11'],
            ['L', 'Blue', 0, 'gid://shopify/ProductVariant/12'],
            ['XL', 'Red', 0, 'gid://shopify/ProductVariant/13'],
        ]);

        $gift = Product::query()->where('name', 'Gift card')->with('variants')->sole();
        expect($gift->is_active)->toBeFalse()
            ->and($gift->variants)->toHaveCount(1)
            ->and($gift->variants[0]->size)->toBeNull()
            ->and($gift->variants[0]->color)->toBeNull();
    });
});

it('maps options by name, whatever their order, and by position when the names are unknown', function () {
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    Http::fake(['*/graphql.json' => Http::response(shopifyProductsPage([
        shopifyProductNode('1', 'Georgian tee', [shopifyVariantNode('11', 'T1', '20', 1, ['ფერი' => 'შავი', 'ზომა' => 'S'])], [['name' => 'ფერი', 'position' => 1], ['name' => 'ზომა', 'position' => 2]]),
        shopifyProductNode('2', 'Mug', [shopifyVariantNode('21', 'M1', '10', 1, ['Material' => 'Clay', 'Finish' => 'Matte'])], [['name' => 'Material', 'position' => 1], ['name' => 'Finish', 'position' => 2]]),
    ]))]);

    shopifyImport($store);

    inShop($shop, function () {
        $tee = ProductVariant::query()->whereHas('product', fn ($query) => $query->where('name', 'Georgian tee'))->sole();
        $mug = ProductVariant::query()->whereHas('product', fn ($query) => $query->where('name', 'Mug'))->sole();

        expect([$tee->size, $tee->color])->toBe(['S', 'შავი'])
            ->and([$mug->size, $mug->color])->toBe(['Clay', 'Matte']);
    });
});

it('updates a product found by SKU, then by its Shopify id on the next run, without duplicating', function () {
    Queue::fake(); // products made here would be sent to the connected store
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    $local = inShop($shop, function () use ($shop) {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'My own name', 'sku' => 'dress-1', 'sell_price' => 100, 'cost_price' => 50]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => 'M', 'color' => 'Blue', 'stock_qty' => 9]);

        return $product;
    });

    Http::fake(['*/graphql.json' => shopifyPagesFake(Http::sequence()
        ->push(shopifyProductsPage([shopifyProductNode('1', 'Linen dress', [shopifyVariantNode('11', 'DRESS-1', '89.90', 3, ['Size' => 'm', 'Color' => 'blue'])])]))
        ->push(shopifyProductsPage([shopifyProductNode('1', 'Linen summer dress', [shopifyVariantNode('11', 'NEW-SKU', '79.00', 7, ['Size' => 'M', 'Color' => 'Blue'])])])))]);

    expect(shopifyImport($store))->toMatchArray(['created' => 0, 'updated' => 1]);

    inShop($shop, function () use ($local) {
        $fresh = $local->fresh();
        expect($fresh)->name->toBe('My own name')->shopify_id->toBe('gid://shopify/Product/1')->sell_price->toBe(8990);
        expect($fresh->variants)->toHaveCount(1);
        expect($fresh->variants[0])->stock_qty->toBe(3)->shopify_id->toBe('gid://shopify/ProductVariant/11');
    });

    // Second run: the title changed in Shopify and so did the SKU; the Shopify id still finds the product.
    shopifyImport($store);

    inShop($shop, function () use ($local) {
        expect(Product::query()->count())->toBe(1)->and(ProductVariant::query()->count())->toBe(1);
        expect($local->fresh())->name->toBe('Linen summer dress')->sell_price->toBe(7900)->sku->toBe('dress-1');
        expect(ProductVariant::query()->sole()->stock_qty)->toBe(7);
    });
});

it('matches an existing product by name when there is no SKU or Shopify id', function () {
    Queue::fake(); // products made here would be sent to the connected store
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    $local = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Linen Dress', 'sku' => null]));
    Http::fake(['*/graphql.json' => Http::response(shopifyProductsPage([
        shopifyProductNode('1', 'linen dress', [shopifyVariantNode('11', '', '50', 1, ['Title' => 'Default Title'])], [['name' => 'Title', 'position' => 1]]),
    ]))]);

    shopifyImport($store);

    inShop($shop, fn () => expect(Product::query()->count())->toBe(1)->and($local->fresh()->shopify_id)->toBe('gid://shopify/Product/1'));
});

it('keeps two Shopify products with the same title apart', function () {
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    Http::fake(['*/graphql.json' => Http::response(shopifyProductsPage([
        shopifyProductNode('1', 'Basic tee', [shopifyVariantNode('11', '', '20', 1, ['Title' => 'Default Title'])], [['name' => 'Title', 'position' => 1]]),
        shopifyProductNode('2', 'Basic tee', [shopifyVariantNode('21', '', '25', 2, ['Title' => 'Default Title'])], [['name' => 'Title', 'position' => 1]]),
    ]))]);

    expect(shopifyImport($store))->toMatchArray(['created' => 2, 'updated' => 0]);

    inShop($shop, fn () => expect(Product::query()->orderBy('id')->pluck('shopify_id')->all())
        ->toBe(['gid://shopify/Product/1', 'gid://shopify/Product/2']));
});

it('reads every page of products', function () {
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    Http::fake(['*/graphql.json' => shopifyPagesFake(Http::sequence()
        ->push(shopifyProductsPage([shopifyProductNode('1', 'First', [shopifyVariantNode('11', 'A', '5', 1, ['Size' => 'S', 'Color' => 'Red'])])], 'cursor-1'))
        ->push(shopifyProductsPage([shopifyProductNode('2', 'Second', [shopifyVariantNode('21', 'B', '6', 1, ['Size' => 'S', 'Color' => 'Red'])])])), 2)]);

    expect(shopifyImport($store))->toMatchArray(['created' => 2]);

    // The product count for the progress bar, the stock location, then the two pages; the bar ends full.
    Http::assertSentCount(4);
    expect($store->fresh())->import_total->toBe(2)->import_done->toBe(2);
    Http::assertSent(fn ($request) => ($request['variables']->cursor ?? null) === 'cursor-1');
});

it('stores the photos of a product without one, and skips a photo that cannot be downloaded', function () {
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    $png = shopifyTestPng();
    Http::fake([
        '*/graphql.json' => Http::response(shopifyProductsPage([
            shopifyProductNode('1', 'Linen dress', [shopifyVariantNode('11', 'A', '5', 1, ['Size' => 'S', 'Color' => 'Red'])], images: [
                'https://cdn.shopify.com/main.png', 'https://cdn.shopify.com/broken.png', 'https://cdn.shopify.com/side.png', 'https://cdn.shopify.com/page.html',
            ]),
        ])),
        'cdn.shopify.com/broken.png' => Http::response('', 404),
        'cdn.shopify.com/page.html' => Http::response('<html></html>', 200, ['Content-Type' => 'text/html']),
        'cdn.shopify.com/*' => Http::response($png, 200, ['Content-Type' => 'image/png']),
    ]);

    expect(shopifyImport($store))->toMatchArray(['created' => 1, 'failed' => 0, 'photos' => 2]);

    inShop($shop, function () use ($shop) {
        $product = Product::query()->sole();
        $disk = Storage::disk(config('filesystems.default'));

        expect($product->image_path)->toStartWith("products/{$shop->id}/")->toEndWith('.png')
            ->and($disk->exists($product->image_path))->toBeTrue()
            ->and($product->image_hash)->not->toBeNull()
            ->and($product->photos)->toHaveCount(1)
            ->and($disk->exists($product->photos[0]->path))->toBeTrue();
    });
});

it('keeps the photo a product already has', function () {
    Queue::fake(); // products made here would be sent to the connected store
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'sku' => 'A', 'image_path' => "products/{$shop->id}/mine.png"]));
    Http::fake(['*/graphql.json' => Http::response(shopifyProductsPage([
        shopifyProductNode('1', 'Dress', [shopifyVariantNode('11', 'A', '5', 1, ['Size' => 'S', 'Color' => 'Red'])], images: ['https://cdn.shopify.com/main.png']),
    ]))]);

    expect(shopifyImport($store))->toMatchArray(['updated' => 1, 'photos' => 0, 'hidden' => 0]);

    inShop($shop, fn () => expect(Product::query()->sole()->image_path)->toBe("products/{$shop->id}/mine.png"));
});

it('counts a broken product as failed and goes on with the rest', function () {
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    Http::fake(['*/graphql.json' => Http::response(shopifyProductsPage([
        shopifyProductNode('1', '   ', [shopifyVariantNode('11', 'A', '5', 1, ['Size' => 'S', 'Color' => 'Red'])]),
        shopifyProductNode('2', 'Fine', [shopifyVariantNode('21', 'B', '6', 1, ['Size' => 'S', 'Color' => 'Red'])]),
    ]))]);

    expect(shopifyImport($store))->toMatchArray(['created' => 1, 'failed' => 1]);
});

it('waits and retries when Shopify throttles', function () {
    Sleep::fake();
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    Http::fake(['*/graphql.json' => shopifyPagesFake(Http::sequence()
        ->push(['errors' => [['message' => 'Throttled', 'extensions' => ['code' => 'THROTTLED']]]])
        ->push(shopifyProductsPage([shopifyProductNode('1', 'Fine', [shopifyVariantNode('11', 'A', '5', 1, ['Size' => 'S', 'Color' => 'Red'])])])))]);

    expect(shopifyImport($store))->toMatchArray(['created' => 1]);

    Sleep::assertSleptTimes(1);
});

it('records the result of the job on the store', function () {
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    Http::fake(['*/graphql.json' => Http::response(shopifyProductsPage([
        shopifyProductNode('1', 'Fine', [shopifyVariantNode('11', 'A', '5', 1, ['Size' => 'S', 'Color' => 'Red'])]),
    ]))]);

    ImportShopifyProducts::dispatchSync($store->id);

    $store = $store->fresh();
    expect($store)->status->toBe('active')->imported_at->not->toBeNull()
        ->and($store->import_summary)->toBe(['created' => 1, 'updated' => 0, 'failed' => 0, 'photos' => 0, 'hidden' => 0]);
});

it('marks the store as needing a new login when Shopify rejects the token', function () {
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    Http::fake(['*/graphql.json' => Http::response(['errors' => 'Unauthorized'], 401)]);

    ImportShopifyProducts::dispatchSync($store->id);

    expect($store->fresh())->status->toBe('error')->last_error->toBe('Shopify login expired. Connect again.');
});

it('does not copy prices or costs from a Shopify store that sells in another currency, and reports the mismatch', function () {
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id, 'currency' => 'USD']);
    Http::fake(['*/graphql.json' => Http::response(shopifyProductsPage([
        shopifyProductNode('1', 'Linen dress', [shopifyVariantNode('11', 'DRESS-1', '89.90', 3, ['Size' => 'M', 'Color' => 'Blue'], '40.00')]),
    ]))]);

    expect($store->currencyMismatch())->toBeTrue();
    shopifyImport($store);

    inShop($shop, function () {
        $dress = Product::query()->where('name', 'Linen dress')->with('variants')->sole();

        expect($dress->sell_price)->toBe(0)
            ->and($dress->cost_price)->toBe(0)
            ->and($dress->variants->first()->stock_qty)->toBe(3);
    });

    $same = ShopifyStore::factory()->make(['shop_id' => $shop->id, 'currency' => $shop->currency()->value]);
    expect($same->currencyMismatch())->toBeFalse();
});

it('shows the currency mismatch of the Shopify store in the channel settings', function () {
    [$owner, $shop] = ownerWithShop();
    ShopifyStore::factory()->create(['shop_id' => $shop->id, 'currency' => 'EUR']);

    $this->actingAs($owner)->get('/settings/channels')->assertInertia(fn ($page) => $page->where('shopify.store.currencyMismatch', ['shopify' => 'EUR', 'shop' => 'GEL']));
});

it('saves products over the plan’s limit hidden, says how many, and puts them up once there is room', function () {
    config(['businessos.plans.start.products' => 1]);
    [, $shop] = ownerWithShop();
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    $products = [
        shopifyProductNode('1', 'Linen dress', [shopifyVariantNode('11', 'DRESS-1', '89.90', 3, ['Size' => 'M', 'Color' => 'Blue'])]),
        shopifyProductNode('2', 'Wool coat', [shopifyVariantNode('21', 'COAT-1', '120', 2, ['Size' => 'M', 'Color' => 'Red'])]),
        shopifyProductNode('3', 'Old scarf', [shopifyVariantNode('31', 'SCARF-1', '20', 1, ['Size' => 'M', 'Color' => 'Red'])], status: 'DRAFT'),
    ];
    Http::fake(['*/graphql.json' => Http::response(shopifyProductsPage($products))]);
    $hidden = fn (): array => inShop($shop, fn () => Product::query()->orderBy('id')->get()->map(fn (Product $product): array => [$product->is_active, $product->hidden_by_limit])->all());

    expect(shopifyImport($store))->toMatchArray(['created' => 3, 'failed' => 0, 'hidden' => 1])
        ->and($hidden())->toBe([[true, false], [false, true], [false, false]]);

    // The next sync neither fails nor forgets why it is hidden.
    expect(shopifyImport($store))->toMatchArray(['updated' => 3, 'failed' => 0, 'hidden' => 1])
        ->and($hidden())->toBe([[true, false], [false, true], [false, false]]);

    config(['businessos.plans.start.products' => 2]);

    expect(shopifyImport($store))->toMatchArray(['hidden' => 0])
        ->and($hidden())->toBe([[true, false], [true, false], [false, false]]);
});
