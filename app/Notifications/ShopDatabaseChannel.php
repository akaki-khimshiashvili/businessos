<?php

namespace App\Notifications;

use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification;

/**
 * Laravel's database channel, plus the shop the notification belongs to, so the bell only shows
 * what happened in the shop the person is working in.
 */
class ShopDatabaseChannel extends DatabaseChannel
{
    /**
     * @return array<string, mixed>
     */
    protected function buildPayload($notifiable, Notification $notification): array
    {
        return [
            ...parent::buildPayload($notifiable, $notification),
            'shop_id' => $notification instanceof ShopNotification ? $notification->shopId : null,
        ];
    }
}
