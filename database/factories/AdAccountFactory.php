<?php

namespace Database\Factories;

use App\Models\AdAccount;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AdAccount>
 */
class AdAccountFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'external_id' => 'act_'.fake()->unique()->numerify('##############'),
            'name' => 'ნინოს ბუტიკი — რეკლამა',
            'currency' => 'GEL',
            'access_token' => 'test-token-'.fake()->lexify('????????'),
            'token_expires_at' => now()->addDays(60),
            'status' => AdAccount::STATUS_ACTIVE,
            'is_demo' => false,
        ];
    }

    public function demo(): static
    {
        return $this->state(fn (): array => ['access_token' => null, 'token_expires_at' => null, 'is_demo' => true]);
    }
}
