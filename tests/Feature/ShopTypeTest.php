<?php

use App\Enums\ChatIntent;
use App\Enums\ShopType;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Services\Catalog\ShopTypeDetector;
use App\Services\Chat\ChatPresenter;
use Inertia\Testing\AssertableInertia as Assert;

/*
| A shop is not always a clothes shop: what it sells decides what a product's two options are called
| and how chat replies talk about them.
*/

it('calls product options by what the shop sells, until the owner renames them', function () {
    [$owner, $shop] = ownerWithShop();

    // No products yet, nothing picked: neutral names.
    $this->actingAs($owner)->get('/products')->assertInertia(fn (Assert $page) => $page
        ->where('catalog.options', [__('Option'), __('Color')])
        ->where('catalog.quickValues', []));

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'type' => 'cosmetics'])->assertSessionHasNoErrors();

    $this->actingAs($owner)->get('/products')->assertInertia(fn (Assert $page) => $page
        ->where('catalog.type', 'cosmetics')
        ->where('catalog.options', [__('Volume'), __('Shade')])
        ->where('catalog.quickValues', ['30 მლ', '50 მლ', '100 მლ']));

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
    [, $shop] = ownerWithShop();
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
    $foodReply = inShop($shop->fresh(), fn () => app(ChatPresenter::class)->draft($chat->fresh())['reply']);

    expect($foodReply)->toContain('250 g')->toContain('1 kg')->not->toContain($fit);

    $shop->update(['settings' => ['type' => 'clothing']]);
    $clothesReply = inShop($shop->fresh(), fn () => app(ChatPresenter::class)->draft($chat->fresh())['reply']);

    expect($clothesReply)->toContain($fit);
});

/*
| Nobody has to say what the shop sells: it is worked out from the products and kept up to date.
*/

/**
 * @param  array<string, list<string>>  $products  name => option values
 */
function stockShop(Shop $shop, array $products): void
{
    inShop($shop, function () use ($shop, $products): void {
        foreach ($products as $name => $sizes) {
            $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => $name]);

            foreach ($sizes as $size) {
                ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => $size, 'color' => null]);
            }
        }
    });
}

it('works out what the shop sells from product names in any of its languages', function (array $products, ?ShopType $expected) {
    [, $shop] = ownerWithShop();
    stockShop($shop, $products);

    expect(app(ShopTypeDetector::class)->detect($shop))->toBe($expected);
})->with([
    'georgian clothes' => [['საზაფხულო კაბა' => [], 'ბამბის მაისური' => [], 'ჯინსის ქურთუკი' => []], ShopType::Clothing],
    'english shoes' => [['Running sneakers' => [], 'Leather boots' => []], ShopType::Shoes],
    'russian cosmetics' => [['Крем для лица' => [], 'Духи цветочные' => []], ShopType::Cosmetics],
    'jewelry' => [['ვერცხლის ბეჭედი' => [], 'Pearl necklace' => []], ShopType::Jewelry],
    'electronics, not clothes ("laptop" is not a "top")' => [['Laptop stand' => [], 'iPhone case' => [], 'USB-C charger' => []], ShopType::Electronics],
    'food' => [['მთის თაფლი' => [], 'შოკოლადის ტორტი' => []], ShopType::Food],
    'home' => [['სურნელოვანი სანთელი' => [], 'Ceramic vase' => []], ShopType::Home],
    'a mixed catalog stays neutral' => [['Summer dress' => [], 'Wireless headphones' => [], 'Mountain honey' => []], null],
    'nothing recognisable' => [['Gift box #3' => []], null],
]);

it('reads option values when the names say little', function () {
    [, $shop] = ownerWithShop();
    stockShop($shop, ['Model A' => ['50 ml', '100 ml'], 'Model B' => ['30 ml']]);

    expect(app(ShopTypeDetector::class)->detect($shop))->toBe(ShopType::Cosmetics);
});

