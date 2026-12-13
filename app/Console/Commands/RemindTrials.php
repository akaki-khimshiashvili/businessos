<?php

namespace App\Console\Commands;

use App\Enums\ShopRole;
use App\Models\Shop;
use App\Notifications\TrialNotification;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

#[Signature('trials:remind')]
#[Description('Tell owners their free trial ends soon, and when it ended without a plan (each once)')]
class RemindTrials extends Command
{
    public function handle(): int
    {
        $remindBefore = (int) config('businessos.billing.trial.remind_days_before');
        $sent = 0;

        Shop::query()->whereNotNull('settings->trial')->each(function (Shop $shop) use ($remindBefore, &$sent): void {
            $trial = $shop->trial();

            // A shop that never had a real trial (its phone already had one) is told nothing: it saw that when it joined.
            if ($trial === null || ($trial['repeat'] ?? false)) {
                return;
            }

            $endsAt = $shop->trialEndsAt();
            $stage = match (true) {
                $shop->trialHasEnded() && ! ($trial['ended_notified'] ?? false) => 'ended',
                $shop->isOnTrial() && ! ($trial['reminded'] ?? false) && $endsAt->lessThanOrEqualTo(now()->addDays($remindBefore)) => 'ending',
                default => null,
            };

            if ($stage === null) {
                return;
            }

            // Buying a plan is the owner's: staff are not told.
            Notification::send($shop->recipients(ShopRole::Owner), new TrialNotification($shop->id, $stage, $endsAt->toIso8601String(), $shop->trialPlan()->value));

            $shop->update(['settings' => [...$shop->settings, 'trial' => [
                ...$trial,
                'reminded' => true,
                ...($stage === 'ended' ? ['ended_notified' => true] : []),
            ]]]);
            $sent++;
        });

        $this->components->info("Sent {$sent} trial reminder(s).");

        return self::SUCCESS;
    }
}
