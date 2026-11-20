<?php

namespace Database\Factories;

use App\Enums\ShopRole;
use App\Models\Invite;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Pass `token` in the state to know the raw link token; it is hashed before saving.
 *
 * @extends Factory<Invite>
 */
class InviteFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'invited_by' => User::factory(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => null,
            'role' => ShopRole::Staff,
            'token_hash' => hash('sha256', Str::random(48)),
            'expires_at' => now()->addDays(7),
        ];
    }

    public function withToken(string $token): static
    {
        return $this->state(['token_hash' => hash('sha256', $token)]);
    }

    public function expired(): static
    {
        return $this->state(['expires_at' => now()->subMinute()]);
    }
}
