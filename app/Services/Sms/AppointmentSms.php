<?php

namespace App\Services\Sms;

use App\Enums\AppointmentStatus;
use App\Enums\ShopRole;
use App\Jobs\SendSmsMessage;
use App\Models\Appointment;
use App\Models\Shop;
use App\Models\SmsMessage;
use App\Models\SmsUsage;
use App\Notifications\AppointmentNotification;
use App\Services\Health\Alerter;
use App\Support\AtomicLimit;
use App\Support\BookingRules;
use App\Support\Daytime;
use App\Support\SmsNumber;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Decides whether a client gets a text message about their booking, and queues it. Nothing is sent from here: a row in
 * sms_messages is made first (so the limits count it and a visit never gets the same message twice), then the job sends it.
 *
 * It only ever acts for the shop it is run in (CurrentShop).
 */
class AppointmentSms
{
    /** What a client is told about, by what ClinicNotifier::patientTold says happened. */
    private const KINDS = ['confirmed' => 'confirmed', 'moved' => 'moved', 'cancelled' => 'cancelled'];

    /** Statuses that spend the shop's allowance and the day's total. */
    private const SPENDING = ['queued', 'sending', 'sent'];

    /** Booking codes one phone number is sent in 24 hours, by all shops together. */
    public const CODES_PER_PHONE_PER_DAY = 5;

    public function __construct(private CurrentShop $currentShop, private AppointmentSmsText $texts, private Alerter $alerter) {}

