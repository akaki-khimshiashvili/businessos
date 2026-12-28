<?php

namespace Database\Factories;

use App\Enums\LeadLevel;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Lead>
 */
class LeadFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'customer_id' => fn (array $attributes) => Customer::factory()->lead()->create(['shop_id' => $attributes['shop_id']])->id,
            'signals' => [],
            'started_at' => now()->subHour(),
            'last_buyer_at' => now()->subHour(),
        ];
    }

    public function scored(int $score, LeadLevel $level): static
    {
        return $this->state(fn (): array => ['score' => $score, 'message_score' => $score, 'peak_score' => $score, 'level' => $level]);
    }
}
