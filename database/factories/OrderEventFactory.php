<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\Scopes\ShopScope;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderEvent>
 */
class OrderEventFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'shop_id' => fn (array $attributes): ?int => Order::withoutGlobalScope(ShopScope::class)->find($attributes['order_id'])?->shop_id,
            'type' => 'created',
            'payload' => null,
            'created_at' => now(),
        ];
    }
}