    /**
     * A booking changed in a way the client should hear (see ClinicNotifier::patientTold). Never fails the booking.
     */
    public function told(Appointment $appointment, string $event): ?SmsMessage
    {
        $kind = self::KINDS[$event] ?? null;

        if ($kind === null) {
            return null;
        }

        try {
            return $this->queue($appointment, $kind);
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * Whether a booking on the website can be verified by a text message: the platform has a working SMS provider and
     * the number is a Georgian mobile. Not up to the shop: the code is a platform-level anti-spam text, so the shop's own
     * SMS switch and daytime rules do not apply (its monthly messages do, see takeVerification). When this is false the booking is made at once.
     */
    public function canVerifyByText(?string $phone): bool
    {
        return $this->canSend() && SmsNumber::forGeorgia($phone) !== null;
    }

    /**
     * Takes one booking code out of the limits (the shop's month, per number, per shop, per day and per month), before the code is
     * made or sent. Null when it may be sent, else why not (a BookingRefused / VerificationRefused reason).
     */
    public function takeVerification(string $phone): ?string
    {
        if ($this->monthlyCapReached()) {
            return 'code_unavailable';
        }

        // The codes come out of the shop's own messages, so what one business can cost is known.
        $shop = $this->currentShop->get();

        if ($shop !== null && $this->usedThisMonth($shop) >= $shop->plan()->smsPerMonth()) {
            $this->tellOwnerOnce($shop);

            return 'code_unavailable';
        }

        if (! AtomicLimit::take($this->phoneLimit($phone), self::CODES_PER_PHONE_PER_DAY, 86400)) {
            return 'code_limit';
        }

        // One shop's share: abuse of its booking page cannot use up the codes of every other shop.
        $perShop = $this->shopLimit();

        if ($perShop !== null && ! AtomicLimit::take(...$perShop)) {
            AtomicLimit::giveBack($this->phoneLimit($phone), self::CODES_PER_PHONE_PER_DAY, 86400);
            $this->alerter->raise($perShop[0], 'warning', 'One shop used its daily share of booking codes', 'Its online bookings that need a code are refused until it resets. Raise SMS_MAX_VERIFICATIONS_PER_SHOP_PER_DAY if this is real traffic, and look for abuse of its booking page if it is not.', ['shop' => $this->currentShop->id(), 'limit' => $perShop[1]], remindAfterMinutes: 1440);

            return 'code_unavailable';
        }

        $max = (int) config('services.sms.max_verifications_per_day');

        if (! AtomicLimit::take('sms-verify-day', $max, 86400)) {
            AtomicLimit::giveBack($this->phoneLimit($phone), self::CODES_PER_PHONE_PER_DAY, 86400);

            if ($perShop !== null) {
                AtomicLimit::giveBack(...$perShop);
            }

            $this->alerter->raise('sms-verification-cap', 'error', 'The daily limit of booking codes was reached', 'Online bookings that need a code are refused until it resets. Raise SMS_MAX_VERIFICATIONS_PER_DAY if this is real traffic, and look for abuse of the booking pages if it is not.', ['limit' => $max], remindAfterMinutes: 1440);

            return 'code_unavailable';
        }

        return null;
    }

    /**
     * Gives back a code taken from the limits that was never sent (the booking was not made).
     */
    public function returnVerification(string $phone): void
    {
        AtomicLimit::giveBack($this->phoneLimit($phone), self::CODES_PER_PHONE_PER_DAY, 86400);
        AtomicLimit::giveBack('sms-verify-day', (int) config('services.sms.max_verifications_per_day'), 86400);

        if (($perShop = $this->shopLimit()) !== null) {
            AtomicLimit::giveBack(...$perShop);
        }
    }

    /**
     * Texts the booking's verification code right away. Recorded and counted against the shop's monthly messages like any
     * text message (see takeVerification), but not held back by the shop's settings. Never fails the booking.
     */
    public function verification(Appointment $appointment, string $code): ?SmsMessage
    {
        try {
            $shop = $this->currentShop->get();
            $number = SmsNumber::forGeorgia($appointment->patient_phone);
            $text = $this->texts->verification($appointment, $shop, $code);
            $row = [
                'shop_id' => $shop->id,
                'appointment_id' => $appointment->id,
                'kind' => 'verification',
                'phone' => $number !== null ? (string) $number : null,
                'text' => $text,
                'length' => Segments::length($text),
                'segments' => Segments::count($text),
            ];

            if ($number === null || ! $this->canSend()) {
                return $this->store([...$row, 'text' => null, 'status' => $number === null ? 'skipped_number' : 'skipped_disabled', 'error' => null]);
            }

            $message = $this->store([...$row, 'status' => 'queued']);

            if ($message !== null) {
                SmsUsage::adjust($shop->id, SmsUsage::monthOf($shop, $message->created_at), $message->segments, 1);
                SendSmsMessage::dispatch($message->id);
            }

            return $message;
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * Whether the shop's owner switched text messages on and the shop can have them at all.
     */
    public function isOnFor(Shop $shop): bool
    {
        return $shop->hasBookings() && $shop->isGeorgian() && BookingRules::for($shop)->smsEnabled;
    }

    /**
     * Whether the app may send at all right now: SMS_ENABLED, and a driver that is ready to use.
     */
    public function canSend(): bool
    {
        if (! config('services.sms.enabled')) {
            return false;
        }

        return match (config('services.sms.driver')) {
            'ubill' => app(UbillSmsProvider::class)->isConfigured(),
            default => true,
        };
    }

    /**
     * Segments the shop has spent this calendar month (on its own clock), from the counters, which outlive the messages.
     */
    public function usedThisMonth(Shop $shop): int
    {
        return SmsUsage::segmentsFor($shop->id, SmsUsage::monthOf($shop, CarbonImmutable::now()));
    }

    /**
     * Messages (all shops) made this calendar month, on the app's business clock.
     */
    public function sentThisMonth(): int
    {
        return SmsUsage::messagesIn(CarbonImmutable::now('Asia/Tbilisi')->format('Y-m'));
    }

    /**
     * Whether all shops together have used this month's messages (SMS_MAX_PER_MONTH); the operators are told when so.
     */
    private function monthlyCapReached(): bool
    {
        $limit = (int) config('services.sms.max_per_month');

        if ($limit <= 0 || $this->sentThisMonth() < $limit) {
            return false;
        }

        $this->alerter->raise('sms-monthly-cap', 'error', 'The monthly text message limit was reached', 'No more SMS go out this month. Raise SMS_MAX_PER_MONTH (and buy more credit) if this is real traffic, and look for a loop if it is not.', ['limit' => $limit], remindAfterMinutes: 1440);

        return true;
    }

    /**
     * @return array{0: string, 1: int, 2: int}|null The current shop's daily limit of codes (key, max, seconds)
     */
    private function shopLimit(): ?array
    {
        $shop = $this->currentShop->get();

        return $shop === null ? null : ["sms-verify-shop:{$shop->id}", (int) config('services.sms.max_verifications_per_shop_per_day'), 86400];
    }

    private function phoneLimit(string $phone): string
    {
        return 'sms-verify-phone:'.(SmsNumber::forGeorgia($phone) ?? $phone);
    }

    private function queue(Appointment $appointment, string $kind): ?SmsMessage
    {
        $shop = $this->currentShop->get();

        if ($shop === null || ! $this->isOnFor($shop) || $appointment->shop_id !== $shop->id) {
            return null;
        }

        $once = $kind === 'confirmed';

        if ($once && SmsMessage::query()->where('appointment_id', $appointment->id)->where('kind', $kind)->exists()) {
            return null;
        }

        $number = SmsNumber::forGeorgia($appointment->patient_phone);
        $text = $this->texts->for($appointment, $shop, $kind);
        $row = [
            'shop_id' => $shop->id,
            'appointment_id' => $appointment->id,
            'kind' => $kind,
            'phone' => $number !== null ? (string) $number : null,
            'text' => null,
            'length' => Segments::length($text),
            'segments' => Segments::count($text),
        ];

        $skipped = match (true) {
            $number === null => ['skipped_number', null],
            ! $this->canSend() => ['skipped_disabled', null],
            default => null,
        };

        if ($skipped !== null) {
            return $this->store([...$row, 'status' => $skipped[0], 'error' => $skipped[1]]);
        }

        // One at a time per shop, so two bookings made together cannot both slip under the limit.
        return Cache::lock("sms-queue:{$shop->id}", 10)->block(5, function () use ($shop, $appointment, $row, $kind, $text): ?SmsMessage {
            $limit = $shop->plan()->smsPerMonth();

            if ($this->usedThisMonth($shop) + $row['segments'] > $limit) {
                $this->tellOwnerOnce($shop);

                return $this->store([...$row, 'status' => 'skipped_cap', 'error' => 'Monthly limit of '.$limit.' reached']);
            }

            if ($this->monthlyCapReached()) {
                return $this->store([...$row, 'status' => 'skipped_cap', 'error' => 'Monthly limit reached']);
            }

            // The text is kept only until the message has gone out; the job writes it again from the booking.
            $message = $this->store([...$row, 'text' => $text, 'status' => 'queued']);

            if ($message !== null) {
                SmsUsage::adjust($shop->id, SmsUsage::monthOf($shop, $message->created_at), $message->segments, 1);
            }

            if ($message !== null) {
                $this->dispatch($message, $appointment, $shop, $kind);
            }

            return $message;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function store(array $attributes): ?SmsMessage
    {
        try {
            return DB::transaction(fn (): SmsMessage => SmsMessage::query()->create($attributes));
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * Sent at once for what the client waits for, or is about to need; the rest only in the daytime.
     */
    private function dispatch(SmsMessage $message, Appointment $appointment, Shop $shop, string $kind): void
    {
        // The confirmation is what the client waits for: always at once. A move or cancellation waits for the morning.
        $soon = $appointment->starts_at->lessThanOrEqualTo(now()->addHours(3));

        if ($kind === 'confirmed' || $soon || Daytime::contains(now(), $shop)) {
            SendSmsMessage::dispatch($message->id);

            return;
        }

        SendSmsMessage::dispatch($message->id)->delay($this->nextMorning($shop));
    }

    private function nextMorning(Shop $shop): CarbonImmutable
    {
        $local = CarbonImmutable::now($shop->timezone());
        $morning = $local->setTime(Daytime::startsAt(), 0);

        return ($local->lessThan($morning) ? $morning : $morning->addDay())->setTimezone((string) config('app.timezone'));
    }

    /**
     * The owner hears once a month that the allowance is used up.
     */
    private function tellOwnerOnce(Shop $shop): void
    {
        $month = CarbonImmutable::now($shop->timezone())->format('Y-m');

        if (! Cache::add("sms-limit-notice:{$shop->id}:{$month}", true, now()->addDays(40))) {
            return;
        }

        Notification::send($shop->recipients(ShopRole::Owner), new AppointmentNotification($shop->id, ['event' => 'sms_limit', 'count' => $shop->plan()->smsPerMonth()]));
    }

    /**
     * Whether a visit may still get this message when the job runs (it may have been cancelled or moved meanwhile).
     */
    public static function stillWanted(Appointment $appointment, string $kind): bool
    {
        return match ($kind) {
            'confirmed' => $appointment->status === AppointmentStatus::Confirmed && $appointment->ends_at->isFuture(),
            'moved' => $appointment->status !== AppointmentStatus::Cancelled && $appointment->ends_at->isFuture(),
            'cancelled' => $appointment->status === AppointmentStatus::Cancelled,
            'verification' => $appointment->isAwaitingVerification() && ! $appointment->verificationHasExpired(),
            default => true,
        };
    }
}
