<?php

use Anthropic\Client;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Services\Catalog\ProductService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
| Post kit: a ready caption and the photo for an Instagram or Facebook post, posted by the owner themselves.
*/

function dressForPost(Shop $shop): Product
{
    $shop->update(['name' => 'ნინოს ბუტიკი', 'settings' => ['type' => 'clothing', 'delivery_fee' => 500]]);

    return inShop($shop, function () use ($shop) {
        $dress = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი საღამოს კაბა', 'sell_price' => 12000]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $dress->id, 'size' => 'M', 'color' => null, 'stock_qty' => 3]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $dress->id, 'size' => 'XL', 'color' => null, 'stock_qty' => 0]);

        return $dress;
    });
}

it('writes a caption from the catalog without AI: price, sizes in stock, delivery and how to order', function () {
    [$owner, $shop] = ownerWithShop();
    $dress = dressForPost($shop);

    $response = $this->actingAs($owner)->postJson("/posts/caption?product={$dress->id}&language=ka")->assertOk();

    expect($response->json('byAi'))->toBeFalse()
        ->and($response->json('caption'))->toContain('შავი საღამოს კაბა')
        ->toContain('120 ₾')
        ->toContain('M')->not->toContain('XL')
        ->toContain('5 ₾')
        ->toContain('#ნინოსბუტიკი');
});

it('has Claude write the caption from the product’s facts only', function () {
    [$owner, $shop] = ownerWithShop();
    $dress = dressForPost($shop);
    $requests = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
        'content' => [['type' => 'text', 'text' => "✨ შავი საღამოს კაბა — 120 ₾\nმოგვწერეთ პირადში!\n\n#კაბა"]],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 300, 'output_tokens' => 80],
    ], JSON_UNESCAPED_UNICODE))]));
    $stack->push(Middleware::history($requests));
    config(['services.anthropic.api_key' => 'test-key']);
    app()->instance(Client::class, new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]));

    $response = $this->actingAs($owner)->postJson("/posts/caption?product={$dress->id}&language=en")->assertOk();

    $sent = json_decode((string) $requests[0]['request']->getBody(), true);
    expect($response->json())->toBe(['caption' => "✨ შავი საღამოს კაბა — 120 ₾\nმოგვწერეთ პირადში!\n\n#კაბა", 'byAi' => true])
        ->and($sent['system'])->toContain('in English')
        ->and($sent['messages'][0]['content'])->toContain('Product: შავი საღამოს კაბა')
        ->toContain('Price: 120 ₾')
        ->toContain('Size in stock: M')
        ->toContain('Courier delivery all over Georgia: 5 ₾');
});

it('downloads the product photo as a file, through a signed link only', function () {
    Storage::fake(config('filesystems.default'));
    [$owner, $shop] = ownerWithShop();
    $dress = dressForPost($shop);
    $path = UploadedFile::fake()->image('dress.jpg')->store('products', config('filesystems.default'));
    $dress->update(['image_path' => $path]);

    $this->actingAs($owner)->get(ProductService::imageUrl($dress->fresh(), download: true))
        ->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename=shavi-saghamos-kaba.jpg');
    $this->get(route('products.image', ['product' => $dress->id, 'download' => 1]))->assertForbidden();
});

it('keeps other shops’ products out of reach', function () {
    [$owner] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    $theirs = dressForPost($otherShop);

    $this->actingAs($owner)->postJson("/posts/caption?product={$theirs->id}")->assertNotFound();
});
