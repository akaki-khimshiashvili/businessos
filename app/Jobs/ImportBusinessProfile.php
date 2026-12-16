<?php

namespace App\Jobs;

use App\Models\ProfileDraft;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Services\Profile\ProfileImporter;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Reads a business's connected Instagram / Facebook account (and website) into a draft of its details for the owner to
 * review. An online shop is read only when its owner asked for it on Shop details (a draft is waiting to be read).
 */
class ImportBusinessProfile implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public int $uniqueFor = 300;

    public function __construct(public int $shopId) {}

    public function uniqueId(): string
    {
        return (string) $this->shopId;
    }

    public function handle(ProfileImporter $importer, CurrentShop $currentShop): void
    {
        $shop = Shop::query()->find($this->shopId);

        if ($shop === null) {
            return;
        }

        $currentShop->runAs($shop, function () use ($importer, $shop): void {
            if ($shop->isShop() && ProfileDraft::current()?->status !== ProfileDraft::READING) {
                return;
            }

            $importer->run($shop);
        });
    }

    public function failed(?Throwable $exception): void
    {
        ProfileDraft::withoutGlobalScope(ShopScope::class)->where('shop_id', $this->shopId)->where('status', ProfileDraft::READING)
            ->update(['status' => ProfileDraft::FAILED, 'error' => 'Something went wrong while reading the accounts. Please try again.']);
    }
}
