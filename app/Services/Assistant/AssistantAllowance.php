<?php

namespace App\Services\Assistant;

use App\Models\AssistantChat;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Notifications\AssistantAllowanceNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * The shop's monthly allowance of AI chats: how many chat sessions (from a buyer's first message until the team presses
 * "Finished") the assistant may take on each calendar month. A session it already took on keeps going; once the
 * allowance is used up, new chats go to the team. The owner is told at 80% and when it runs out.
 */
class AssistantAllowance
{
    /** Share of the allowance at which the owner gets an early warning. */
    private const WARN_AT = 0.8;

    /**
     * AI chats the shop has used this calendar month.
     */
    public function used(): int
    {
        return AssistantChat::query()->where('created_at', '>=', now()->startOfMonth())->count();
    }

    /**
     * Whether the assistant may answer this chat session: yes when it already took it on, or when the shop has AI chats
     * left this month (then it counts as one). Runs in the shop's context.
     */
    public function takeOn(ChatConversation $conversation, Shop $shop): bool
    {
        $used = DB::transaction(function () use ($conversation, $shop): ?int {
            // One session at a time per shop, so two chats arriving together cannot both take the last one.
            Shop::query()->whereKey($shop->id)->lockForUpdate()->first();

            if (AssistantChat::query()->where('chat_conversation_id', $conversation->id)->where('session_from', $conversation->request_from)->exists()) {
                return 0;
            }

            $used = $this->used();

            if ($used >= $shop->aiChatsPerMonth()) {
                return null;
            }

            AssistantChat::create([
                'chat_conversation_id' => $conversation->id,
                'session_from' => $conversation->request_from,
                'created_at' => now(),
            ]);

            return $used + 1;
        });

        if ($used === null) {
            return false;
        }

        $allowance = $shop->aiChatsPerMonth();

        if ($used > 0 && ($used === (int) ceil($allowance * self::WARN_AT) || $used === $allowance)) {
            Notification::send($shop->recipients(), new AssistantAllowanceNotification($shop->id, $used, $allowance));
        }

        return true;
    }
}
