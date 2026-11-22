<?php

namespace Database\Factories;

use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\OrderChannel;
use App\Models\ChatConversation;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ChatConversation>
 */
class ChatConversationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->randomElement(['ნინო', 'მარიამ', 'ანა', 'თამარ', 'გიორგი']).' '.fake()->randomElement(['ბერიძე', 'ლომიძე', 'კაპანაძე']);
        $text = 'გამარჯობა, რა ღირს ეს კაბა?';

        return [
            'shop_id' => Shop::factory(),
            'channel' => OrderChannel::Instagram,
            'status' => ChatStatus::Open,
            'intent' => ChatIntent::Price,
            'tags' => [],
            'confidence' => 70,
            'analyzer' => 'simulated',
            'buyer_name' => $name,
            'language' => 'ka',
            'transcript' => "{$name}: {$text}",
            'messages' => [['author' => $name, 'fromShop' => false, 'text' => $text, 'time' => null]],
            'extracted' => ['phone' => null, 'city' => null, 'address' => null, 'items' => []],
        ];
    }

    public function intent(ChatIntent $intent): static
    {
        return $this->state(fn (): array => ['intent' => $intent]);
    }

    public function done(): static
    {
        return $this->state(fn (): array => ['status' => ChatStatus::Done]);
    }
}
