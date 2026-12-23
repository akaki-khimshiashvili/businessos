<?php

namespace App\Services\Channels;

use App\Enums\ChannelProvider;
use App\Models\ChannelConnection;
use Illuminate\Support\Facades\Cache;

/**
 * Whether Meta is delivering an account's messages by webhook. While it is, the account is polled only once in a while
 * as a safety net; an account with no webhook yet, or whose safety net found a message the webhooks missed, is polled
 * on every run until a webhook arrives.
 */
class WebhookHealth
{
    /** How often an account with working webhooks is still checked. */
    public const SAFETY_NET_SECONDS = 60;

    /** A message this old that only polling brought was not delivered by webhook. */
    private const MISSED_AFTER_SECONDS = 20;

    public function received(IncomingMessage $message): void
    {
        // Comments are a separate subscription, echoes are our own words, and an old message is a late retry:
        // none of them says that buyers' messages arrive now.
        if ($message->fromShop || $message->isComment() || $message->sentAt->lt(now()->subMinutes(5))) {
            return;
        }

        Cache::put($this->key($message->provider, $message->accountId), true, now()->addDay());
    }

    public function foundByPolling(ChannelConnection $connection, IncomingMessage $message): void
    {
        if ($message->fromShop || $message->sentAt->gt(now()->subSeconds(self::MISSED_AFTER_SECONDS))) {
            return;
        }

        Cache::forget($this->key($connection->provider, $connection->external_id));
    }

    /**
     * Whether Meta delivers this account's messages by itself, so that a message is here as soon as it is written.
     */
    public function delivers(ChannelConnection $connection): bool
    {
        return $connection->is_demo || $connection->provider->isMessagingOnly() || Cache::has($this->key($connection->provider, $connection->external_id));
    }

    public function isDueForPolling(ChannelConnection $connection): bool
    {
        return ! Cache::has($this->key($connection->provider, $connection->external_id))
            || $connection->messages_checked_at === null
            || $connection->messages_checked_at->lte(now()->subSeconds(self::SAFETY_NET_SECONDS));
    }

    private function key(ChannelProvider $provider, string $accountId): string
    {
        return "meta.webhooks-working.{$provider->value}.{$accountId}";
    }
}
