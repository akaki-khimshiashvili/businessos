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
 * every few seconds; an account whose webhooks are arriving is checked once a minute (see WebhookHealth).
 *
 * The checks run right here, so the queue stays free for the AI's replies (a check is one quick call to Meta). With many
 * accounts, --queue hands each check to the queue workers instead, so they run side by side.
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

        foreach ($connections as $connection) {
            if ($this->option('queue')) {
                PollChannelMessages::dispatch($connection->id);
            } else {
                $this->components->twoColumnDetail("{$connection->provider->value} · {$connection->name}", $poller->poll($connection).' new');
            }
        }

        return self::SUCCESS;
    }
}
