<?php

namespace App\Console\Commands;

use App\Enums\ShopRole;
use App\Models\RecurringExpense;
use App\Models\Shop;
use App\Notifications\ExpenseDueNotification;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

#[Signature('expenses:notify-due')]
#[Description('Remind shop owners about recurring payments that are due today or overdue (each payment once)')]
class NotifyDueExpenses extends Command
{
    public function handle(CurrentShop $currentShop): int
    {
        $today = CarbonImmutable::today();
        $sent = 0;

        Shop::query()->each(function (Shop $shop) use ($currentShop, $today, &$sent): void {
            $currentShop->runAs($shop, function () use ($shop, $today, &$sent): void {
                $due = RecurringExpense::query()
                    ->where('is_active', true)
                    ->whereDate('next_due_on', '<=', $today)
                    ->where(fn ($query) => $query->whereNull('ends_on')->orWhereColumn('next_due_on', '<=', 'ends_on'))
                    ->where(fn ($query) => $query->whereNull('due_notified_on')->orWhereColumn('due_notified_on', '!=', 'next_due_on'))
                    ->get();

                if ($due->isEmpty()) {
                    return;
                }

                // Money is owner-only: staff never see expenses.
                $owners = $shop->recipients(ShopRole::Owner);

                foreach ($due as $expense) {
                    Notification::send($owners, new ExpenseDueNotification($expense));
                    $expense->forceFill(['due_notified_on' => $expense->next_due_on])->save();
                    $sent++;
                }
            });
        });

        $this->components->info("Sent {$sent} payment reminder(s).");

        return self::SUCCESS;
    }
}
