<?php

use Anthropic\Client;
use App\Jobs\ImportShopifyProducts;
use App\Jobs\TranslateCatalog;
use App\Models\Product;
use App\Models\ShopifyStore;
use App\Services\Catalog\CatalogTranslator;
use App\Services\Shopify\ShopifySync;
use App\Support\Tenancy\CurrentShop;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
| Products named without Georgian letters (an English catalog, a Shopify store) get a Georgian name; the English one
| stays as their English name, for the website's English version.
*/

/**
 * Claude answers each call with the given items, in order.
 *
 * @param  list<list<array<string, string>>>  $answers
 */
function claudeNamesInGeorgian(array $answers): void
{
    $stack = HandlerStack::create(new MockHandler(array_map(fn (array $items): Response => new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_'.uniqid(),
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-haiku-5-5',
        'content' => [['type' => 'text', 'text' => json_encode(['items' => $items], JSON_UNESCAPED_UNICODE)]],
        'stop_reason' => 'end_turn',
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 40],
    ])), $answers)));

    config(['services.anthropic.api_key' => 'test-key']);
    app()->instance(Client::class, new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]));
}

it('tells which names need a Georgian version', function (string $name, bool $needs) {
    expect(CatalogTranslator::needsGeorgian($name))->toBe($needs);
})->with([
    ['Black linen dress', true],
    ['kaba', true],
    ['Платье', true],
    ['შავი კაბა', false],
    ['Nike კეტები', false],
    ['42', false],
]);

it('gives English products a Georgian name and keeps the English one, then translates Georgian ones to English', function () {
    [, $shop] = ownerWithShop();
    [$dress, $brand, $georgian] = inShop($shop, fn () => [
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Black linen dress', 'name_en' => null, 'category' => null]),
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Nike Air Max 90', 'name_en' => null, 'category' => null]),
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი კაბა', 'name_en' => null, 'category' => null]),
    ]);

    claudeNamesInGeorgian([
        [
            ['source' => 'Black linen dress', 'georgian' => 'შავი სელის კაბა', 'english' => 'Black linen dress'],
            ['source' => 'Nike Air Max 90', 'georgian' => 'Nike Air Max 90', 'english' => 'Nike Air Max 90'],
        ],
        [['source' => 'შავი კაბა', 'english' => 'Black dress']],
    ]);

    (new TranslateCatalog($shop->id))->handle(app(CurrentShop::class), app(CatalogTranslator::class));

    inShop($shop, function () use ($dress, $brand, $georgian) {
        expect($dress->fresh())->name->toBe('შავი სელის კაბა')->name_en->toBe('Black linen dress');
        expect($brand->fresh())->name->toBe('Nike Air Max 90')->name_en->toBe('Nike Air Max 90');
        expect($georgian->fresh())->name->toBe('შავი კაბა')->name_en->toBe('Black dress');
    });
});

it('keeps the Shopify title exactly as the English name and moves English categories to Georgian', function () {
    [, $shop] = ownerWithShop();
    $board = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'The Minimal Snowboard', 'name_en' => null, 'category' => 'snowboard', 'shopify_id' => 'gid://shopify/Product/1']));

    claudeNamesInGeorgian([
        [['source' => 'The Minimal Snowboard', 'georgian' => 'მინიმალისტური სნოუბორდი', 'english' => 'Minimal snowboard']],
        [['source' => 'snowboard', 'georgian' => 'სნოუბორდები', 'english' => 'Snowboards']],
    ]);

    (new TranslateCatalog($shop->id))->handle(app(CurrentShop::class), app(CatalogTranslator::class));

    inShop($shop, fn () => expect($board->fresh())
        ->name->toBe('მინიმალისტური სნოუბორდი')
        ->name_en->toBe('The Minimal Snowboard')
        ->category->toBe('სნოუბორდები'));
    expect($shop->refresh()->settings['category_names_en'])->toBe(['სნოუბორდები' => 'Snowboards']);
});

it('keeps the Georgian name on a Shopify re-import, and takes a new Shopify title to translate again', function () {
    [, $shop] = ownerWithShop();
    config(['services.shopify.client_id' => 'sh-client', 'services.shopify.client_secret' => 'sh-secret', 'services.anthropic.api_key' => '']);
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    $board = inShop($shop, fn () => ShopifySync::receiving(fn () => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'სნოუბორდი', 'name_en' => 'The Minimal Snowboard', 'shopify_id' => 'gid://shopify/Product/1'])));
    $node = fn (string $title): array => [
        'id' => 'gid://shopify/Product/1', 'title' => $title, 'descriptionHtml' => '', 'productType' => '', 'status' => 'ACTIVE',
        'options' => [['name' => 'Title', 'position' => 1]], 'media' => ['nodes' => []],
        'variants' => ['nodes' => [['id' => 'gid://shopify/ProductVariant/11', 'sku' => '', 'price' => '10.00', 'inventoryQuantity' => 2, 'selectedOptions' => [['name' => 'Title', 'value' => 'Default Title']], 'inventoryItem' => null]]],
    ];

    $title = 'The Minimal Snowboard';
    Http::fake(['*/graphql.json' => function () use (&$title, $node) {
        return Http::response(['data' => ['productsCount' => ['count' => 1], 'products' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => [$node($title)]]]]);
    }]);
    ImportShopifyProducts::dispatchSync($store->id);
    inShop($shop, fn () => expect($board->fresh())->name->toBe('სნოუბორდი')->name_en->toBe('The Minimal Snowboard'));

    $title = 'The Maximal Snowboard';
    ImportShopifyProducts::dispatchSync($store->id);
    inShop($shop, fn () => expect($board->fresh())->name->toBe('The Maximal Snowboard')->name_en->toBeNull());
});

it('asks for the names to be translated after a Shopify import, when translation is set up', function () {
    [, $shop] = ownerWithShop();
    config(['services.shopify.client_id' => 'sh-client', 'services.shopify.client_secret' => 'sh-secret', 'services.anthropic.api_key' => 'test-key']);
    $store = ShopifyStore::factory()->create(['shop_id' => $shop->id]);
    Http::fake(['*/graphql.json' => Http::response(['data' => ['products' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => []]]])]);
    Queue::fake([TranslateCatalog::class]);

    ImportShopifyProducts::dispatchSync($store->id);

    Queue::assertPushed(TranslateCatalog::class, fn (TranslateCatalog $job) => $job->shopId === $shop->id);
});

it('marks only the products it renamed into Georgian, so the owner sees the name was translated', function () {
    [, $shop] = ownerWithShop();
    [$boots, $brand] = inShop($shop, fn () => [
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Ankle boots', 'name_en' => null, 'category' => null]),
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Nike Air Max 90', 'name_en' => null, 'category' => null]),
    ]);

    claudeNamesInGeorgian([
        [
            ['source' => 'Ankle boots', 'georgian' => 'ტერფზევითი ფეხსაცმელი', 'english' => 'Ankle boots'],
            ['source' => 'Nike Air Max 90', 'georgian' => 'Nike Air Max 90', 'english' => 'Nike Air Max 90'],
        ],
    ]);

    (new TranslateCatalog($shop->id))->handle(app(CurrentShop::class), app(CatalogTranslator::class));

    inShop($shop, function () use ($boots, $brand) {
        expect($boots->fresh())->name->toBe('ტერფზევითი ფეხსაცმელი')->name_translated_at->not->toBeNull();
        expect($brand->fresh()->name_translated_at)->toBeNull();
    });
});
