<?php

namespace App\Observers;

use App\Models\ChatConversation;
use App\Services\Catalog\StockRequests;
use App\Services\Leads\ShopLeads;

/**
 * When the order worked out in a chat changes, sold-out sizes the buyer wants are noted for "back in stock"; when the
 * buyer writes, their answer to "would you like a reminder?" is read. Any new message, or finishing the chat, decides whether
 * the buyer still waits for the shop (see ShopLeads).
 */
class ChatConversationObserver
{
    public function __construct(private StockRequests $stockRequests, private ShopLeads $leads) {}

    public function saved(ChatConversation $conversation): void
    {
        if ($conversation->wasRecentlyCreated || $conversation->wasChanged('extracted')) {
            $this->stockRequests->record($conversation);
        }

        if ($conversation->wasChanged('messages')) {
            $this->stockRequests->readReminderAnswer($conversation);
        }

        if (! $conversation->wasRecentlyCreated && $conversation->wasChanged(['messages', 'status'])) {
            $this->leads->chatChanged($conversation);
        }
    }
}
