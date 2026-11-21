<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Scopes\ShopScope;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductVariant>
 */
class ProductVariantFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            // A variant always lives in its product's shop.
            'shop_id' => fn (array $attributes): ?int => Product::withoutGlobalScope(ShopScope::class)->find($attributes['product_id'])?->shop_id,
            'size' => fake()->randomElement(['S', 'M', 'L', 'XL']),
            'color' => fake()->randomElement([null, 'შავი', 'თეთრი', 'ლურჯი']),
            'stock_qty' => fake()->numberBetween(0, 20),
        ];
    }
}
