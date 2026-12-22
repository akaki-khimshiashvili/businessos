<?php

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\User;
use App\Services\Catalog\OptionLists;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Sizes, colors and the like are picked from ready lists, and names that arrive typed (a file, a post) are saved as
| the lists write them, so one color never exists under two names.
*/

/**
 * @param  array<string, mixed>  $settings
 * @return array{0: User, 1: Shop}
 */
function shopSelling(array $settings, string $country = 'GE'): array
{
    [$owner, $shop] = ownerWithShop();
    $shop->forceFill(['settings' => [...($shop->settings ?? []), ...$settings], 'country' => $country])->save();

    return [$owner, $shop->fresh()];
}

it('writes every spelling of a color one way, in the language of the shop\'s buyers', function (string $typed, string $georgian, string $english) {
    [, $shop] = shopSelling(['type' => 'clothing', 'types' => ['clothing']]);
    [, $abroad] = shopSelling(['type' => 'clothing', 'types' => ['clothing']], 'US');

    expect((new OptionLists($shop))->canonical(1, $typed))->toBe($georgian)
        ->and((new OptionLists($abroad))->canonical(1, $typed))->toBe($english);
})->with([
    ['black', 'შავი', 'Black'],
    ['  შავი ', 'შავი', 'Black'],
    ['Чёрный', 'შავი', 'Black'],
    ['розовый', 'ვარდისფერი', 'Pink'],
    ['Navy  Blue', 'მუქი ლურჯი', 'Navy'],
    ['blackberry', 'blackberry', 'blackberry'],
]);

it('writes sizes and amounts one way', function () {
    [, $clothes] = shopSelling(['type' => 'clothing', 'types' => ['clothing', 'shoes']]);
    [, $cosmetics] = shopSelling(['type' => 'cosmetics']);
    [, $home] = shopSelling(['type' => 'home']);

    expect((new OptionLists($clothes))->canonicalAll(0, ['xl', 'XL ', '2xl', '37,5', '42', 'one size', '']))->toBe(['XL', 'XXL', '37.5', '42', 'ერთი ზომა'])
        ->and((new OptionLists($cosmetics))->canonicalAll(0, ['30ml', '30 мл', '30 მლ', '50 g']))->toBe(['30 მლ', '50 გ'])
        ->and((new OptionLists($home))->canonical(0, '160 x 200'))->toBe('160×200')
        ->and((new OptionLists($clothes))->canonical(0, null))->toBeNull();
});

it('gives every kind of shop lists that fit it', function (string $type, string $first, bool $firstOpen, string $firstValue, string $second, bool $secondOpen) {
    [$owner] = shopSelling(['type' => $type, 'types' => [$type]]);

    $this->actingAs($owner)->get('/products/create')->assertInertia(fn (Assert $page) => $page
        ->where('optionLists.0.kind', $first)
        ->where('optionLists.0.open', $firstOpen)
        ->where('optionLists.0.groups', fn ($groups): bool => collect($groups)->pluck('values')->flatten()->contains($firstValue))
        ->where('optionLists.1.kind', $second)
        ->where('optionLists.1.open', $secondOpen));
})->with([
    ['clothing', 'size', false, 'XL', 'color', false],
    ['shoes', 'size', false, '42', 'color', false],
    ['jewelry', 'size', false, '17.5', 'material', true],
    ['cosmetics', 'volume', true, '50 მლ', 'shade', true],
    ['electronics', 'model', true, '128 GB', 'color', false],
    ['food', 'weight', true, '500 გ', 'flavor', true],
    ['home', 'size', true, '160×200', 'color', false],
    ['other', 'any', true, 'XL', 'color', false],
]);

it('follows the owner\'s own name for an option, and keeps a material called gold a material', function () {
    [, $renamed] = shopSelling(['type' => 'clothing', 'option_labels' => [null, 'ქსოვილის მასალა']]);
    [, $unknown] = shopSelling(['type' => 'clothing', 'option_labels' => [null, 'სიგრძე']]);

    expect((new OptionLists($renamed))->toArray()[1]['kind'])->toBe('material')
        ->and((new OptionLists($renamed))->canonical(1, 'gold'))->toBe('gold')
        ->and((new OptionLists($unknown))->toArray()[1])->toMatchArray(['kind' => 'custom', 'open' => true, 'groups' => []]);
});

it('offers a shop\'s own values again, but not another shop\'s', function () {
    [$owner, $shop] = shopSelling(['type' => 'food']);
    [, $other] = shopSelling(['type' => 'food']);

    foreach ([[$shop, 'ტყემალი'], [$shop, 'ვანილი'], [$other, 'ჩემი საიდუმლო']] as [$of, $flavor]) {
        $product = Product::factory()->for($of)->create();
        ProductVariant::factory()->for($of)->for($product)->create(['color' => $flavor]);
    }

    $this->actingAs($owner)->get('/products/create')->assertInertia(fn (Assert $page) => $page->where('optionLists.1.used', ['ტყემალი']));
});

it('saves a typed color as the list writes it and refuses the same one twice', function () {
    [$owner, $shop] = shopSelling(['type' => 'clothing', 'types' => ['clothing']]);

    $this->actingAs($owner)->post('/products', ['name' => 'კაბა', 'sell_price' => '50', 'variants' => [
        ['size' => 'm', 'color' => 'black', 'stock_qty' => 1],
        ['size' => 'M', 'color' => 'შავი', 'stock_qty' => 2],
    ]])->assertSessionHasErrors('variants.1.size');

    $this->actingAs($owner)->post('/products', ['name' => 'კაბა', 'sell_price' => '50', 'variants' => [['size' => 'm', 'color' => 'black', 'stock_qty' => 1]]])->assertSessionHasNoErrors();

    expect(ProductVariant::query()->where('shop_id', $shop->id)->sole())->size->toBe('M')->color->toBe('შავი');
});

it('leaves a name that came from Shopify alone until the owner changes it', function () {
    [$owner, $shop] = shopSelling(['type' => 'clothing', 'types' => ['clothing']]);
    $product = Product::factory()->for($shop)->create();
    $variant = ProductVariant::factory()->for($shop)->for($product)->create(['size' => 'M', 'color' => 'Black', 'shopify_id' => 'gid://shopify/ProductVariant/1']);
    $save = fn (string $color) => $this->actingAs($owner)->put("/products/{$product->id}", ['name' => 'კაბა', 'sell_price' => '50', 'variants' => [['id' => $variant->id, 'size' => 'M', 'color' => $color, 'stock_qty' => 1]]])->assertSessionHasNoErrors();

    $save('Black');
    expect($variant->fresh()->color)->toBe('Black');

    $save('red');
    expect($variant->fresh()->color)->toBe('წითელი');
});
