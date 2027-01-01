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

    /** How long an account is left alone after Meta said "too many calls": asking on keeps the block going. */
    public const PAUSE_MINUTES = 30;

    /** After such a refusal the account is checked only as often as the safety net, for this many days. */
    private const SLOW_DAYS = 7;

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

    /**
     * Meta refused because of too many calls: the account is not asked for a while, and less often after that.
     */
    public function pausePolling(ChannelConnection $connection): void
    {
        Cache::put($this->pauseKey($connection), true, now()->addMinutes(self::PAUSE_MINUTES));
        Cache::put($this->slowKey($connection), true, now()->addDays(self::SLOW_DAYS));
    }

    public function isDueForPolling(ChannelConnection $connection): bool
    {
        if (Cache::has($this->pauseKey($connection))) {
            return false;
        }

        return (! Cache::has($this->key($connection->provider, $connection->external_id)) && ! Cache::has($this->slowKey($connection)))
            || $connection->messages_checked_at === null
            || $connection->messages_checked_at->lte(now()->subSeconds(self::SAFETY_NET_SECONDS));
    }

    private function pauseKey(ChannelConnection $connection): string
    {
        return "meta.polling-paused.{$connection->provider->value}.{$connection->external_id}";
    }

    private function slowKey(ChannelConnection $connection): string
    {
        return "meta.polling-slow.{$connection->provider->value}.{$connection->external_id}";
    }

    private function key(ChannelProvider $provider, string $accountId): string
    {
        return "meta.webhooks-working.{$provider->value}.{$accountId}";
    }
}
