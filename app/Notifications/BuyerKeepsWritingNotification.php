<?php

namespace App\Notifications;

use App\Models\ChatConversation;

/**
 * A buyer waiting for a person keeps sending messages that nobody has answered yet. Shown like a handover (same icon
 * and filter), with how many messages are waiting.
 *
 * Keeps plain values, not the model (see StockAlertNotification).
 */
class BuyerKeepsWritingNotification extends ShopNotification
{
    /** @var array{kind: string, conversationId: int, buyerName: string|null, intent: string, reason: string, waiting: int} */
    private array $data;

    public function __construct(ChatConversation $conversation, int $waiting)
    {
        parent::__construct($conversation->shop_id);

        $this->data = [
            'kind' => 'handoff',
            'conversationId' => $conversation->id,
            'buyerName' => $conversation->buyer_name,
            'intent' => $conversation->intent->value,
            'reason' => (string) $conversation->handoff_reason?->value,
            'waiting' => $waiting,
        ];
    }

    /**
     * @return array{kind: string, conversationId: int, buyerName: string|null, intent: string, reason: string, waiting: int}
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
