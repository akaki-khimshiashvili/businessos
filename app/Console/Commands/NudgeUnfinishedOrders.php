<?php

namespace App\Console\Commands;

use App\Models\Shop;
use App\Services\Chat\UnfinishedOrderNudger;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('chats:nudge')]
#[Description('Remind buyers who started an order with the AI assistant and went quiet (once per request, within 24 hours)')]
class NudgeUnfinishedOrders extends Command
{
    public function handle(CurrentShop $currentShop, UnfinishedOrderNudger $nudger): int
    {
        $sent = 0;

        Shop::query()->each(function (Shop $shop) use ($currentShop, $nudger, &$sent): void {
            $currentShop->runAs($shop, function () use ($shop, $nudger, &$sent): void {
                $sent += $nudger->nudge($shop);
            });
        });

        $this->components->info("Sent {$sent} order reminder(s).");

        return self::SUCCESS;
    }
}
