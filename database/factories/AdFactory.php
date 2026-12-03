<?php

namespace Database\Factories;

use App\Models\Ad;
use App\Models\AdAccount;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Ad>
 */
class AdFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'ad_account_id' => AdAccount::factory(),
            'external_id' => fake()->unique()->numerify('120############'),
            'name' => 'შავი კაბა — სთორი',
            'campaign_external_id' => fake()->numerify('120############'),
            'campaign_name' => 'ზამთრის ფასდაკლება',
            'adset_name' => 'თბილისი 18–35',
            'status' => 'ACTIVE',
            'started_at' => now()->subDays(20),
        ];
    }
}
