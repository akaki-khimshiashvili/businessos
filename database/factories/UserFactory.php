<?php

namespace Database\Factories;

use App\Enums\ShopRole;
use App\Enums\Theme;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => '+9955'.fake()->unique()->numerify('########'),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'locale' => 'en',
            'theme' => Theme::System,
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * A user who owns a fresh shop.
     */
    public function owner(?Shop $shop = null): static
    {
        return $this->afterCreating(function (User $user) use ($shop): void {
            ($shop ?? Shop::factory()->create())->addMember($user, ShopRole::Owner);
        });
    }

    /**
     * A staff member of the given shop.
     */
    public function staffOf(Shop $shop): static
    {
        return $this->afterCreating(fn (User $user) => $shop->addMember($user, ShopRole::Staff));
    }
}
