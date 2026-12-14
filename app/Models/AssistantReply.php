<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\AssistantReplyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One AI reply the shop used (an answer to a buyer or an "AI suggestion" for the team): against the plan's replies for
 * that month, or paid from the shop's extra replies once those ran out.
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $chat_conversation_id Null once the chat is deleted: the reply stays used
 * @property bool $from_credit
 * @property Carbon $created_at
 */
#[Fillable(['shop_id', 'chat_conversation_id', 'from_credit', 'created_at'])]
class AssistantReply extends Model
{
    /** @use HasFactory<AssistantReplyFactory> */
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
