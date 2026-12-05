<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductPhoto;
use App\Models\Scopes\ShopScope;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductPhoto>
 */
class ProductPhotoFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            // A photo always lives in its product's shop.
            'shop_id' => fn (array $attributes): ?int => Product::withoutGlobalScope(ShopScope::class)->find($attributes['product_id'])?->shop_id,
            'path' => 'products/'.fake()->uuid().'.jpg',
            'position' => 0,
        ];
    }
}
