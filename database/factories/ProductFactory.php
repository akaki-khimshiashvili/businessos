<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Prices are in tetri. Use withVariants() for a product that can actually be sold.
 *
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $cost = fake()->numberBetween(5, 120) * 100;

        return [
            'shop_id' => Shop::factory(),
            'name' => fake()->randomElement(['კაბა', 'მაისური', 'ჯინსი', 'ქურთუკი', 'ჩანთა', 'სვიტერი', 'ქვედაბოლო', 'პერანგი']).' '.fake()->unique()->numerify('###'),
            'sku' => fake()->unique()->bothify('SKU-####??'),
            'cost_price' => $cost,
            'sell_price' => (int) round($cost * fake()->randomFloat(2, 1.4, 2.6) / 100) * 100,
            'image_path' => null,
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }

    /**
     * @param  list<string>  $sizes
     */
    public function withVariants(array $sizes = ['S', 'M', 'L'], int $stock = 5): static
    {
        return $this->afterCreating(function (Product $product) use ($sizes, $stock): void {
            foreach ($sizes as $size) {
                ProductVariant::factory()->create([
                    'shop_id' => $product->shop_id,
                    'product_id' => $product->id,
                    'size' => $size,
                    'stock_qty' => $stock,
                ]);
            }
        });
    }
}
