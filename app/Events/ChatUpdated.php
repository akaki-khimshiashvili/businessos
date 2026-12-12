<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A chat got a new message (or was sent a reply). Open chat pages and the inbox list refresh themselves:
 * their props are live on this event (see ChatInboxController).
 *
 * Sent straight to Reverb, not queued: a queued broadcast waits behind slow AI-reply jobs and chats lag by seconds.
 * Rescued: if Reverb is unreachable, the message is still saved and sent; pages just miss one live refresh.
 *
 * Carries ids only. It makes no sound: alerts follow the bell's notifications, which are sent only when the team is needed.
 */
class ChatUpdated implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public const BROADCAST_NAME = 'chat.updated';

    public function __construct(
        public int $shopId,
        public int $conversationId,
    ) {}

    public static function channelName(int $shopId): string
    {
        return 'shop.'.$shopId;
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel(self::channelName($this->shopId))];
    }

    public function broadcastAs(): string
    {
        return self::BROADCAST_NAME;
    }

    /**
     * @return array{conversationId: int}
     */
    public function broadcastWith(): array
    {
        return ['conversationId' => $this->conversationId];
    }
}
