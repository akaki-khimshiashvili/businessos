<?php

namespace App\Observers;

use App\Models\ChatConversation;
use App\Services\Catalog\StockRequests;

/**
 * When the order worked out in a chat changes, sold-out sizes the buyer wants are noted for "back in stock".
 */
class ChatConversationObserver
{
    public function __construct(private StockRequests $stockRequests) {}

    public function saved(ChatConversation $conversation): void
    {
        if ($conversation->wasRecentlyCreated || $conversation->wasChanged('extracted')) {
            $this->stockRequests->record($conversation);
        }
    }
}
