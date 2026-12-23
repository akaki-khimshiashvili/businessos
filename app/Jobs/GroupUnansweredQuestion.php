<?php

namespace App\Jobs;

use App\Models\ChatConversation;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Services\Assistant\ChatConsentGate;
use App\Services\Assistant\QuestionTopics;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * After a clinic's or AI responder's assistant handed a chat over because it did not know the answer: files the
 * customer's question under its topic. One at a time per business, so two chats asking the same new thing at once end
 * up in one topic.
 */
class GroupUnansweredQuestion implements ShouldQueue
{
    use Queueable;

    public int $tries = 10;

    public int $maxExceptions = 3;

    public int $backoff = 30;

    public function __construct(public int $conversationId, public int $shopId) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->shopId))->releaseAfter(10)->expireAfter(120)];
    }

    public function handle(QuestionTopics $topics, CurrentShop $currentShop): void
    {
        $shop = Shop::query()->find($this->shopId);
        $conversation = ChatConversation::withoutGlobalScope(ShopScope::class)->where('shop_id', $this->shopId)->find($this->conversationId);

        if ($shop === null || $conversation === null || $shop->isShop() || ! app(ChatConsentGate::class)->allows($shop, $conversation)) {
            return;
        }

        $currentShop->runAs($shop, fn () => $topics->file($conversation, $shop));
    }
}
