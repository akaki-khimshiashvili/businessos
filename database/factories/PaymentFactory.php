<?php

namespace Database\Factories;

use App\Enums\Billing\ChargeKind;
use App\Enums\Billing\ChargeStatus;
use App\Enums\Plan;
use App\Models\Payment;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'order_id' => 'bos_'.Str::lower((string) Str::ulid()),
            'kind' => ChargeKind::Subscription,
            'plan' => Plan::Start,
            'period' => 'monthly',
            'amount' => Plan::Start->monthlyPrice(),
            'currency' => 'GEL',
            'status' => ChargeStatus::Pending,
        ];
    }

    public function approved(): static
    {
        return $this->state(fn (): array => ['status' => ChargeStatus::Approved, 'paid_at' => now(), 'card_mask' => '444455XXXXXX1111']);
    }
}
