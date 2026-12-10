<?php

namespace App\Jobs;

use App\Models\Shop;
use App\Services\Ads\AdviceTranslator;
use App\Services\Ads\ShopAdvisor;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Writes new "what to do next" advice in the background (an AI call can take a while), in the owner's language, then
 * puts it into the app's other language so switching the language switches the advice. The advice shows as soon as it is
 * written; the translation follows.
 */
class RefreshShopAdvice implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public int $timeout = 360;

    public function __construct(public int $shopId, public ?string $locale = null) {}

    public function uniqueId(): string
    {
        return (string) $this->shopId;
    }

    public function handle(ShopAdvisor $advisor, AdviceTranslator $translator, CurrentShop $currentShop): void
    {
        $shop = Shop::query()->find($this->shopId);

        if ($shop === null) {
            return;
        }

        $currentShop->runAs($shop, function () use ($advisor, $translator, $shop): void {
            $translator->translateMissing($advisor->refresh($shop, CarbonImmutable::now(), $this->locale));
        });
    }
}
