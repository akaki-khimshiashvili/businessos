<?php

namespace App\Jobs;

use App\Models\ChannelConnection;
use App\Models\Scopes\ShopScope;
use App\Services\Channels\MetaInboxPoller;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Checks one connected account for messages Meta did not deliver by webhook (see MetaInboxPoller).
 * At most one check per account waits or runs at a time, so a slow Meta never piles them up.
 */
class PollChannelMessages implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** The lock is released when the job ends; this only clears it if a worker died mid-job. */
    public int $uniqueFor = 120;

    public function __construct(public int $connectionId) {}

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function handle(MetaInboxPoller $poller): void
    {
        $connection = ChannelConnection::withoutGlobalScope(ShopScope::class)->find($this->connectionId);

        if ($connection !== null) {
            $poller->poll($connection);
        }
    }
}
