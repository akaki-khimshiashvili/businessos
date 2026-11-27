<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\AssistantChatFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One chat session the AI assistant took on. It only counts as one of the shop's AI chats once the assistant sent its
 * third reply (counted_at): against the plan's chats for that month, or paid from the shop's extra chats once those ran out.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $chat_conversation_id
 * @property int $session_from
 * @property bool $from_credit
 * @property Carbon|null $counted_at When the session started counting; null while it is still a free short chat
 * @property Carbon $created_at
 */
#[Fillable(['shop_id', 'chat_conversation_id', 'session_from', 'from_credit', 'counted_at', 'created_at'])]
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
            'from_credit' => 'boolean',
            'counted_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
