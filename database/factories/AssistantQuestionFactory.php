<?php

namespace Database\Factories;

use App\Models\AssistantQuestion;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssistantQuestion>
 */
class AssistantQuestionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'chat_conversation_id' => null,
            'question' => rtrim(fake()->sentence(6), '.').'?',
        ];
    }
}
