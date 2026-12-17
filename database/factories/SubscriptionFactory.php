<?php

namespace Database\Factories;

use App\Enums\Billing\SubscriptionStatus;
use App\Enums\Plan;
use App\Models\SavedCard;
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
        ];
    }

    /**
     * A paying shop has the card it paid with saved; withoutCard() is one whose owner removed it.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (Subscription $subscription): void {
            SavedCard::query()->firstOrCreate(['shop_id' => $subscription->shop_id], SavedCard::factory()->raw(['shop_id' => $subscription->shop_id]));
        });
    }

    public function withoutCard(): static
    {
        return $this->afterCreating(function (Subscription $subscription): void {
            SavedCard::query()->where('shop_id', $subscription->shop_id)->delete();
        });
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
