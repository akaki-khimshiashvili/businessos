<?php

namespace App\Notifications;

use App\Models\ChatConversation;

/**
 * A buyer's chat came in and was sorted, or someone commented under a post.
 *
 * Keeps plain values, not the model (see StockAlertNotification).
 */
class NewChatNotification extends ShopNotification
{
    /** @var array{kind: string, conversationId: int, buyerName: string|null, intent: string, preview: string, comment?: bool, post?: array{id: string, account: int, caption: string|null}} */
    private array $data;

    /**
     * @param  array<string, mixed>|null  $comment  The chat's message that is the comment, when it is about one
     */
    public function __construct(ChatConversation $conversation, string $preview, ?array $comment = null)
    {
        parent::__construct($conversation->shop_id);

        $this->data = [
            'kind' => 'chat',
            'conversationId' => $conversation->id,
            'buyerName' => $conversation->buyer_name,
            'intent' => $conversation->intent->value,
            'preview' => $preview,
            ...($comment === null ? [] : ['comment' => true, ...$this->post($conversation, $comment)]),
        ];
    }

    /**
     * Which post was commented on, so the comments under it can be shown together.
     *
     * @param  array<string, mixed>  $comment
     * @return array{}|array{post: array{id: string, account: int, caption: string|null}}
     */
    private function post(ChatConversation $conversation, array $comment): array
    {
        $context = (array) ($comment['context'] ?? []);
        $id = $context['mediaId'] ?? $context['postId'] ?? null;

        if (! is_string($id) || $id === '' || $conversation->channel_connection_id === null) {
            return [];
        }

        $caption = trim(preg_replace('/\s+/u', ' ', (string) ($context['caption'] ?? '')) ?? '');

        return ['post' => [
            'id' => $id,
            'account' => $conversation->channel_connection_id,
            'caption' => $caption !== '' ? mb_strimwidth($caption, 0, 60, '…') : null,
        ]];
    }

    /**
     * @return array{kind: string, conversationId: int, buyerName: string|null, intent: string, preview: string, comment?: bool, post?: array{id: string, account: int, caption: string|null}}
     */
    public function toArray(object $notifiable): array
    {
        return $this->data;
    }

    public function requiresChatsAccess(): bool
    {
        return true;
    }
}
