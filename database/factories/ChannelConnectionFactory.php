<?php

namespace Database\Factories;

use App\Enums\ChannelProvider;
use App\Models\ChannelConnection;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ChannelConnection>
 */
class ChannelConnectionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'provider' => ChannelProvider::Instagram,
            'external_id' => (string) fake()->unique()->numerify('17841#########'),
            'name' => 'ნინოს ბუტიკი',
            'username' => 'ninos.boutique',
            'access_token' => 'test-token-'.fake()->lexify('????????'),
            'token_expires_at' => now()->addDays(60),
            'status' => ChannelConnection::STATUS_ACTIVE,
            'is_demo' => false,
        ];
    }

    public function facebook(): static
    {
        return $this->state(fn (): array => [
            'provider' => ChannelProvider::Facebook,
            'external_id' => (string) fake()->unique()->numerify('10#############'),
            'username' => null,
            'token_expires_at' => null,
        ]);
    }

    public function whatsapp(): static
    {
        return $this->state(fn (): array => [
            'provider' => ChannelProvider::Whatsapp,
            'external_id' => (string) fake()->unique()->numerify('10############'),
            'business_account_id' => (string) fake()->numerify('20############'),
            'name' => 'ნინოს ბუტიკი',
            'username' => '+995 32 200 00 00',
            'token_expires_at' => null,
        ]);
    }

    public function demo(): static
    {
        return $this->state(fn (): array => ['access_token' => null, 'token_expires_at' => null, 'is_demo' => true]);
    }
}
