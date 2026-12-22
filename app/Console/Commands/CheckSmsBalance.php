<?php

namespace App\Console\Commands;

use App\Services\Health\Alerter;
use App\Services\Sms\AppointmentSms;
use App\Services\Sms\SmsProvider;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sms:check-balance')]
#[Description('Alert the operators (once a day) when the text message balance runs low')]
class CheckSmsBalance extends Command
{
    public function handle(SmsProvider $provider, Alerter $alerter, AppointmentSms $sms): int
    {
        if (! $sms->canSend()) {
            return self::SUCCESS;
        }

        $balance = $provider->balance();

        if ($balance === null) {
            return self::SUCCESS;
        }

        $low = (int) config('services.sms.low_balance');

        if ($balance < $low) {
            $alerter->raise('sms-low-balance', 'warning', "Text message balance is low: {$balance} left", "Top up UBill. The alert is sent when fewer than {$low} messages are left.", ['balance' => $balance], remindAfterMinutes: 1440);
        } else {
            $alerter->resolve('sms-low-balance');
        }

        $this->components->info("Balance: {$balance}");

        return self::SUCCESS;
    }
}
