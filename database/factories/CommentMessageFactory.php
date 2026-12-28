<?php

namespace Database\Factories;

use App\Models\ChannelConnection;
use App\Models\CommentMessage;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CommentMessage>
 */
class CommentMessageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'channel_connection_id' => ChannelConnection::factory(),
            'chat_conversation_id' => null,
            'comment_id' => fake()->unique()->numerify('##############'),
            'messaged_at' => null,
            'by_assistant' => false,
        ];
    }
}
