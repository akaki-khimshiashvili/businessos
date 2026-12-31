<?php

namespace App\Notifications;

use App\Models\ChatConversation;

/**
 * The AI assistant passed a chat to a person: someone on the team should answer it.
 *
 * Keeps plain values, not the model (see StockAlertNotification).
 */
class ChatHandoffNotification extends ShopNotification
{
    /** @var array{kind: string, conversationId: int, buyerName: string|null, intent: string, reason: string} */
    private array $data;

    public function __construct(ChatConversation $conversation)
    {
        parent::__construct($conversation->shop_id);

        $this->data = [
            'kind' => 'handoff',
            'conversationId' => $conversation->id,
            'buyerName' => $conversation->buyer_name,
            'intent' => $conversation->intent->value,
            'reason' => (string) $conversation->handoff_reason?->value,
        ];
    }

    /**
     * @return array{kind: string, conversationId: int, buyerName: string|null, intent: string, reason: string}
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
