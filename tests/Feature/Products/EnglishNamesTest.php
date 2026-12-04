<?php

use Anthropic\Client;
use App\Jobs\TranslateCatalog;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopWebsite;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Queue;

/*
| English names of products and categories: written by the owner, or translated by AI, for the website's English
| version and chats in English.
*/

/**
 * Claude translates with the given items, once per call.
 *
 * @param  list<list<array{source: string, english: string}>>  $answers
 */
function claudeTranslates(array $answers): void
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

function clothingShopForNames(Shop $shop): Shop
{
    $shop->update(['settings' => ['type' => 'clothing']]);

    return $shop;
}

it('saves the English name the owner writes for a product', function () {
    [$owner, $shop] = ownerWithShop();
    [$product, $variant] = inShop($shop, function () use ($shop): array {
        $product = Product::factory()->create(['shop_id' => $shop->id]);

        return [$product, $product->variants()->create(['stock_qty' => 3])];
    });

    $this->actingAs($owner)->put("/products/{$product->id}", [
        'name' => 'შავი კაბა',
        'name_en' => ' Black dress ',
        'sell_price' => 5000,
        'variants' => [['id' => $variant->id, 'size' => null, 'color' => null, 'stock_qty' => 3]],
    ])->assertSessionHasNoErrors();

    expect($product->refresh()->name_en)->toBe('Black dress');
});

it('translates a name while the owner types it', function () {
    [$owner] = ownerWithShop();
    claudeTranslates([[['source' => 'შავი კაბა', 'english' => 'Black dress']]]);

    $this->actingAs($owner)->postJson('/products/translate', ['texts' => ['შავი კაბა']])
        ->assertOk()
        ->assertJsonPath('translations.შავი კაბა', 'Black dress');
});

it('says when translation is not set up', function () {
    [$owner] = ownerWithShop();
    config(['services.anthropic.api_key' => '']);

    $this->actingAs($owner)->postJson('/products/translate', ['texts' => ['კაბა']])->assertStatus(503);
    $this->actingAs($owner)->post('/products/translate-missing')->assertSessionHasErrors('translate');
});

it('fills every missing English name of products and categories at once', function () {
    [$owner, $shop] = ownerWithShop();
    clothingShopForNames($shop);
    inShop($shop, function () use ($shop): void {
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'ლურჯი ჩანთა', 'category' => 'ჩემი თარო']);
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Nike Air', 'name_en' => 'Nike Air']);
    });
    claudeTranslates([
        [['source' => 'ლურჯი ჩანთა', 'english' => 'Blue bag']],
        [['source' => 'ჩემი თარო', 'english' => 'My shelf']],
    ]);

    $this->actingAs($owner)->post('/products/translate-missing')->assertSessionHasNoErrors();

    inShop($shop, function () use ($shop): void {
        expect(Product::query()->where('name', 'ლურჯი ჩანთა')->value('name_en'))->toBe('Blue bag');
        expect($shop->refresh()->settings['category_names_en'])->toBe(['ჩემი თარო' => 'My shelf']);
    });
});

it('queues a translation when a product is saved without an English name', function () {
    [$owner, $shop] = ownerWithShop();
    config(['services.anthropic.api_key' => 'test-key']);
    Queue::fake();

    $this->actingAs($owner)->post('/products', [
        'name' => 'წითელი კაბა',
        'sell_price' => 5000,
        'variants' => [['size' => null, 'color' => null, 'stock_qty' => 1]],
    ])->assertSessionHasNoErrors();

    Queue::assertPushed(TranslateCatalog::class, fn (TranslateCatalog $job): bool => $job->shopId === $shop->id);
});

it('keeps a category’s English name when it is renamed, and knows the suggested ones', function () {
    [$owner, $shop] = ownerWithShop();
    clothingShopForNames($shop);
    $product = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'category' => 'ჩემი თარო']));

    $this->actingAs($owner)->put('/products/categories', ['original' => 'ჩემი თარო', 'name' => 'ახალი თარო', 'name_en' => 'New shelf', 'product_ids' => [$product->id]])
        ->assertSessionHasNoErrors();
    $this->actingAs($owner)->put('/products/categories', ['original' => 'ახალი თარო', 'name' => 'სხვა თარო', 'name_en' => 'New shelf', 'product_ids' => [$product->id]])
        ->assertSessionHasNoErrors();

    expect($shop->refresh()->settings['category_names_en'])->toBe(['სხვა თარო' => 'New shelf']);

    $this->actingAs($owner)->get('/products/categories')->assertInertia(fn ($page) => $page
        ->where('categories.0.name', 'სხვა თარო')
        ->where('categories.0.nameEn', 'New shelf'));
});

it('gives the website the English names, falling back to the suggested categories’ own', function () {
    [, $shop] = ownerWithShop();
    clothingShopForNames($shop);
    $website = inShop($shop, function () use ($shop): ShopWebsite {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი კაბა', 'name_en' => 'Black dress', 'category' => __('Dresses', [], 'ka')]);
        $product->variants()->create(['stock_qty' => 2]);

        return ShopWebsite::factory()->live()->create(['shop_id' => $shop->id]);
    });

    $this->getJson("/storefront/{$website->subdomain}/catalog.json")
        ->assertJsonPath('products.0.nameEn', 'Black dress')
        ->assertJsonPath('products.0.categoryEn', 'Dresses')
        ->assertJsonPath('categories.0.nameEn', 'Dresses');
});
