<?php

namespace App\Observers;

use App\Models\ChatConversation;
use App\Services\Catalog\StockRequests;

/**
 * When the order worked out in a chat changes, sold-out sizes the buyer wants are noted for "back in stock"; when the
 * buyer writes, their answer to "would you like a reminder?" is read.
 */
class ChatConversationObserver
{
    public function __construct(private StockRequests $stockRequests) {}

    public function saved(ChatConversation $conversation): void
    {
        if ($conversation->wasRecentlyCreated || $conversation->wasChanged('extracted')) {
            $this->stockRequests->record($conversation);
        }

        if ($conversation->wasChanged('messages')) {
            $this->stockRequests->readReminderAnswer($conversation);
        }
    }
}
