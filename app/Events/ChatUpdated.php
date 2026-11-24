<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A chat got a new message (or was sent a reply). Open chat pages and the inbox list refresh themselves:
 * their props are live on this event (see ChatInboxController).
 *
 * Carries ids only; every member of the shop may see its chats.
 */
class ChatUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public const BROADCAST_NAME = 'chat.updated';

    public function __construct(public int $shopId, public int $conversationId) {}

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
