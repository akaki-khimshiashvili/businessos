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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Gently reminds buyers who were interested in an item and then went quiet ("Still want the black dress? Which size?"). What
 * it says is FollowUpMessage's.
 *
 * Only while the assistant is answering the chat, the buyer picked at least one item, the order is not with the team
 * yet, the assistant had the last word, and Meta's 24-hour window is still open (someone who only commented and never wrote
 * back cannot get one: Meta allows a single message per comment). One reminder per request, and one a week: a buyer who
 * stays quiet after it is left alone. Only in the daytime (config businessos.followups).
 */
class UnfinishedOrderNudger
{
    /** Marks the reminder in the chat, so it is sent once per request. */
    public const TAG = 'order_nudge';

    /** Not later than this: Meta closes the window at 24 hours, and a reminder at 23:59 might not make it. */
    private const LATEST_HOURS = 22;

    private const DAYS_BETWEEN = 7;

    public function __construct(private ChannelReplySender $sender, private FollowUpMessage $message) {}

    /**
     * Reminds every buyer in the shop who is due one. Returns how many were sent.
     */
    public function nudge(Shop $shop): int
    {
        // Never at night: a buyer still in the window in the morning gets it then.
        if (! $shop->isShop() || ! $shop->aiRepliesEnabled() || ! $shop->followsUp() || ! Daytime::contains(shop: $shop)) {
            return 0;
        }

        $due = ChatConversation::query()
            ->where('status', ChatStatus::Open)
            ->where('handler', ChatConversation::HANDLER_AI)
            ->whereNull('handoff_reason')
            ->whereNull('ai_blocked_at')
            ->whereNotNull('channel_connection_id')
            ->whereBetween('last_buyer_message_at', [now()->subHours(self::LATEST_HOURS), now()->subMinutes(self::afterMinutes())])
            // The shop too: a buyer writing Georgian in Latin letters is told in the shop's language (see buyerLocale()).
            ->with(['channelConnection', 'shop'])
            ->get()
            ->filter(fn (ChatConversation $conversation): bool => $this->isDue($conversation));

        $sent = 0;

        foreach ($due as $conversation) {
            // They may have written, or someone from the team, while the others got theirs.
            $conversation->refresh();
            $text = $this->isDue($conversation) ? $this->message->for($conversation, $shop) : null;

            if ($text === null) {
                continue;
            }

            try {
                $this->sender->send($conversation, $text, sender: null, byAssistant: true, assistantTag: self::TAG);
                $sent++;
            } catch (MetaApiException $exception) {
                // Nothing to hand over: the buyer simply does not get a reminder.
                Log::info('Order reminder not sent', ['conversation' => $conversation->id, 'error' => $exception->getMessage()]);
            }
        }

        return $sent;
    }

    private static function afterMinutes(): int
    {
        return (int) config('businessos.assistant.nudge_after_minutes');
    }

    private function isDue(ChatConversation $conversation): bool
    {
        $messages = collect($conversation->currentMessages())->reject(fn (array $message): bool => ($message['comment'] ?? false) === true);
        $last = $messages->last();

        return $conversation->isAnsweredByAi()
            && $conversation->canReplyInApp()
            // The assistant answered and the buyer has not written since.
            && $last !== null && $last['fromShop'] && ($last['byAssistant'] ?? false) === true
            && (! isset($last['at']) || Carbon::parse($last['at'])->lte(now()->subMinutes(self::afterMinutes())))
            && ! $messages->contains(fn (array $message): bool => ($message['assistantTag'] ?? null) === self::TAG)
            && ! $this->remindedLately($conversation)
            && ! $conversation->personWroteRecently()
            && ! $this->orderedMeanwhile($conversation);
    }

    private function remindedLately(ChatConversation $conversation): bool
    {
        return array_any($conversation->messages, fn (array $message): bool => ($message['assistantTag'] ?? null) === self::TAG
            && isset($message['at']) && Carbon::parse($message['at'])->gt(now()->subDays(self::DAYS_BETWEEN)));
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
}