it('does not mistake colour words for goods', function () {
    [, $shop] = ownerWithShop();
    // "ყავისფერი" (brown) is built from coffee, "ოქროსფერი" (golden) from gold.
    stockShop($shop, ['ყავისფერი კაბა' => ['S', 'M'], 'ოქროსფერი ბლუზა' => ['M']]);

    expect(app(ShopTypeDetector::class)->detect($shop))->toBe(ShopType::Clothing);
});

it('adapts by itself as soon as products are added', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/products', [
        'name' => 'Lavender hand cream',
        'sell_price' => '25',
        'is_active' => true,
        'variants' => [['size' => '50 ml', 'color' => null, 'stock_qty' => 3]],
    ])->assertSessionHasNoErrors();

    expect($shop->fresh()->type())->toBe(ShopType::Cosmetics);

    $this->actingAs($owner)->get('/products')->assertInertia(fn (Assert $page) => $page
        ->where('catalog.options', [__('Volume'), __('Shade')]));
});

it('leaves a type the owner picked alone, until they switch back to automatic', function () {
    [$owner, $shop] = ownerWithShop();
    stockShop($shop, ['მთის თაფლი' => [], 'შოკოლადის ტორტი' => []]);

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'type' => 'home'])->assertSessionHasNoErrors();
    app(ShopTypeDetector::class)->refresh($shop->fresh());

    expect($shop->fresh())
        ->type()->toBe(ShopType::Home)
        ->hasManualType()->toBeTrue();

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'type' => 'auto'])->assertSessionHasNoErrors();

    expect($shop->fresh())
        ->type()->toBe(ShopType::Food)
        ->hasManualType()->toBeFalse();
});

it('shows the settings page what the products point to', function () {
    [$owner, $shop] = ownerWithShop();
    stockShop($shop, ['Wool sweater' => ['M', 'L'], 'Linen shirt' => ['S']]);

    $this->actingAs($owner)->get('/settings/shop')->assertInertia(fn (Assert $page) => $page
        ->where('details.type', null)
        ->where('details.detectedType', 'clothing'));
});

it('treats a shop of clothes and shoes as one that sells both, with the same option names', function () {
    [$owner, $shop] = ownerWithShop();
    stockShop($shop, ['Summer dress' => ['S'], 'Linen shirt' => ['M'], 'Running sneakers' => ['40'], 'Leather boots' => ['41']]);
    app(ShopTypeDetector::class)->refresh($shop);

    expect(app(ShopTypeDetector::class)->detect($shop))->toBe(ShopType::Clothing)
        ->and(app(ShopTypeDetector::class)->kinds($shop))->toBe([ShopType::Clothing, ShopType::Shoes]);

    $this->actingAs($owner)->get('/products')->assertInertia(fn (Assert $page) => $page
        ->where('catalog.options', [__('Size'), __('Color')])
        ->has('catalog.quickGroups', 2)
        ->where('catalog.quickGroups.0.values', ['XS', 'S', 'M', 'L', 'XL', 'XXL'])
        ->where('catalog.quickGroups.1.values', ['36', '37', '38', '39', '40', '41', '42', '43', '44']));
});

it('keeps kinds with different option names apart', function () {
    [, $shop] = ownerWithShop();
    stockShop($shop, ['Summer dress' => [], 'Linen shirt' => [], 'Hand cream' => [], 'Face serum' => [], 'Mountain honey' => []]);

    expect(app(ShopTypeDetector::class)->detect($shop))->toBeNull()
        ->and(app(ShopTypeDetector::class)->kinds($shop))->toHaveCount(3);
});

it('lets the owner tick several kinds of goods', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'type' => 'shoes', 'types' => ['shoes', 'clothing']])->assertSessionHasNoErrors();

    expect($shop->fresh())
        ->type()->toBe(ShopType::Shoes)
        ->kinds()->toBe([ShopType::Shoes, ShopType::Clothing])
        ->hasManualType()->toBeTrue();

    $this->actingAs($owner)->get('/settings/shop')->assertInertia(fn (Assert $page) => $page
        ->where('details.types', ['shoes', 'clothing']));

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'type' => 'shoes', 'types' => ['spaceships']])->assertSessionHasErrors('types.0');
});
