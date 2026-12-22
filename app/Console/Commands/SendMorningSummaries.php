<?php

namespace App\Console\Commands;

use App\Enums\ShopRole;
use App\Models\Shop;
use App\Notifications\MorningSummaryNotification;
use App\Services\Reports\MorningSummary;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

#[Signature('shops:morning-summary {--hour= : Send to the shops whose local time is in this hour (0-23), instead of the hour each owner picked}')]
#[Description('Send each shop owner the morning summary: orders to confirm and send, chats waiting, stock and payments due')]
class SendMorningSummaries extends Command
{
    public function handle(CurrentShop $currentShop, MorningSummary $summaries): int
    {
        $sent = 0;
        $hour = $this->option('hour');

        Shop::query()->each(function (Shop $shop) use ($currentShop, $summaries, $hour, &$sent): void {
            // Run hourly: each shop is reached once a day, in the hour its owner picked, on its own clock.
            if (now()->setTimezone($shop->timezone())->hour !== (int) ($hour ?? $shop->morningSummaryHour())) {
                return;
            }

            // The summary is about orders, stock and payments, which a clinic or responder has none of. Or the owner turned it off.
            if (! $shop->isShop() || ! $shop->wantsMorningSummary()) {
                return;
            }

            $currentShop->runAs($shop, function () use ($shop, $summaries, &$sent): void {
                $summary = MorningSummary::only($summaries->for($shop), $shop->morningSummaryTopics());

                if (MorningSummary::isEmpty($summary)) {
                    return;
                }

                // Sales and payments are owner-only, like the Money screen.
                Notification::send($shop->recipients(ShopRole::Owner), new MorningSummaryNotification($shop->id, $shop->name, $summary));
                $sent++;
            });
        });

        $this->components->info("Sent {$sent} morning summar(ies).");

        return self::SUCCESS;
    }
}
