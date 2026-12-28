<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\CommentMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A comment under one of the shop's posts, and whether its writer was sent a direct message since.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $channel_connection_id
 * @property int|null $chat_conversation_id The writer's chat; null once the chat is deleted
 * @property string $comment_id Meta's id
 * @property Carbon|null $messaged_at
 * @property bool $by_assistant Sent automatically: a template or the AI
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ChatConversation|null $conversation
 */
#[Fillable(['shop_id', 'channel_connection_id', 'chat_conversation_id', 'comment_id', 'messaged_at', 'by_assistant'])]
class CommentMessage extends Model
{
    /** @use HasFactory<CommentMessageFactory> */
    use BelongsToShop, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['messaged_at' => 'datetime', 'by_assistant' => 'boolean'];
    }

    /**
     * @return BelongsTo<ChatConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'chat_conversation_id');
    }

    /**
     * A comment arrived in this chat.
     */
    public static function received(ChatConversation $conversation, string $commentId): void
    {
        self::query()->updateOrCreate(
            ['channel_connection_id' => $conversation->channel_connection_id, 'comment_id' => $commentId],
            ['shop_id' => $conversation->shop_id, 'chat_conversation_id' => $conversation->id],
        );
    }

    /**
     * The shop wrote in this chat: everything commented until then counts as messaged.
     */
    public static function answered(ChatConversation $conversation, bool $byAssistant): void
    {
        self::query()->where('chat_conversation_id', $conversation->id)->whereNull('messaged_at')->update(['messaged_at' => now(), 'by_assistant' => $byAssistant]);
    }
}
