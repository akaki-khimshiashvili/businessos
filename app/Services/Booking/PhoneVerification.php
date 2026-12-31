<?php

namespace App\Services\Booking;

use App\Enums\AppointmentStatus;
use App\Events\AppointmentUpdated;
use App\Exceptions\BookingRefused;
use App\Exceptions\VerificationRefused;
use App\Models\Appointment;
use App\Models\Scopes\VerifiedBookingScope;
use App\Models\Shop;
use App\Services\Sms\AppointmentSms;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Proves that the phone number on a website booking is the patient's. The booking is made as pending and holds its time
 * for a few minutes (businessos.booking.verification_minutes) while a six-digit code is texted to the number. The right
 * code makes it a real booking; without it the booking is cancelled and the time is free again.
 *
 * Everything runs as the clinic (CurrentShop). The code is kept only as a hash.
 */
class PhoneVerification
{
    public function __construct(
        private CurrentShop $currentShop,
        private ClinicNotifier $notifier,
        private AppointmentSms $sms,
        private AppointmentService $appointments,
        private PublicBooking $booking,
    ) {}

    /**
     * Minutes a booking waits for its code, and holds its time.
     */
    public static function minutes(): int
    {
        return max(1, (int) config('businessos.booking.verification_minutes'));
    }

    /**
     * A new code with its hash and the moment it stops counting.
     *
     * @return array{code: string, code_hash: string, expires_at: CarbonImmutable}
     */
    public static function newCode(): array
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        return ['code' => $code, 'code_hash' => Hash::make($code), 'expires_at' => CarbonImmutable::now()->addMinutes(self::minutes())];
    }

    /**
     * What the patient's page needs while the booking waits for its code; null once it does not.
     *
     * @return array{expiresAt: string, resendAt: string, resendsLeft: int, attemptsLeft: int, phoneEnd: string, minutes: int}|null
     */
    public function state(Appointment $appointment): ?array
    {
        if (! $appointment->isAwaitingVerification()) {
            return null;
        }

        return [
            'expiresAt' => $appointment->verification_expires_at->toIso8601String(),
            'resendAt' => ($appointment->verification_sent_at ?? now())->copy()->addSeconds((int) config('businessos.booking.verification_resend_seconds'))->toIso8601String(),
            'resendsLeft' => max(0, (int) config('businessos.booking.verification_max_resends') - $appointment->verification_resends),
            'attemptsLeft' => max(0, $this->maxAttempts() - $appointment->verification_attempts),
            'phoneEnd' => substr(preg_replace('/\D+/', '', (string) $appointment->patient_phone) ?? '', -3),
            'minutes' => self::minutes(),
        ];
    }

    /**
     * Checks the code. The right one makes the booking real: confirmed, or pending when the clinic confirms by hand, with
     * everything a new booking sets off. Only now is the person told of a limit on their visits, and the booking cancelled.
     *
     * @throws VerificationRefused
     */
    public function verify(Appointment $appointment, string $code): Appointment
    {
        $verifiedNow = false;
        $refusal = null;
        $limit = null;

        DB::transaction(function () use (&$appointment, $code, &$verifiedNow, &$refusal, &$limit): void {
            // In line with the clinic's other bookings, so two codes entered at once cannot both slip under a limit.
            try {
                $this->appointments->waitForTurn($this->currentShop->get());
            } catch (BookingRefused $busy) {
                throw new VerificationRefused($busy->reason, $busy->getMessage());
            }

            $appointment = Appointment::query()->withoutGlobalScope(VerifiedBookingScope::class)->lockForUpdate()->findOrFail($appointment->id);

            if ($appointment->phone_verified_at !== null && $appointment->status !== AppointmentStatus::Cancelled) {
                return;
            }

            $this->assertWaiting($appointment);

            if ($appointment->verification_code_hash === null || $appointment->verification_attempts >= $this->maxAttempts()) {
                throw new VerificationRefused('too_many_attempts', __('Too many wrong codes. Ask for a new code.'));
            }

            if (! Hash::check(trim($code), (string) $appointment->verification_code_hash)) {
                // Counted before refusing: a refusal thrown inside the transaction would undo the count.
                $appointment->increment('verification_attempts');
                $left = $this->maxAttempts() - $appointment->verification_attempts;
                $refusal = $left > 0
                    ? new VerificationRefused('wrong_code', __('This code is not right. Try again.'))
                    : new VerificationRefused('too_many_attempts', __('Too many wrong codes. Ask for a new code.'));

                return;
            }

            $rules = BookingRules::for($this->currentShop->get());
            $limit = $this->appointments->limitAfterCode($appointment, $rules);

            if ($limit !== null) {
                return;
            }

            $manual = $rules->confirmation === 'manual';
            $appointment->update([
                'status' => $manual ? AppointmentStatus::Pending : AppointmentStatus::Confirmed,
                'phone_verified_at' => now(),
                'verification_code_hash' => null,
                'verification_expires_at' => null,
                'verification_attempts' => 0,
            ]);
            $verifiedNow = true;
        });

        if ($refusal !== null) {
            throw $refusal;
        }

        // The number is theirs, but they already have the visits one person may have: the held time is free again.
        if ($limit !== null) {
            $refused = new BookingRefused($limit);
            $this->appointments->cancel($appointment, reason: $refused->getMessage());
            $this->booking->forgetCached($this->currentShop->get());
            $phone = $this->currentShop->get()->phone;

            throw new VerificationRefused($limit, $refused->getMessage().($phone !== null ? ' '.__('Call :phone.', ['phone' => $phone]) : ''));
        }

        if ($verifiedNow) {
            // The code text was the booking's text message, so no second "confirmed" text goes out.
            $this->notifier->booked($appointment, null, texted: false);
            AppointmentUpdated::dispatch($appointment->shop_id, $appointment->id);
            $this->booking->forgetCached($this->currentShop->get());
        }

        return $appointment;
    }

    /**
     * A new code, and the time held for another full window. At most twice, and no sooner than the configured wait.
     *
     * @throws VerificationRefused
     */
    public function resend(Appointment $appointment): Appointment
    {
        $new = self::newCode();
        $refused = null;

        DB::transaction(function () use (&$appointment, $new, &$refused): void {
            $appointment = Appointment::query()->withoutGlobalScope(VerifiedBookingScope::class)->lockForUpdate()->findOrFail($appointment->id);
            $this->assertWaiting($appointment);

            if ($appointment->verification_resends >= (int) config('businessos.booking.verification_max_resends')) {
                throw new VerificationRefused('too_many_resends', __('No more codes can be sent for this booking. Please book again.'));
            }

            $wait = (int) config('businessos.booking.verification_resend_seconds') - (int) ($appointment->verification_sent_at?->diffInSeconds(now(), true) ?? PHP_INT_MAX);

            if ($wait > 0) {
                throw new VerificationRefused('cooldown', __('Please wait :seconds seconds before asking for a new code.', ['seconds' => $wait]), $wait);
            }

            $phone = (string) $appointment->patient_phone;

            // Over a limit: nothing changes, and the code already sent keeps counting.
            if ($this->sms->canVerifyByText($phone) && ($refused = $this->sms->takeVerification($phone)) !== null) {
                return;
            }

            $appointment->update([
                'verification_code_hash' => $new['code_hash'],
                'verification_expires_at' => $new['expires_at'],
                'verification_sent_at' => now(),
                'verification_attempts' => 0,
                'verification_resends' => $appointment->verification_resends + 1,
            ]);
        });

        if ($refused !== null) {
            throw new VerificationRefused($refused, (new BookingRefused($refused))->getMessage());
        }

        $this->sms->verification($appointment, $new['code']);

        return $appointment;
    }

    /**
     * Cancels every unverified booking past its window, in every clinic. Returns how many.
     */
    public function expireStale(): int
    {
        $count = 0;
        $stale = Appointment::withoutGlobalScopes()
            ->where('status', AppointmentStatus::Pending)
            ->whereNull('phone_verified_at')
            ->whereNotNull('verification_expires_at')
            ->where('verification_expires_at', '<=', now())
            ->get();

        foreach ($stale->groupBy('shop_id') as $shopId => $visits) {
            $shop = Shop::query()->find($shopId);

            if ($shop === null) {
                continue;
            }

            $this->currentShop->runAs($shop, function () use ($visits, $shop, &$count): void {
                foreach ($visits as $visit) {
                    try {
                        $this->appointments->cancel($visit, reason: __('Cancelled: phone number not verified'));
                        $count++;
                    } catch (\Throwable $exception) {
                        report($exception);
                    }
                }

                $this->booking->forgetCached($shop);
            });
        }

        return $count;
    }

    /**
     * @throws VerificationRefused
     */
    private function assertWaiting(Appointment $appointment): void
    {
        if ($appointment->status === AppointmentStatus::Cancelled || $appointment->verificationHasExpired()) {
            throw new VerificationRefused('expired', __('This booking was not verified in time and is cancelled. Please book again.'));
        }

        if (! $appointment->isAwaitingVerification()) {
            throw new VerificationRefused('not_waiting', __('This booking does not need a code.'));
        }
    }

    private function maxAttempts(): int
    {
        return (int) config('businessos.booking.verification_max_attempts');
    }
}
