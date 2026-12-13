<?php

namespace App\Jobs;

use App\Models\Shop;
use App\Services\Ads\GoalPlanner;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Has the AI tailor a shop's goal plan in the background; the plain plan is already on screen.
 */
class TailorGoalPlan implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public function __construct(public int $shopId, public string $locale) {}

    public function handle(GoalPlanner $planner, CurrentShop $currentShop): void
    {
        $shop = Shop::query()->find($this->shopId);

        if ($shop !== null) {
            $currentShop->runAs($shop, fn () => $planner->tailor($shop, CarbonImmutable::now(), $this->locale));
        }
    }
}
