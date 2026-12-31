<?php

namespace App\Notifications;

use App\Models\ChatConversation;

/**
 * A buyer's chat came in and was sorted.
 *
 * Keeps plain values, not the model (see StockAlertNotification).
 */
class NewChatNotification extends ShopNotification
{
    /** @var array{kind: string, conversationId: int, buyerName: string|null, intent: string, preview: string} */
    private array $data;

    public function __construct(ChatConversation $conversation, string $preview)
    {
        parent::__construct($conversation->shop_id);

        $this->data = [
            'kind' => 'chat',
            'conversationId' => $conversation->id,
            'buyerName' => $conversation->buyer_name,
            'intent' => $conversation->intent->value,
            'preview' => $preview,
        ];
    }

    /**
     * @return array{kind: string, conversationId: int, buyerName: string|null, intent: string, preview: string}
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
