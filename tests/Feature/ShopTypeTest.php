<?php

use App\Enums\ChatIntent;
use App\Enums\ShopType;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\ProductVariant;
use Inertia\Testing\AssertableInertia as Assert;

/*
| A shop is not always a clothes shop: what it sells decides what a product's two options are called
| and how chat replies talk about them.
*/

it('calls product options by what the shop sells, until the owner renames them', function () {
    [$owner, $shop] = ownerWithShop();

    // Nothing chosen yet: neutral names and a prompt to choose.
    $this->actingAs($owner)->get('/products')->assertInertia(fn (Assert $page) => $page
        ->where('catalog.typeChosen', false)
        ->where('catalog.options', [__('Option'), __('Color')])
        ->where('catalog.quickValues', []));

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'type' => 'cosmetics'])->assertSessionHasNoErrors();

    $this->actingAs($owner)->get('/products')->assertInertia(fn (Assert $page) => $page
        ->where('catalog.type', 'cosmetics')
        ->where('catalog.typeChosen', true)
        ->where('catalog.options', [__('Volume'), __('Shade')])
        ->where('catalog.quickValues', ['30 ml', '50 ml', '100 ml']));

    // The owner's own words win; a blank one falls back to the type's name.
    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'type' => 'cosmetics', 'option_first' => 'ფორმატი', 'option_second' => ''])->assertSessionHasNoErrors();

    $this->actingAs($owner)->get('/orders/new')->assertInertia(fn (Assert $page) => $page
        ->where('catalog.options', ['ფორმატი', __('Shade')]));
});

it('keeps what the shop sells when a form without it is saved', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['type' => 'food']]);

    $this->actingAs($owner)->put('/settings/shop', ['name' => 'ახალი სახელი'])->assertSessionHasNoErrors();

    expect($shop->fresh()->type())->toBe(ShopType::Food);
});

it('rejects a shop type that does not exist', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'type' => 'spaceships'])->assertSessionHasErrors('type');
});

it('offers every type with its own option names on the settings page', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/settings/shop')->assertInertia(fn (Assert $page) => $page
        ->where('details.type', null)
        ->has('presets', count(ShopType::cases()))
        ->where('presets.food', [__('Weight'), __('Flavor')])
        ->where('presets.clothing', [__('Size'), __('Color')]));
});

it('answers option questions without clothes talk for shops that do not sell clothes', function () {
    [$owner, $shop] = ownerWithShop();
    $fit = __('Tell us your usual size, height and weight and we will help you choose.', [], 'ka');

    $chat = inShop($shop, function () use ($shop): ChatConversation {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'თაფლი']);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => '250 g', 'color' => null, 'stock_qty' => 4]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => '1 kg', 'color' => null, 'stock_qty' => 2]);

        return ChatConversation::factory()->intent(ChatIntent::Size)->create([
            'shop_id' => $shop->id,
            'extracted' => ['phone' => null, 'city' => null, 'address' => null, 'items' => [['productId' => $product->id, 'name' => 'თაფლი', 'size' => null, 'color' => null, 'quantity' => 1]]],
        ]);
    });

    $shop->update(['settings' => ['type' => 'food']]);
    $foodReply = $this->actingAs($owner)->get("/inbox/{$chat->id}")->viewData('page')['props']['conversation']['reply'];

    expect($foodReply)->toContain('250 g')->toContain('1 kg')->not->toContain($fit);

    $shop->update(['settings' => ['type' => 'clothing']]);
    $clothesReply = $this->actingAs($owner)->get("/inbox/{$chat->id}")->viewData('page')['props']['conversation']['reply'];

    expect($clothesReply)->toContain($fit);
});
