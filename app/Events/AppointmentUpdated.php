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
 * A visit was booked, moved, cancelled or changed. Pages that list visits (Booking chats) refresh themselves: their props are
 * live on this event. Sent straight to Reverb and rescued, like ChatUpdated; carries ids only.
 */
class AppointmentUpdated implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public const BROADCAST_NAME = 'appointment.updated';

    public function __construct(
        public int $shopId,
        public int $appointmentId,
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
     * @return array{appointmentId: int}
     */
    public function broadcastWith(): array
    {
        return ['appointmentId' => $this->appointmentId];
    }
}
