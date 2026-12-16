<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\ShopScope;
use Database\Factories\AssistantQuestionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A buyer's question the AI assistant could not answer, kept until the owner answers it (it then joins the common
 * questions) or dismisses it, on Shop details. For a clinic or AI responder it belongs to a topic instead (see
 * AssistantQuestionTopic).
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $chat_conversation_id Null once the chat is deleted
 * @property int|null $assistant_question_topic_id Null for an online shop's questions
 * @property string $question The buyer's own words
 * @property Carbon $created_at
 */
#[Fillable(['shop_id', 'chat_conversation_id', 'assistant_question_topic_id', 'question'])]
class AssistantQuestion extends Model
{
    /** @use HasFactory<AssistantQuestionFactory> */
    use BelongsToShop, HasFactory, MassPrunable;

    public const UPDATED_AT = null;

    /** Longest question kept; the rest of a long message is cut. */
    public const MAX_CHARS = 500;

    /** Most open questions per shop: the oldest ones make room for new ones. */
    public const MAX_PER_SHOP = 50;

    /**
     * Kept as long as buyer chats are. Runs without a shop context, so the shop scope is lifted.
     *
     * @return Builder<AssistantQuestion>
     */
    public function prunable(): Builder
    {
        return static::withoutGlobalScope(ShopScope::class)->where('created_at', '<', now()->subMonths((int) config('businessos.legal.retention.chat_months')));
    }
}
