<?php

namespace Database\Factories;

use App\Models\OnwayAccount;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OnwayAccount>
 */
class OnwayAccountFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'username' => 'nino-shop',
            'api_key' => fake()->unique()->lexify('key-????????????'),
            'pickup_name' => 'Nino Beridze',
            'pickup_phone' => '+995599123456',
            'pickup_city' => 'თბილისი',
            'pickup_city_id' => 1,
            'pickup_address' => 'რუსთაველის 12',
            'pickup_company' => null,
            'status' => OnwayAccount::STATUS_ACTIVE,
        ];
    }
}
