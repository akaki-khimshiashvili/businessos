<?php

namespace Database\Factories;

use App\Enums\Billing\SubscriptionStatus;
use App\Enums\Plan;
use App\Models\Shop;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Subscription>
 */
class SubscriptionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'plan' => Plan::Start,
            'period' => 'monthly',
            'status' => SubscriptionStatus::Active,
            'current_period_ends_at' => now()->addMonth(),
            'card_token' => fake()->sha1(),
            'card_mask' => '444455XXXXXX1111',
            'card_type' => 'VISA',
        ];
    }

    /**
     * The paid period ended and the renewal is due now.
     */
    public function due(): static
    {
        return $this->state(fn (): array => ['current_period_ends_at' => now()->subMinute()]);
    }

    public function expired(): static
    {
        return $this->state(fn (): array => ['status' => SubscriptionStatus::Expired, 'current_period_ends_at' => now()->subDay()]);
    }
}
