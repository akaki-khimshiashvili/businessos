<?php

namespace Database\Factories;

use App\Models\Service;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Service>
 */
class ServiceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory()->clinic(),
            'name' => 'კონსულტაცია',
            'category' => 'თერაპია',
            'price' => 5000,
            'duration_minutes' => 30,
        ];
    }
}
