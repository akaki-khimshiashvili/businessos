<?php

namespace Database\Factories;

use App\Models\AiUsage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiUsage>
 */
class AiUsageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => null,
            'chat_conversation_id' => null,
            'source' => 'ClaudeChatAssistant',
            'model' => 'claude-haiku-5-5',
            'input_tokens' => fake()->numberBetween(500, 2000),
            'cache_write_tokens' => 0,
            'cache_read_tokens' => fake()->numberBetween(4000, 9000),
            'output_tokens' => fake()->numberBetween(100, 800),
            'cost_micro_usd' => fake()->numberBetween(300, 1500),
            'duration_ms' => fake()->numberBetween(800, 3000),
            'created_at' => now(),
        ];
    }
}
