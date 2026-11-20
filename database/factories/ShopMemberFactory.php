<?php

namespace Database\Factories;

use App\Enums\ShopRole;
use App\Models\Shop;
use App\Models\ShopMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShopMember>
 */
class ShopMemberFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'user_id' => User::factory(),
            'role' => ShopRole::Staff,
        ];
    }
}
