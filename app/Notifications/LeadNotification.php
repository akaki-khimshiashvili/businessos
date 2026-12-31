<?php

namespace App\Notifications;

use App\Models\ChatConversation;

/**
 * Someone who wrote in looks ready to buy or book (a hot lead): the team may want to write to them.
 *
 * Keeps plain values, not the model (see StockAlertNotification).
 */
class LeadNotification extends ShopNotification
{
    /** @var array{kind: string, conversationId: int, buyerName: string|null, reason: string|null} */
    private array $data;

    public function __construct(ChatConversation $conversation, ?string $reason)
    {
        parent::__construct($conversation->shop_id);

        $this->data = [
            'kind' => 'lead',
            'conversationId' => $conversation->id,
            'buyerName' => $conversation->buyer_name,
            'reason' => $reason,
        ];
    }

    /**
     * @return array{kind: string, conversationId: int, buyerName: string|null, reason: string|null}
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
