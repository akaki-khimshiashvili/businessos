<?php

namespace Database\Factories;

use App\Models\AssistantQuestionTopic;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssistantQuestionTopic>
 */
class AssistantQuestionTopicFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'title' => fake()->words(3, true),
        ];
    }
}
