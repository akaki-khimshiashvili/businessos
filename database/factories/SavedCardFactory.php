<?php

namespace Database\Factories;

use App\Models\SavedCard;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SavedCard>
 */
class SavedCardFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'token' => fake()->sha1(),
            'mask' => '444455XXXXXX1111',
            'type' => 'VISA',
        ];
    }
}
