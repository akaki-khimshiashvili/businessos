<?php

namespace App\Jobs;

use App\Models\ChatConversation;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Services\Chat\BankTransferDetails;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends the shop's bank details into a chat the AI assistant is not answering (when it is, it sends them after its reply).
 */
class SendBankTransferDetails implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $conversationId) {}

    public function handle(BankTransferDetails $bankTransfer, CurrentShop $currentShop): void
    {
        $conversation = ChatConversation::withoutGlobalScope(ShopScope::class)->find($this->conversationId);
        $shop = $conversation !== null ? Shop::query()->find($conversation->shop_id) : null;

        if ($conversation !== null && $shop !== null) {
            $currentShop->runAs($shop, fn () => $bankTransfer->sendIfOwed($conversation, $shop));
        }
    }
}
