<?php

namespace Database\Factories;

use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\StockRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockRequest>
 */
class StockRequestFactory extends Factory
{
    /**
     * A buyer waiting for a sold-out size; the product, size and chat are made in the same shop unless given.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'product_id' => fn (array $attributes): int => Product::factory()->create(['shop_id' => $attributes['shop_id']])->id,
            'product_variant_id' => fn (array $attributes): int => ProductVariant::factory()->create([
                'shop_id' => $attributes['shop_id'],
                'product_id' => $attributes['product_id'],
                'stock_qty' => 0,
            ])->id,
            'chat_conversation_id' => fn (array $attributes): int => ChatConversation::factory()->create(['shop_id' => $attributes['shop_id']])->id,
            'customer_id' => null,
            'restocked_at' => null,
        ];
    }
}
