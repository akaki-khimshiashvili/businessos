<?php

namespace Database\Factories;

use App\Enums\Courier;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Order;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Amounts in tetri. Use delivered() for an order that counts as revenue.
 *
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $subtotal = fake()->numberBetween(2, 30) * 500;

        return [
            'shop_id' => Shop::factory(),
            'number' => fake()->unique()->numberBetween(1, 9_999_999),
            'customer_id' => null,
            'channel' => fake()->randomElement(array_filter(OrderChannel::cases(), fn (OrderChannel $channel): bool => $channel !== OrderChannel::Shopify)),
            'status' => OrderStatus::New,
            'payment_type' => PaymentType::Cod,
            'payment_status' => PaymentStatus::Unpaid,
            'subtotal' => $subtotal,
            'delivery_fee' => 600,
            'discount' => 0,
            'total' => $subtotal + 600,
            'courier' => Courier::Trackings,
            'city' => 'თბილისი',
            'delivery_address' => fake()->streetAddress(),
        ];
    }

    public function delivered(?\DateTimeInterface $at = null): static
    {
        return $this->state(fn (): array => [
            'status' => OrderStatus::Delivered,
            'payment_status' => PaymentStatus::CodReceived,
            'delivered_at' => $at ?? now(),
        ]);
    }
}
