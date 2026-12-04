<?php

namespace App\Services\Assistant;

use App\Models\AssistantChat;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Notifications\AssistantAllowanceNotification;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * The shop's AI chats: how many chat sessions (from a buyer's first message until the team presses "Finished") the
 * assistant may take on. First the plan's chats for the calendar month; once those run out, the extra chats the shop
 * bought, which never expire.
 *
 * A session is opened for free and only counts once the assistant sends its third reply (config
 * businessos.assistant.count_from_reply): a buyer who only says "hi" or "thanks" does not use up the owner's chats.
 * With nothing left, new chats go to the team, and a short chat that would start counting is handed over too.
 *
 * The owner is told at 80% of the plan's chats, when they run out, and when the extra chats run out.
 */
class AssistantAllowance
{
    public function __construct(private CurrentShop $currentShop) {}

    /** Share of the plan's chats at which the owner gets an early warning. */
    private const WARN_AT = 0.8;

    /**
     * The plan's AI chats the shop has used this calendar month (extra chats are counted separately, short free chats not at all).
     * A new plan starts with all its chats: only chats since it started count (settings.ai_usage_from).
     */
    public function used(?Shop $shop = null): int
    {
        $shop ??= $this->currentShop->get();

        // The free trial's chats are for the whole trial, not per month: they count from its start.
        if ($shop?->isOnTrial()) {
            return AssistantChat::query()->where('from_credit', false)->where('counted_at', '>=', Carbon::parse($shop->trial()['started_at']))->count();
        }

        $from = now()->startOfMonth();
        $reset = $shop?->settings['ai_usage_from'] ?? null;

        if (is_string($reset) && Carbon::parse($reset)->greaterThan($from)) {
            $from = Carbon::parse($reset);
        }

        return AssistantChat::query()->where('from_credit', false)->where('counted_at', '>=', $from)->count();
    }

    /**
     * The AI chats as the plan page and Connected accounts show them: used, allowed, extra, and when they start again
     * (the 1st of next month; on the free trial, the day it ends).
     *
     * @return array{used: int, allowance: int, credits: int, resetsOn: string, trial: bool}
     */
    public function usage(Shop $shop): array
    {
        $trialEnds = $shop->isOnTrial() ? $shop->trialEndsAt() : null;

        return [
            'used' => $this->used($shop),
            'allowance' => $shop->aiChatsPerMonth(),
            // Extra chats bought and not used yet: they never expire.
            'credits' => $shop->aiChatCredits(),
            'resetsOn' => ($trialEnds ?? now()->addMonthNoOverflow()->startOfMonth())->locale(app()->getLocale())->translatedFormat('j F'),
            'trial' => $trialEnds !== null,
        ];
    }

    /**
     * Whether the shop still has AI chats to answer with: the plan's chats this month, or extra ones.
     */
    public function hasChatsLeft(Shop $shop): bool
    {
        return $this->hasRoom($shop);
    }

    /**
     * Whether the assistant may answer this chat session: yes when it already took it on, or when the shop has plan
     * chats or extra chats left (nothing is used up yet, see charge()). Runs in the shop's context.
     */
    public function takeOn(ChatConversation $conversation, Shop $shop): bool
    {
        if ($this->session($conversation)->exists()) {
            return true;
        }

        if (! $this->hasRoom($shop)) {
            return false;
        }

        AssistantChat::query()->firstOrCreate(
            ['chat_conversation_id' => $conversation->id, 'session_from' => $conversation->request_from],
            ['from_credit' => false, 'created_at' => now()],
        );

        return true;
    }

    /**
     * The session starts counting: one of the plan's chats this month, else one extra chat. False when neither is left
     * (other chats used them up meanwhile): the assistant then hands this chat to the team. Already counted: true.
     */
    public function charge(ChatConversation $conversation, Shop $shop): bool
    {
        $charged = DB::transaction(function () use ($conversation, $shop): ?array {
            // One at a time per shop, so two chats reaching their third reply together cannot both take the last one.
            $locked = Shop::query()->whereKey($shop->id)->lockForUpdate()->firstOrFail();

            $session = $this->session($conversation)->first() ?? new AssistantChat([
                'chat_conversation_id' => $conversation->id,
                'session_from' => $conversation->request_from,
                'created_at' => now(),
            ]);

            if ($session->counted_at !== null) {
                return ['source' => 'existing'];
            }

            $used = $this->used($locked);

            if ($used < $locked->aiChatsPerMonth()) {
                $session->fill(['from_credit' => false, 'counted_at' => now()])->save();

                return ['source' => 'plan', 'used' => $used + 1, 'credits' => $locked->aiChatCredits()];
            }

            $credits = $locked->aiChatCredits();

            if ($credits === 0) {
                return null;
            }

            $locked->update(['settings' => [...($locked->settings ?? []), 'ai_chat_credits' => $credits - 1]]);
            $session->fill(['from_credit' => true, 'counted_at' => now()])->save();

            return ['source' => 'credit', 'used' => $used, 'credits' => $credits - 1];
        });

        if ($charged === null) {
            return false;
        }

        $this->notify($shop, $charged);

        return true;
    }

    /**
     * Whether the assistant could answer this chat session now: it already took it on, or there are chats left.
     */
    public function mayAnswer(ChatConversation $conversation, Shop $shop): bool
    {
        return $this->session($conversation)->exists() || $this->hasRoom($shop);
    }

    /**
     * Whether the team may ask the AI for a reply to a buyer ("AI suggestion"): the plan has AI replies, it is paid up,
     * and there are AI chats left this month (or extra ones). Sorting chats and drafting sales do not depend on this.
     */
    public function mayDraftReplies(Shop $shop): bool
    {
        return ! $shop->hasLapsedPlan() && $shop->aiAnswersInPlan() && $this->hasRoom($shop);
    }

    private function hasRoom(Shop $shop): bool
    {
        return $this->used($shop) < $shop->aiChatsPerMonth() || $shop->aiChatCredits() > 0;
    }

    /**
     * @return Builder<AssistantChat>
     */
    private function session(ChatConversation $conversation): Builder
    {
        return AssistantChat::query()->where('chat_conversation_id', $conversation->id)->where('session_from', $conversation->request_from);
    }

    /**
     * @param  array{source: string, used?: int, credits?: int}  $taken
     */
    private function notify(Shop $shop, array $taken): void
    {
        if ($taken['source'] === 'existing') {
            return;
        }

        $allowance = $shop->aiChatsPerMonth();

        $stage = match (true) {
            $taken['source'] === 'plan' && $taken['used'] === $allowance => 'plan_used',
            $taken['source'] === 'plan' && $taken['used'] === (int) ceil($allowance * self::WARN_AT) => 'warning',
            $taken['source'] === 'credit' && $taken['credits'] === 0 => 'credits_used',
            default => null,
        };

        // On the free trial the same moments say "trial": its chats do not come back next month.
        if ($stage !== null && $shop->isOnTrial()) {
            $stage = 'trial_'.$stage;
        }

        if ($stage !== null) {
            Notification::send($shop->recipients(), new AssistantAllowanceNotification($shop->id, $taken['used'], $allowance, $taken['credits'], $stage, $shop->hasCustomPlan() ? null : $shop->plan()->value));
        }
    }
}
