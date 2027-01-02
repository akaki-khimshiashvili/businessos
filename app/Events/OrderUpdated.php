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
 * An order came in, or its status or payment changed. Open order lists and the home page refresh themselves: their props
 * are live on this event. Sent straight to Reverb and rescued, like ChatUpdated; carries ids only.
 */
class OrderUpdated implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public const BROADCAST_NAME = 'order.updated';

    public function __construct(
        public int $shopId,
        public int $orderId,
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
     * @return array{orderId: int}
     */
    public function broadcastWith(): array
    {
        return ['orderId' => $this->orderId];
    }
}
