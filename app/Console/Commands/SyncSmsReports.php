<?php

namespace App\Console\Commands;

use App\Models\SmsMessage;
use App\Services\Sms\SmsProvider;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('sms:sync-reports')]
#[Description('Ask the provider what became of messages sent in the last two days (100 at most per run)')]
class SyncSmsReports extends Command
{
    public function handle(SmsProvider $provider): int
    {
        $checked = 0;

        SmsMessage::withoutGlobalScopes()
            ->where('status', 'sent')
            ->whereNotNull('provider_id')
            ->whereBetween('sent_at', [now()->subDays(2), now()->subMinutes(2)])
            ->where(fn ($query) => $query->whereNull('delivered_status')->orWhereNotIn('delivered_status', SmsMessage::FINAL_WORDS))
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->each(function (SmsMessage $message) use ($provider, &$checked): void {
                $status = $provider->report((string) $message->provider_id);
                $checked++;

                if ($status !== null) {
                    $message->update(['delivered_status' => Str::limit($status, 60, '')]);
                }
            });

        $this->components->info("Checked {$checked} message(s).");

        return self::SUCCESS;
    }
}
