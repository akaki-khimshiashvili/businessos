<?php

namespace App\Console\Commands;

use App\Enums\ChannelProvider;
use App\Jobs\PollChannelMessages;
use App\Models\ChannelConnection;
use App\Models\Scopes\ShopScope;
use App\Services\Channels\MetaInboxPoller;
use App\Services\Channels\WebhookHealth;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Checks connected Instagram / Facebook accounts for messages Meta did not deliver by webhook. The scheduler runs it
 * every few seconds and only the accounts that are due are asked: every few minutes, or once a minute without webhooks
 * (see WebhookHealth).
 *
 * The checks run right here, many accounts side by side, so the queue stays free for the AI's replies. --queue hands each
 * check to the queue workers instead.
 */
#[Signature('channels:poll {--queue : Queue one check per account instead of checking here}')]
#[Description('Import new Instagram / Messenger messages that webhooks missed')]
class PollChannels extends Command
{
    public function handle(MetaInboxPoller $poller, WebhookHealth $health): int
    {
        $connections = ChannelConnection::withoutGlobalScope(ShopScope::class)
            ->where('is_demo', false)
            ->where('status', ChannelConnection::STATUS_ACTIVE)
            ->whereNot('provider', ChannelProvider::Whatsapp)
            ->get()
            ->filter(fn (ChannelConnection $connection): bool => $health->isDueForPolling($connection));

        if ($this->option('queue')) {
            $connections->each(fn (ChannelConnection $connection) => PollChannelMessages::dispatch($connection->id));

            return self::SUCCESS;
        }

        $added = $poller->pollMany($connections);

        foreach ($connections as $connection) {
            $this->components->twoColumnDetail("{$connection->provider->value} · {$connection->name}", ($added[$connection->id] ?? 0).' new');
        }

        return self::SUCCESS;
    }
}
