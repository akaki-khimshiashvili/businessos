<?php

namespace App\Console\Commands;

use App\Models\SmsMessage;
use App\Models\SmsUsage;
use App\Services\Sms\SmsProvider;
use App\Services\Sms\UbillSmsProvider;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sms:status')]
#[Description('Show how text messages are set up: driver, brand, balance and this month\'s use')]
class SmsStatus extends Command
{
    public function handle(SmsProvider $provider): int
    {
        $driver = (string) config('services.sms.driver');
        $this->components->twoColumnDetail('Sending switched on (SMS_ENABLED)', config('services.sms.enabled') ? 'yes' : 'no');
        $this->components->twoColumnDetail('Driver', $driver);
        $this->components->twoColumnDetail('Monthly limit (all shops)', (config('services.sms.max_per_month') > 0 ? (string) config('services.sms.max_per_month') : 'none'));

        if ($provider instanceof UbillSmsProvider) {
            $this->components->twoColumnDetail('API key set', filled(config('services.sms.ubill.key')) ? 'yes' : 'no');
            $this->components->twoColumnDetail('Brand id', (string) (config('services.sms.ubill.brand_id') ?: 'not set'));

            if (! $provider->isConfigured()) {
                $this->components->warn('UBILL_API_KEY and UBILL_BRAND_ID must both be set.');
            } else {
                $balance = $provider->balance();
                $this->components->twoColumnDetail('Balance (messages)', $balance === null ? 'could not be read' : (string) $balance);
                $brands = $provider->brands();

                if ($brands === null) {
                    $this->components->twoColumnDetail('Brand names', 'could not be read');
                }

                foreach ($brands ?? [] as $brand) {
                    $this->components->twoColumnDetail("Brand {$brand['id']}: {$brand['name']}", $brand['authorized'] ? 'approved' : 'NOT approved');
                }
            }
        }

        $month = SmsMessage::withoutGlobalScopes()->where('created_at', '>=', now()->startOfMonth());
        $this->components->twoColumnDetail('Messages this month', (string) SmsUsage::messagesIn(CarbonImmutable::now('Asia/Tbilisi')->format('Y-m')));
        $this->components->twoColumnDetail('Failed this month', (string) (clone $month)->where('status', 'failed')->count());

        return self::SUCCESS;
    }
}
