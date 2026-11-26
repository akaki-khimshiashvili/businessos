<?php

namespace App\Services\Assistant;

use App\Models\AssistantChat;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Notifications\AssistantAllowanceNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * The shop's AI chats: how many chat sessions (from a buyer's first message until the team presses "Finished") the
 * assistant may take on. First the plan's chats for the calendar month; once those run out, the extra chats the shop
 * bought, which never expire. A session it already took on keeps going; with nothing left, new chats go to the team.
 *
 * The owner is told at 80% of the plan's chats, when they run out, and when the extra chats run out.
 */
class AssistantAllowance
{
    /** Share of the plan's chats at which the owner gets an early warning. */
    private const WARN_AT = 0.8;

    /**
     * The plan's AI chats the shop has used this calendar month (extra chats are counted separately).
     */
    public function used(): int
    {
        return AssistantChat::query()->where('from_credit', false)->where('created_at', '>=', now()->startOfMonth())->count();
    }

    /**
     * Whether the assistant may answer this chat session: yes when it already took it on, or when the shop has plan
     * chats left this month or extra chats (then it uses one). Runs in the shop's context.
     */
    public function takeOn(ChatConversation $conversation, Shop $shop): bool
    {
        $taken = DB::transaction(function () use ($conversation, $shop): ?array {
            // One session at a time per shop, so two chats arriving together cannot both take the last one.
            $locked = Shop::query()->whereKey($shop->id)->lockForUpdate()->firstOrFail();

            if (AssistantChat::query()->where('chat_conversation_id', $conversation->id)->where('session_from', $conversation->request_from)->exists()) {
                return ['source' => 'existing'];
            }

            $used = $this->used();

            if ($used < $locked->aiChatsPerMonth()) {
                $this->record($conversation, fromCredit: false);

                return ['source' => 'plan', 'used' => $used + 1, 'credits' => $locked->aiChatCredits()];
            }

            $credits = $locked->aiChatCredits();

            if ($credits === 0) {
                return null;
            }

            $locked->update(['settings' => [...($locked->settings ?? []), 'ai_chat_credits' => $credits - 1]]);
            $this->record($conversation, fromCredit: true);

            return ['source' => 'credit', 'used' => $used, 'credits' => $credits - 1];
        });

        if ($taken === null) {
            return false;
        }

        $this->notify($shop, $taken);

        return true;
    }

    private function record(ChatConversation $conversation, bool $fromCredit): void
    {
        AssistantChat::create([
            'chat_conversation_id' => $conversation->id,
            'session_from' => $conversation->request_from,
            'from_credit' => $fromCredit,
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array{source: string, used?: int, credits?: int}  $taken
     */
    private function notify(Shop $shop, array $taken): void
    {
        $allowance = $shop->aiChatsPerMonth();

        $stage = match (true) {
            $taken['source'] === 'plan' && $taken['used'] === $allowance => 'plan_used',
            $taken['source'] === 'plan' && $taken['used'] === (int) ceil($allowance * self::WARN_AT) => 'warning',
            $taken['source'] === 'credit' && $taken['credits'] === 0 => 'credits_used',
            default => null,
        };

        if ($stage !== null) {
            Notification::send($shop->recipients(), new AssistantAllowanceNotification($shop->id, $taken['used'], $allowance, $taken['credits'], $stage));
        }
    }
}
