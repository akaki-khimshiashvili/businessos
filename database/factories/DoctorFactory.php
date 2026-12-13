<?php

namespace Database\Factories;

use App\Models\Doctor;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Doctor>
 */
class DoctorFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory()->clinic(),
            'name' => fake()->name(),
            'specialty' => 'სტომატოლოგი',
            'color' => fake()->randomElement(Doctor::COLORS),
        ];
    }
}
