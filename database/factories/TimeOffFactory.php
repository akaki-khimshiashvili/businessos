<?php

namespace Database\Factories;

use App\Enums\TimeOffReason;
use App\Models\Shop;
use App\Models\TimeOff;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TimeOff>
 */
class TimeOffFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory()->clinic(),
            'starts_at' => now()->addDay()->startOfDay(),
            'ends_at' => now()->addDays(2)->startOfDay(),
            'reason' => TimeOffReason::Vacation,
        ];
    }
}
