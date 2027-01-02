<?php

namespace App\Services\Notifications;

use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Puts notifications about the same thing together, so a busy post or a run of orders is one line in the bell: comments
 * under one post, everything about one chat, new orders, and stock running out.
 */
class NotificationGroups
{
    /**
     * What the notification is about, for what may be shown together; null for one that always stands alone.
     *
     * @param  array<string, mixed>  $data
     */
    public static function keyOf(array $data): ?string
    {
        return match ($data['kind'] ?? '') {
            'chat' => isset($data['post']['id']) ? 'post:'.$data['post']['id'] : 'chat:'.($data['conversationId'] ?? ''),
            'handoff', 'lead' => 'chat:'.($data['conversationId'] ?? ''),
            'order' => 'orders',
            'stock' => 'stock',
            default => null,
        };
    }

    /**
     * The notifications in groups, in the order they were given. New ones are together whatever day they came; read ones
     * are kept apart by day, so last week's orders do not join today's.
     *
     * @param  Collection<int, DatabaseNotification>  $notifications  Newest first
     * @return Collection<int, Collection<int, DatabaseNotification>>
     */
    public function of(Collection $notifications, string $timezone): Collection
    {
        return $notifications->groupBy(function (DatabaseNotification $notification) use ($timezone): string {
            $key = self::keyOf($notification->data);

            return match (true) {
                $key === null => 'single:'.$notification->id,
                $notification->read_at === null => 'new:'.$key,
                default => 'read:'.($notification->created_at ?? Carbon::now())->copy()->setTimezone($timezone)->toDateString().':'.$key,
            };
        })->values();
    }
}
