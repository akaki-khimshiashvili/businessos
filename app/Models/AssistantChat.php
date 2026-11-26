<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\AssistantChatFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One chat session the AI assistant took on: counted against the plan's chats for that month, or paid from the shop's
 * extra chats once those ran out.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $chat_conversation_id
 * @property int $session_from
 * @property bool $from_credit
 * @property Carbon $created_at
 */
#[Fillable(['shop_id', 'chat_conversation_id', 'session_from', 'from_credit', 'created_at'])]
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
            'created_at' => 'datetime',
        ];
    }
}
