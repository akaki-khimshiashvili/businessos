<?php

namespace Database\Factories;

use App\Models\HelpChat;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HelpChat>
 */
class HelpChatFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $question = fake()->sentence(6);

        return [
            'shop_id' => Shop::factory(),
            'user_id' => User::factory(),
            'title' => $question,
            'messages' => [['role' => 'user', 'text' => $question], ['role' => 'assistant', 'text' => fake()->sentence()]],
        ];
    }
}
