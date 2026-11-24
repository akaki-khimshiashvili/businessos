<?php

namespace App\Console\Commands;

use App\Enums\ChannelProvider;
use App\Models\ChannelConnection;
use App\Models\Scopes\ShopScope;
use App\Services\Channels\MetaApiException;
use App\Services\Channels\MetaClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('channels:refresh-tokens')]
#[Description('Keep Instagram logins alive: tokens last 60 days, so those ending within 15 days are renewed')]
class RefreshChannelTokens extends Command
{
    public function handle(MetaClient $meta): int
    {
        $connections = ChannelConnection::withoutGlobalScope(ShopScope::class)
            ->where('provider', ChannelProvider::Instagram)
            ->where('is_demo', false)
            ->where('status', ChannelConnection::STATUS_ACTIVE)
            ->whereNotNull('token_expires_at')
            ->where('token_expires_at', '<', now()->addDays(15))
            ->get();

        foreach ($connections as $connection) {
            try {
                $connection->update($meta->refreshToken($connection));
                $this->components->info("Renewed {$connection->name}.");
            } catch (MetaApiException $exception) {
                // The owner sees this on Connected accounts and logs in again.
                $connection->update(['status' => ChannelConnection::STATUS_ERROR, 'last_error' => mb_strimwidth($exception->getMessage(), 0, 250, '…')]);
                $this->components->warn("{$connection->name}: {$exception->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
