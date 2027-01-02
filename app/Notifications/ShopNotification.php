<?php

namespace App\Notifications;

use App\Enums\ShopRole;
use App\Enums\StaffPermission;
use App\Models\User;
use App\Services\Notifications\NotificationPresenter;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Traits\Localizable;

/**
 * A notification that belongs to one shop. It is stored (so the bell remembers it) and broadcast
 * on the person's private channel, where the shared `notifications` prop listens for it.
 *
 * The stored data is language-neutral; NotificationPresenter turns it into text in the reader's language.
 */
abstract class ShopNotification extends Notification
{
    use Localizable, Queueable;

    /** The broadcast name the live `notifications` prop listens for. */
    public const BROADCAST_NAME = 'notification.created';

    public function __construct(public readonly int $shopId) {}

    /**
     * What happened, without any text: kind, ids and the facts the message is built from.
     *
     * @return array<string, mixed>
     */
    abstract public function toArray(object $notifiable): array;

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        // A clinic's doctor hears about their own appointments only, never chats or the business.
        if (! $this->reachesDoctors() && $notifiable instanceof User
            && $notifiable->memberships()->where('shop_id', $this->shopId)->where('role', ShopRole::Doctor)->exists()) {
            return [];
        }

        // Notifications that quote a buyer's message go only to people the owner let read chats, orders to those with orders.
        $permission = $this->requiredPermission();

        if ($permission !== null && $notifiable instanceof User) {
            $member = $notifiable->memberships()->where('shop_id', $this->shopId)->first();

            if ($member === null || ! $member->allows($permission)) {
                return [];
            }
        }

        return ['database', 'broadcast'];
    }

    public function reachesDoctors(): bool
    {
        return false;
    }

    /**
     * Whether this notification carries chat contents (a buyer's message, a lead), so only staff the owner allowed to
     * read chats may receive it.
     */
    public function requiresChatsAccess(): bool
    {
        return false;
    }

    /**
     * What someone must be allowed to do to receive this notification; null when everyone in the shop may.
     */
    public function requiredPermission(): ?StaffPermission
    {
        return $this->requiresChatsAccess() ? StaffPermission::Chats : null;
    }

    public function broadcastAs(): string
    {
        return self::BROADCAST_NAME;
    }

    /**
     * Sent after the surrounding transaction commits, so the live refresh never reads a row that is not there yet.
     */
    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        $locale = $notifiable instanceof User ? $notifiable->locale : App::getLocale();

        $item = $this->withLocale(
            $locale,
            fn (): array => app(NotificationPresenter::class)->present($this->id, $this->toArray($notifiable), null, Carbon::now()),
        );

        return (new BroadcastMessage(['shopId' => $this->shopId, 'item' => $item]))->afterCommit();
    }
}
