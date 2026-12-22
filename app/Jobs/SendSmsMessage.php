<?php

namespace App\Jobs;

use App\Models\Appointment;
use App\Models\Scopes\VerifiedBookingScope;
use App\Models\Shop;
use App\Models\SmsMessage;
use App\Models\SmsUsage;
use App\Services\Sms\AppointmentSms;
use App\Services\Sms\AppointmentSmsText;
use App\Services\Sms\Segments;
use App\Services\Sms\SmsProvider;
use App\Services\Sms\SmsResult;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Sends one queued text message. It is tried once: after the provider has been asked, a repeat could send it twice, so a
 * problem is written on the message and never retried.
 */
class SendSmsMessage implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function __construct(public int $smsMessageId) {}

    public function uniqueId(): string
    {
        return (string) $this->smsMessageId;
    }

    public function handle(SmsProvider $provider, CurrentShop $currentShop, AppointmentSmsText $texts): void
    {
        $message = SmsMessage::withoutGlobalScopes()->find($this->smsMessageId);
        $shop = $message !== null ? Shop::query()->find($message->shop_id) : null;

        if ($message === null || $shop === null || $message->phone === null) {
            return;
        }

        // Whoever gets the row first sends it; a second run finds it taken.
        if (SmsMessage::withoutGlobalScopes()->whereKey($message->id)->where('status', 'queued')->update(['status' => 'sending']) !== 1) {
            return;
        }

        $currentShop->runAs($shop, function () use ($message, $provider, $texts, $shop): void {
            $month = SmsUsage::monthOf($shop, $message->created_at);
            // The verification code is a platform text: its words were made with the code (which is not kept), and it never touches the shop's usage.
            $counted = $message->kind !== 'verification';
            $appointment = $message->appointment_id !== null ? Appointment::query()->withoutGlobalScope(VerifiedBookingScope::class)->find($message->appointment_id) : null;

            if ($appointment === null || ! AppointmentSms::stillWanted($appointment, $message->kind)) {
                $message->update(['status' => 'skipped_stale', 'text' => null]);

                if ($counted) {
                    SmsUsage::adjust($shop->id, $month, -$message->segments, -1);
                }

                return;
            }

            $text = $counted ? $texts->for($appointment, $shop, $message->kind) : (string) $message->text;
            $segments = Segments::count($text);

            if ($counted) {
                SmsUsage::adjust($shop->id, $month, $segments - $message->segments, 0);
                $message->update(['length' => Segments::length($text), 'segments' => $segments]);
            }

            try {
                $result = $provider->send($message->phone, $text);
            } catch (\Throwable $exception) {
                report($exception);
                $result = SmsResult::failed('The provider could not be reached.');
            }

            // The text is not kept once it has gone out (or failed): the row keeps the kind, size and status only.
            $message->update($result->accepted
                ? ['status' => 'sent', 'text' => null, 'provider_id' => $result->providerId !== null ? Str::limit($result->providerId, 80, '') : null, 'sent_at' => now()]
                : ['status' => 'failed', 'text' => null, 'error' => Str::limit((string) $result->error, 240, '')]);

            if (! $result->accepted && $counted) {
                SmsUsage::adjust($shop->id, $month, -$message->segments, -1);
            }
        });
    }
}
