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
 * Carries ids only, plus for an alert the sound to play and who wrote what (for the desktop notification); every member
 * of the shop may see its chats.
 */
class ChatUpdated implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public const BROADCAST_NAME = 'chat.updated';

    /** A buyer wrote (a direct message or a comment): the usual chime. */
    public const SOUND_MESSAGE = 'message';

    /** The assistant passed on a finished order for the team to confirm: its own, more noticeable sound. */
    public const SOUND_ORDER = 'order';

    /**
     * @param  self::SOUND_*|null  $sound  What the team's open pages play; null: a quiet refresh
     * @param  string|null  $buyer  Who wrote, for the desktop notification (only sent with a sound)
     * @param  string|null  $preview  The start of their message, for the desktop notification
     */
    public function __construct(
        public int $shopId,
        public int $conversationId,
        public ?string $sound = null,
        public ?string $buyer = null,
        public ?string $preview = null,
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
     * @return array{conversationId: int, sound: string|null, buyer?: string|null, preview?: string|null}
     */
    public function broadcastWith(): array
    {
        $payload = ['conversationId' => $this->conversationId, 'sound' => $this->sound];

        // Shown in the team's desktop notification (they may see the shop's chats anyway); quiet refreshes carry ids only.
        if ($this->sound !== null) {
            $payload['buyer'] = $this->buyer;
            $payload['preview'] = $this->preview;
        }

        return $payload;
    }
}
