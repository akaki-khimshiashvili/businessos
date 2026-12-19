<?php

namespace Database\Factories;

use App\Models\Doctor;
use App\Models\Shop;
use App\Models\SlotHold;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SlotHold>
 */
class SlotHoldFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $start = now()->addDay()->setTime(11, 30);

        return [
            'shop_id' => Shop::factory()->clinic(),
            'doctor_id' => Doctor::factory(),
            'user_id' => User::factory(),
            'ref' => 'new',
            'starts_at' => $start,
            'ends_at' => $start->copy()->addMinutes(30),
            'expires_at' => now()->addMinutes(SlotHold::MINUTES),
        ];
    }
}
