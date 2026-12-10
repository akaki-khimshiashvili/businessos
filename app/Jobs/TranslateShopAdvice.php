<?php

namespace App\Jobs;

use App\Models\Shop;
use App\Services\Ads\AdviceTranslator;
use App\Services\Ads\ShopAdvisor;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Translates the shop's latest marketing advice into a language it was not written in, in the background: the owner
 * opened it in that language (advice from before translations were kept, or a translation that failed earlier).
 */
class TranslateShopAdvice implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public int $timeout = 200;

    public int $tries = 1;

    public function __construct(public int $shopId, public string $locale) {}

    public function uniqueId(): string
    {
        return "{$this->shopId}:{$this->locale}";
    }

    public function handle(ShopAdvisor $advisor, AdviceTranslator $translator, CurrentShop $currentShop): void
    {
        $shop = Shop::query()->find($this->shopId);

        if ($shop === null) {
            return;
        }

        $currentShop->runAs($shop, function () use ($advisor, $translator): void {
            $advice = $advisor->latest();

            if ($advice !== null) {
                $translator->translate($advice, $this->locale);
            }
        });
    }
}
