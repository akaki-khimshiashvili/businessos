<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\AssistantChatFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One chat session the AI assistant took on, counted against the shop's monthly allowance of AI chats.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $chat_conversation_id
 * @property int $session_from
 * @property Carbon $created_at
 */
#[Fillable(['shop_id', 'chat_conversation_id', 'session_from', 'created_at'])]
class AssistantChat extends Model
{
    /** @use HasFactory<AssistantChatFactory> */
    use BelongsToShop, HasFactory;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }
}
