<?php

namespace App\Services\Assistant;

use App\Models\AssistantReply;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Notifications\AssistantAllowanceNotification;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * The shop's AI replies: every answer the assistant writes to a buyer and every "AI suggestion" for the team counts as
 * one. First the plan's replies for the calendar month (on the free trial: for the whole trial); once those run out,
 * the extra replies the shop bought, which never expire. With nothing left the assistant stops at once.
 *
 * The owner is told at 80% of the plan's replies, when they run out, and when the extra replies run out.
 */
class AssistantAllowance
{
    public function __construct(private CurrentShop $currentShop) {}

    /** Share of the plan's replies at which the owner gets an early warning. */
    private const WARN_AT = 0.8;

    /**
     * The plan's AI replies the shop has used this calendar month (extra replies are counted separately).
     * A new plan starts with all its replies: only replies since it started count (settings.ai_usage_from).
     */
    public function used(?Shop $shop = null): int
    {
        $shop ??= $this->currentShop->get();

        // The free trial's replies are for the whole trial, not per month: they count from its start.
        if ($shop?->isOnTrial()) {
            return AssistantReply::query()->where('from_credit', false)->where('created_at', '>=', Carbon::parse($shop->trial()['started_at']))->count();
        }

        $from = now()->startOfMonth();
        $reset = $shop?->settings['ai_usage_from'] ?? null;

        if (is_string($reset) && Carbon::parse($reset)->greaterThan($from)) {
            $from = Carbon::parse($reset);
        }

        return AssistantReply::query()->where('from_credit', false)->where('created_at', '>=', $from)->count();
    }

    /**
     * The AI replies as the plan page and Connected accounts show them: used, allowed, extra, and when they start again
     * (the 1st of next month; on the free trial, the day it ends).
     *
     * @return array{used: int, allowance: int, credits: int, resetsOn: string, trial: bool}
     */
    public function usage(Shop $shop): array
    {
        $trialEnds = $shop->isOnTrial() ? $shop->trialEndsAt() : null;

        return [
            'used' => $this->used($shop),
            'allowance' => $shop->aiRepliesPerMonth(),
            // Extra replies bought and not used yet: they never expire.
            'credits' => $shop->aiReplyCredits(),
            'resetsOn' => ($trialEnds ?? now()->addMonthNoOverflow()->startOfMonth())->locale(app()->getLocale())->translatedFormat('j F'),
            'trial' => $trialEnds !== null,
        ];
    }

    /**
     * Whether the shop still has AI replies: the plan's replies this month, or extra ones.
     */
    public function hasRepliesLeft(Shop $shop): bool
    {
        return $this->used($shop) < $shop->aiRepliesPerMonth() || $shop->aiReplyCredits() > 0;
    }

    /**
     * Whether the team may ask the AI for a reply to a buyer ("AI suggestion"): the plan has AI replies, it is paid up,
     * and there are AI replies left this month (or extra ones). Sorting chats and drafting sales do not depend on this.
     */
    public function mayDraftReplies(Shop $shop): bool
    {
        return ! $shop->hasLapsedPlan() && $this->hasRepliesLeft($shop);
    }

    /**
     * One AI reply was made: it counts against the plan's replies this month, else against one extra reply. When another
     * reply took the last one meanwhile, this one (already made) is still counted against the plan; extra replies never
     * go below zero. Runs in the shop's context.
     */
    public function record(ChatConversation $conversation, Shop $shop): void
    {
        [$locked, $fromCredit, $used, $credits] = DB::transaction(function () use ($conversation, $shop): array {
            // One at a time per shop, so two replies cannot both take the last one.
            $locked = Shop::query()->whereKey($shop->id)->lockForUpdate()->firstOrFail();

            $used = $this->used($locked);
            $credits = $locked->aiReplyCredits();
            $fromCredit = $used >= $locked->aiRepliesPerMonth() && $credits > 0;

            if ($fromCredit) {
                $credits--;
                $locked->update(['settings' => [...($locked->settings ?? []), 'ai_reply_credits' => $credits]]);
            }

            AssistantReply::query()->create([
                'shop_id' => $locked->id,
                'chat_conversation_id' => $conversation->id,
                'from_credit' => $fromCredit,
                'created_at' => now(),
            ]);

            return [$locked, $fromCredit, $fromCredit ? $used : $used + 1, $credits];
        });

        $this->notify($locked, $fromCredit, $used, $credits);
    }

    private function notify(Shop $shop, bool $fromCredit, int $used, int $credits): void
    {
        $allowance = $shop->aiRepliesPerMonth();

        $stage = match (true) {
            ! $fromCredit && $used === $allowance => 'plan_used',
            ! $fromCredit && $used === (int) ceil($allowance * self::WARN_AT) => 'warning',
            $fromCredit && $credits === 0 => 'credits_used',
            default => null,
        };

        // On the free trial the same moments say "trial": its replies do not come back next month.
        if ($stage !== null && $shop->isOnTrial()) {
            $stage = 'trial_'.$stage;
        }

        if ($stage !== null) {
            Notification::send($shop->recipients(), new AssistantAllowanceNotification($shop->id, $used, $allowance, $credits, $stage, $shop->hasCustomPlan() ? null : $shop->plan()->value));
        }
    }
}
