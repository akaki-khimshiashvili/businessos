<?php

namespace Database\Factories;

use App\Models\AssistantReply;
use App\Models\ChatConversation;
use App\Models\Scopes\ShopScope;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssistantReply>
 */
class AssistantReplyFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'chat_conversation_id' => ChatConversation::factory(),
            'shop_id' => fn (array $attributes): ?int => ChatConversation::withoutGlobalScope(ShopScope::class)->find($attributes['chat_conversation_id'])?->shop_id,
            'from_credit' => false,
            'created_at' => now(),
        ];
    }
}
