<?php

namespace App\Jobs;

use App\Models\AdAccount;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Services\Ads\AdSync;
use App\Services\Ads\ShopAdvisor;
use App\Services\Channels\MetaApiException;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Brings the shop's ads and their numbers from Meta. The first time, it also writes the shop's first "what to do next"
 * advice; after that the owner asks for new advice (the AI may write it only a few times a month).
 *
 * When Meta refuses (an expired login, a missing permission) the account is marked broken and the owner sees why on
 * the Ads page; the advice is left as it was.
 */
class SyncAdAccount implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 600;

    public function __construct(public int $adAccountId) {}

    public function uniqueId(): string
    {
        return (string) $this->adAccountId;
    }

    public function handle(AdSync $sync, ShopAdvisor $advisor, CurrentShop $currentShop): void
    {
        $account = AdAccount::withoutGlobalScope(ShopScope::class)->find($this->adAccountId);
        $shop = $account !== null ? Shop::query()->find($account->shop_id) : null;

        if ($account === null || $shop === null) {
            return;
        }

        $currentShop->runAs($shop, function () use ($account, $shop, $sync, $advisor): void {
            try {
                $sync->sync($account);
            } catch (MetaApiException $exception) {
                Log::warning('Ads sync failed', ['account' => $account->id, 'error' => $exception->getMessage()]);

                return;
            }

            if ($advisor->latest() === null) {
                $advisor->refresh($shop, CarbonImmutable::now());
            }
        });
    }
}
