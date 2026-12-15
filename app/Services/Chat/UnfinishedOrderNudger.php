<?php

namespace App\Services\Chat;

use App\Enums\ChatStatus;
use App\Models\ChatConversation;
use App\Models\Order;
use App\Models\Shop;
use App\Services\Channels\ChannelReplySender;
use App\Services\Channels\MetaApiException;
use App\Support\Daytime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Gently reminds buyers who started an order with the assistant and then went quiet ("Still want the black dress?").
 *
 * Only while the assistant is answering the chat, the buyer picked at least one item, the order is not with the team
 * yet, the assistant had the last word, and Meta's 24-hour window is still open. One reminder per request: a buyer who
 * stays quiet after it is left alone. Only in the daytime (config businessos.followups).
 */
class UnfinishedOrderNudger
{
    /** Marks the reminder in the chat, so it is sent once per request. */
    public const TAG = 'order_nudge';

    /** Not later than this: Meta closes the window at 24 hours, and a reminder at 23:59 might not make it. */
    private const LATEST_HOURS = 22;

    public function __construct(private ChannelReplySender $sender) {}

    /**
     * Reminds every buyer in the shop who is due one. Returns how many were sent.
     */
    public function nudge(Shop $shop): int
    {
        // Never at night: a buyer still in the window in the morning gets it then.
        if (! $shop->isShop() || ! $shop->aiRepliesEnabled() || ! Daytime::contains(shop: $shop)) {
            return 0;
        }

        $after = (int) config('businessos.assistant.nudge_after_hours');

        $due = ChatConversation::query()
            ->where('status', ChatStatus::Open)
            ->where('handler', ChatConversation::HANDLER_AI)
            ->whereNull('handoff_reason')
            ->whereNull('ai_blocked_at')
            ->whereNotNull('channel_connection_id')
            ->whereBetween('last_buyer_message_at', [now()->subHours(self::LATEST_HOURS), now()->subHours($after)])
            // The shop too: a buyer writing Georgian in Latin letters is told in the shop's language (see buyerLocale()).
            ->with(['channelConnection', 'shop'])
            ->get()
            ->filter(fn (ChatConversation $conversation): bool => $this->isDue($conversation));

        $sent = 0;

        foreach ($due as $conversation) {
            try {
                $this->sender->send($conversation, $this->message($conversation), sender: null, byAssistant: true, assistantTag: self::TAG);
                $sent++;
            } catch (MetaApiException $exception) {
                // Nothing to hand over: the buyer simply does not get a reminder.
                Log::info('Order reminder not sent', ['conversation' => $conversation->id, 'error' => $exception->getMessage()]);
            }
        }

        return $sent;
    }

    private function isDue(ChatConversation $conversation): bool
    {
        $messages = collect($conversation->currentMessages())->reject(fn (array $message): bool => ($message['comment'] ?? false) === true);
        $last = $messages->last();

        return $conversation->isAnsweredByAi()
            && $conversation->canReplyInApp()
            && ($conversation->extracted['items'] ?? []) !== []
            // The assistant asked for something and the buyer has not answered.
            && $last !== null && $last['fromShop'] && ($last['byAssistant'] ?? false) === true
            && ! $messages->contains(fn (array $message): bool => ($message['assistantTag'] ?? null) === self::TAG)
            && ! $conversation->personWroteRecently()
            && ! $this->orderedMeanwhile($conversation);
    }

    /**
     * An order was saved for this buyer since they started asking, from the chat or typed in by the team.
     */
    private function orderedMeanwhile(ChatConversation $conversation): bool
    {
        return Order::query()
            ->where(fn (Builder $query) => $query->where('chat_conversation_id', $conversation->id)
                ->when($conversation->customer_id, fn (Builder $query, int $customerId) => $query->orWhere('customer_id', $customerId)))
            ->where('created_at', '>=', $conversation->request_started_at ?? now()->subDay())
            ->exists();
    }

    /**
     * In the buyer's language, naming the item when there is one.
     */
    private function message(ChatConversation $conversation): string
    {
        $locale = $conversation->buyerLocale();
        $items = $conversation->extracted['items'] ?? [];
        $name = count($items) === 1 ? trim($items[0]['name']) : '';

        return $name !== ''
            ? __('Hi again! Do you still want :item? Send the missing details whenever it suits you and we will set it aside for you 😊', ['item' => $name], $locale)
            : __('Hi again! Do you still want to place your order? Send the missing details whenever it suits you and we will set it aside for you 😊', [], $locale);
    }
}
