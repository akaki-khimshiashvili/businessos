<?php

namespace App\Jobs;

use App\Models\ChannelConnection;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Services\Channels\MetaApiException;
use App\Services\Posts\PostCatalog;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Brings one Instagram account's or Facebook Page's newest posts and the product each shows (see PostCatalog).
 * Unique only while it waits: a post published while an account is being read gets a sync of its own.
 */
class SyncAccountPosts implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct(public int $connectionId) {}

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function handle(PostCatalog $catalog, CurrentShop $currentShop): void
    {
        $connection = ChannelConnection::withoutGlobalScope(ShopScope::class)->find($this->connectionId);
        $shop = $connection !== null ? Shop::query()->find($connection->shop_id) : null;

        // Posts are read for the products they show: a clinic or responder has none.
        if ($connection === null || $shop === null || ! $shop->isShop()) {
            return;
        }

        $currentShop->runAs($shop, function () use ($catalog, $connection): void {
            try {
                $catalog->sync($connection);
            } catch (MetaApiException $exception) {
                if ($exception->isExpiredLogin()) {
                    $connection->markLoginExpired($exception->getMessage());
                }

                Log::warning('Post catalog sync failed', ['connection' => $connection->id, 'error' => $exception->getMessage()]);
            }
        });
    }
}
