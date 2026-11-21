<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Scopes\ShopScope;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderItem>
 */
class OrderItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'shop_id' => fn (array $attributes): ?int => Order::withoutGlobalScope(ShopScope::class)->find($attributes['order_id'])?->shop_id,
            'variant_id' => null,
            'product_name' => 'კაბა',
            'variant_label' => 'M',
            'qty' => 1,
            'unit_price' => 5000,
            'unit_cost' => 2000,
        ];
    }
}
