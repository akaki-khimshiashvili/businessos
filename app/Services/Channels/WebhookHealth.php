<?php

namespace App\Services\Channels;

use App\Enums\ChannelProvider;
use App\Models\ChannelConnection;
use Illuminate\Support\Facades\Cache;

/**
 * Whether Meta is delivering an account's messages by webhook, and how often the account is checked for missed ones.
 *
 * Webhooks are how messages arrive; the checks are only a safety net, and every check uses up the account's own limit at
 * Meta. An account whose webhooks arrived in the last day is checked every five minutes, any other once a minute: a quiet
 * account has no webhooks either, so "none lately" does not mean they are broken. Only when a check finds a message the
 * webhooks missed is the account checked often, for a few minutes, so that buyer is answered without long waits.
 */
class WebhookHealth
{
    /** How often an account with working webhooks is still checked. */
    public const SAFETY_NET_SECONDS = 300;

    /** How often an account is checked when no webhook came lately (it may simply be quiet). */
    public const UNPROVEN_SECONDS = 60;

    /** How often, and for how long, an account is checked after a check found a message the webhooks missed. */
    public const MISSED_SECONDS = 10;

    private const MISSED_MINUTES = 5;

    /** How long an account is left alone after Meta said "too many calls" (asking on keeps the block going): as long as Meta expects, within these. */
    public const PAUSE_MINUTES = 30;

    public const PAUSE_MAX_MINUTES = 360;

    /** After such a refusal the account is never checked more often than once a minute, for this many days. */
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
        if ($message->fromShop) {
            return;
        }

        if ($message->sentAt->lte(now()->subSeconds(self::MISSED_AFTER_SECONDS))) {
            Cache::forget($this->key($connection->provider, $connection->external_id));
        }

        if (! Cache::has($this->key($connection->provider, $connection->external_id))) {
            Cache::put($this->pollingKey('missed', $connection), true, now()->addMinutes(self::MISSED_MINUTES));
        }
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
    public function pausePolling(ChannelConnection $connection, ?int $minutes = null): void
    {
        Cache::put($this->pollingKey('paused', $connection), true, now()->addMinutes(max(self::PAUSE_MINUTES, min(self::PAUSE_MAX_MINUTES, $minutes ?? 0))));
        Cache::put($this->pollingKey('slow', $connection), true, now()->addDays(self::SLOW_DAYS));
    }

    /**
     * Meta is being asked now. Counted whatever it answers, so an account that keeps failing is not asked more often.
     */
    public function polled(ChannelConnection $connection): void
    {
        Cache::put($this->pollingKey('asked', $connection), now()->getTimestamp(), now()->addSeconds(self::SAFETY_NET_SECONDS * 2));
    }

    public function isDueForPolling(ChannelConnection $connection): bool
    {
        if (Cache::has($this->pollingKey('paused', $connection))) {
            return false;
        }

        $asked = Cache::get($this->pollingKey('asked', $connection));

        return ! is_numeric($asked) || now()->getTimestamp() - (int) $asked >= $this->secondsBetweenChecks($connection);
    }

    private function secondsBetweenChecks(ChannelConnection $connection): int
    {
        return match (true) {
            Cache::has($this->key($connection->provider, $connection->external_id)) => self::SAFETY_NET_SECONDS,
            Cache::has($this->pollingKey('missed', $connection)) && ! Cache::has($this->pollingKey('slow', $connection)) => self::MISSED_SECONDS,
            default => self::UNPROVEN_SECONDS,
        };
    }

    private function pollingKey(string $what, ChannelConnection $connection): string
    {
        return "meta.polling-{$what}.{$connection->provider->value}.{$connection->external_id}";
    }

    private function key(ChannelProvider $provider, string $accountId): string
    {
        return "meta.webhooks-working.{$provider->value}.{$accountId}";
    }
}
