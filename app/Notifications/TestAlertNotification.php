<?php

namespace App\Notifications;

/**
 * "Check it works" in the bell's sound settings: travels the same way as a real notification (queue, then Reverb), but is
 * not kept in the bell and goes only to the person who asked.
 */
class TestAlertNotification extends ShopNotification
{
    /**
     * @param  'message'|'order'  $sound
     */
    public function __construct(int $shopId, private readonly string $sound)
    {
        parent::__construct($shopId);
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['broadcast'];
    }

    /**
     * @return array{kind: string, sound: string}
     */
    public function toArray(object $notifiable): array
    {
        return ['kind' => 'test', 'sound' => $this->sound];
    }
}
