<?php

namespace App\Services\Booking;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\BookingAudience;
use App\Events\AppointmentUpdated;
use App\Exceptions\BookingRefused;
use App\Models\Appointment;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Doctor;
use App\Models\Scopes\VerifiedBookingScope;
use App\Models\Service;
use App\Models\Shop;
use App\Models\User;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Every change to appointments goes through here. Writes happen in a transaction holding a lock on the doctor, and
 * availability is checked again under that lock: two people can never take the same time.
 */
class AppointmentService
{
    /** The first key of the clinic's turn lock (the second is the shop). */
    private const TURN_LOCK = 7301;

    public function __construct(private CurrentShop $currentShop, private SlotFinder $slots, private ClinicNotifier $notifier, private BookingChatKeeper $bookingChats) {}

    /**
     * Books a visit. Without a doctor, one is chosen by the clinic's assignment rule.
     *
     * @param  array{doctor_id?: int|null, service_id?: int|null, starts_at: CarbonImmutable, duration_minutes?: int|null, patient_name: string, patient_phone?: string|null, customer_id?: int|null, note?: string|null, chat_conversation_id?: int|null, patient_email?: string|null, patient_locale?: string|null, public_token_hash?: string|null, idempotency_key?: string|null, companion?: bool, verification?: array{code_hash: string, expires_at: CarbonImmutable}}  $data
     *
     * @throws BookingRefused
     */
    public function book(
        array $data,
        BookingAudience $audience = BookingAudience::Staff,
        AppointmentSource $source = AppointmentSource::Staff,
        ?User $actor = null,
        bool $force = false,
    ): Appointment {
        $force = $force && $audience === BookingAudience::Staff;
        $shop = $this->shop();
        $start = $data['starts_at']->setTimezone((string) config('app.timezone'))->startOfMinute();

        $created = true;
        $verification = $audience === BookingAudience::Patient ? ($data['verification'] ?? null) : null;

        $appointment = DB::transaction(function () use ($data, $audience, $source, $actor, $force, $shop, $start, $verification, &$created): Appointment {
            $this->waitForTurn($shop);

            // A request sent twice (a double tap, a retry) waits behind the first and then gets that visit, not a "taken" refusal.
            if (($data['idempotency_key'] ?? null) !== null && ($earlier = Appointment::query()->withoutGlobalScope(VerifiedBookingScope::class)->where('idempotency_key', $data['idempotency_key'])->first()) !== null) {
                $created = false;

                return $earlier;
            }

            $service = ($data['service_id'] ?? null) !== null ? Service::query()->findOrFail($data['service_id']) : null;
            $doctorId = $data['doctor_id'] ?? null;

            if ($audience === BookingAudience::Patient && $service === null) {
                throw new BookingRefused('service_required');
            }

            $this->lockDoctors($doctorId !== null ? [$doctorId] : null);
            $date = ClinicTime::date($shop, $start);
            $schedule = ClinicSchedule::load($shop, $date, $date);

            // The booking page only ever offers (and assigns) the doctors it shows.
            if ($source === AppointmentSource::Online) {
                $schedule = $schedule->onlyDoctors(fn (Doctor $one): bool => $one->isPublic());
            }

            $doctor = match (true) {
                $doctorId !== null => $schedule->doctor($doctorId),
                $service !== null => $this->slots->assign($schedule, $service, $start, $audience),
                default => null,
            };

            if ($doctor === null) {
                throw new BookingRefused('no_doctor');
            }

            $minutes = (int) ($data['duration_minutes'] ?? ($service !== null ? $doctor->durationFor($service) : 30));
            $problem = $this->slots->problem($schedule, $doctor, $service, $start, $minutes, $audience);
            $this->refuseUnless($problem, $force);

            // Patients are only ever given offered times, so no unusable gaps appear.
            if ($audience === BookingAudience::Patient && $service !== null
                && ! collect($this->slots->slots($schedule, $service, $doctor, $date, $audience))->contains(fn (Slot $slot): bool => $slot->start->equalTo($start))) {
                throw new BookingRefused('not_a_slot');
            }

            $end = $start->addMinutes($minutes);
            $phone = $data['patient_phone'] ?? null;
            $customer = $this->customerFor($data, $phone);

            // A booking that waits for a code hears about the person's other visits only after the code (limitAfterCode):
            // before it, anyone could type a number and learn whether its owner is a patient here.
            $unproven = $verification !== null;

            if (! $force && ! $unproven && $this->patientIsBusy($customer?->id, $phone, $start, $end, sameName: ($data['companion'] ?? false) === true ? (string) $data['patient_name'] : null)) {
                throw new BookingRefused('patient_busy');
            }

            if ($audience === BookingAudience::Patient && ! $unproven
                && ($this->patientQuery($customer?->id, $phone, true)?->where('starts_at', '>', now())->whereIn('status', AppointmentStatus::upcoming())->holdingTime()->count() ?? 0) >= $schedule->rules->maxUpcoming) {
                throw new BookingRefused('too_many');
            }

            // Whether the team has to confirm it: the business confirms by hand, or the number could not be checked.
            $byHand = $audience === BookingAudience::Patient && ($schedule->rules->confirmation === 'manual' || ($data['needs_confirmation'] ?? false) === true);

            // A clinic that confirms by hand is not flooded: one visit waiting for an answer per patient.
            if ($source === AppointmentSource::Online && $byHand && ! $unproven
                && ($this->patientQuery($customer?->id, $phone, true)?->where('starts_at', '>', now())->where('status', AppointmentStatus::Pending)->holdingTime()->exists() ?? false)) {
                throw new BookingRefused('pending_exists');
            }

            return Appointment::create([
                'doctor_id' => $doctor->id,
                'service_id' => $service?->id,
                'service_name' => $service?->name,
                'price' => $service !== null ? $doctor->priceFor($service) : null,
                'customer_id' => $customer?->id,
                'patient_name' => $data['patient_name'],
                'patient_phone' => $phone,
                'patient_email' => $data['patient_email'] ?? null,
                'patient_locale' => $data['patient_locale'] ?? null,
                'public_token_hash' => $data['public_token_hash'] ?? null,
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'starts_at' => $start,
                'ends_at' => $end,
                // Waiting for the code texted to the patient: held as pending, and nobody is told until it is entered.
                'status' => $verification !== null || $byHand ? AppointmentStatus::Pending : AppointmentStatus::Confirmed,
                'verification_code_hash' => $verification['code_hash'] ?? null,
                'verification_expires_at' => $verification['expires_at'] ?? null,
                'verification_sent_at' => $verification !== null ? now() : null,
                'source' => $source,
                'chat_conversation_id' => $data['chat_conversation_id'] ?? null,
                'note' => $data['note'] ?? null,
                'is_forced' => $problem === 'outside_hours',
                'created_by' => $actor?->id,
            ]);
        });

        if (! $created) {
            return $appointment;
        }

        // A booking waiting for its code is invisible to the venue: nobody is told, nothing is pushed.
        if (! $appointment->isAwaitingVerification()) {
            $this->bookingChats->keep($appointment);
            $this->notifier->booked($appointment, $actor);
            AppointmentUpdated::dispatch($appointment->shop_id, $appointment->id);
        }

        return $appointment;
    }

    /**
     * Why a website booking whose code was just entered still cannot be made (the reason of a BookingRefused), going by the
     * person's other real visits; null when it can. Bookings still waiting for a code do not count: anyone can start those.
     */
    public function limitAfterCode(Appointment $appointment, BookingRules $rules): ?string
    {
        $phone = $appointment->patient_phone;
        $others = fn (): ?Builder => $this->patientQuery($appointment->customer_id, $phone)?->whereKeyNot($appointment->id)->where('starts_at', '>', now());

        return match (true) {
            $this->patientIsBusy($appointment->customer_id, $phone, $appointment->starts_at->toImmutable(), $appointment->ends_at->toImmutable(), $appointment->id, withHeld: false) => 'patient_busy',
            ($others()?->whereIn('status', AppointmentStatus::upcoming())->count() ?? 0) >= $rules->maxUpcoming => 'too_many',
            $rules->confirmation === 'manual' && ($others()?->where('status', AppointmentStatus::Pending)->exists() ?? false) => 'pending_exists',
            default => null,
        };
    }

    /**
     * Moves a visit to another time or doctor, or changes its details. Only what is given changes.
     *
     * @param  array{doctor_id?: int, starts_at?: CarbonImmutable, duration_minutes?: int|null, service_id?: int|null, patient_name?: string, patient_phone?: string|null, note?: string|null}  $changes
     *
     * @throws BookingRefused
     */
    public function move(Appointment $appointment, array $changes, BookingAudience $audience = BookingAudience::Staff, ?User $actor = null, bool $force = false): Appointment
    {
        $force = $force && $audience === BookingAudience::Staff;
        $shop = $this->shop();
        $oldDoctorId = $appointment->doctor_id;
        $oldStart = CarbonImmutable::instance($appointment->starts_at);

        DB::transaction(function () use (&$appointment, $changes, $audience, $force, $shop): void {
            $this->waitForTurn($shop);
            $newDoctorId = (int) ($changes['doctor_id'] ?? $appointment->doctor_id);
            $this->lockDoctors([$appointment->doctor_id, $newDoctorId]);
            $appointment = Appointment::query()->lockForUpdate()->findOrFail($appointment->id);

            $start = isset($changes['starts_at'])
                ? $changes['starts_at']->setTimezone((string) config('app.timezone'))->startOfMinute()
                : CarbonImmutable::instance($appointment->starts_at);
            $serviceId = array_key_exists('service_id', $changes) ? $changes['service_id'] : $appointment->service_id;
            $doctorChanged = $newDoctorId !== $appointment->doctor_id;
            $serviceChanged = $serviceId !== $appointment->service_id;
            $service = $serviceId !== null ? Service::query()->findOrFail($serviceId) : null;
            $date = ClinicTime::date($shop, $start);
            $schedule = ClinicSchedule::load($shop, $date, $date);
            $doctor = $schedule->doctor($newDoctorId) ?? throw new BookingRefused('no_doctor');

            $minutes = (int) ($changes['duration_minutes']
                ?? (($doctorChanged || $serviceChanged) && $service !== null ? $doctor->durationFor($service) : $appointment->durationMinutes()));
            $end = $start->addMinutes($minutes);

            if ($doctorChanged || $serviceChanged || ! $start->equalTo($appointment->starts_at) || $minutes !== $appointment->durationMinutes()) {
                if (! in_array($appointment->status, [...AppointmentStatus::upcoming(), AppointmentStatus::Arrived], true)) {
                    throw new BookingRefused('not_movable');
                }

                if ($audience === BookingAudience::Patient) {
                    $this->assertNotTooLate($appointment, $schedule->rules);
                }

                $problem = $this->slots->problem($schedule, $doctor, $service, $start, $minutes, $audience, $appointment->id);
                $this->refuseUnless($problem, $force);

                // Patients, like when booking, are only given offered times (its own old time counts as free).
                if ($audience === BookingAudience::Patient && $service !== null && ($doctorChanged || $serviceChanged || ! $start->equalTo($appointment->starts_at))) {
                    $schedule->forget($appointment->id);

                    if (! collect($this->slots->slots($schedule, $service, $doctor, $date, $audience))->contains(fn (Slot $slot): bool => $slot->start->equalTo($start))) {
                        throw new BookingRefused('not_a_slot');
                    }
                }

                if (! $force && $this->patientIsBusy($appointment->customer_id, $appointment->patient_phone, $start, $end, $appointment->id)) {
                    throw new BookingRefused('patient_busy');
                }

                $original = $appointment->original_doctor_id ?? ($doctorChanged ? $appointment->doctor_id : null);

                $appointment->fill([
                    'doctor_id' => $doctor->id,
                    'original_doctor_id' => $original === $doctor->id ? null : $original,
                    'starts_at' => $start,
                    'ends_at' => $end,
                    'attention' => null,
                    'is_forced' => $problem === 'outside_hours',
                ]);
            }

            if ($serviceChanged) {
                $appointment->fill(['service_id' => $service?->id, 'service_name' => $service?->name, 'price' => $service !== null ? $doctor->priceFor($service) : null]);
            }

            $appointment->fill(array_intersect_key($changes, array_flip(['patient_name', 'patient_phone', 'note'])))->save();
        });

        $this->notifier->moved($appointment, $oldDoctorId, $oldStart, $actor);

        if ($audience === BookingAudience::Staff && ($oldDoctorId !== $appointment->doctor_id || ! $oldStart->equalTo($appointment->starts_at))) {
            $this->notifier->patientTold($appointment, 'moved');
        }

        AppointmentUpdated::dispatch($appointment->shop_id, $appointment->id);

        return $appointment;
    }

    /**
     * @throws BookingRefused
     */
    public function cancel(Appointment $appointment, BookingAudience $audience = BookingAudience::Staff, ?User $actor = null, ?string $reason = null): Appointment
    {
        [$was, $quiet] = DB::transaction(function () use ($appointment, $audience, $reason): array {
            $this->waitForTurn($this->shop());
            $appointment->refresh();

            if (! $appointment->status->canBecome(AppointmentStatus::Cancelled)) {
                throw new BookingRefused('bad_status');
            }

            if ($audience === BookingAudience::Patient) {
                $this->assertNotTooLate($appointment, BookingRules::for($this->shop()));
            }

            $was = $appointment->status;
            $quiet = $appointment->isAwaitingVerification();
            $appointment->update(['status' => AppointmentStatus::Cancelled, 'cancel_reason' => $reason, 'attention' => null]);

            return [$was, $quiet];
        });

        // A booking that was never verified was never announced: nobody hears it is cancelled.
        if ($quiet) {
            return $appointment;
        }

        $this->notifier->cancelled($appointment, $actor);

        // The patient hears it when the clinic cancels or declines; not when they did it themselves.
        if ($audience === BookingAudience::Staff) {
            $this->notifier->patientTold($appointment, $was === AppointmentStatus::Pending ? 'declined' : 'cancelled');
        }

        AppointmentUpdated::dispatch($appointment->shop_id, $appointment->id);

        return $appointment;
    }

    /**
     * Confirmed, arrived, completed, no-show, cancelled. A cancelled visit comes back only if its time is still free.
     *
     * @throws BookingRefused
     */
    public function setStatus(Appointment $appointment, AppointmentStatus $status, ?User $actor = null, bool $force = false): Appointment
    {
        if ($status === AppointmentStatus::Cancelled) {
            return $this->cancel($appointment, actor: $actor);
        }

        $was = $appointment->status;
        $restored = false;

        DB::transaction(function () use ($appointment, $status, $force, &$was, &$restored): void {
            $shop = $this->shop();
            $this->waitForTurn($shop);
            $appointment->refresh();

            if (! $appointment->status->canBecome($status) || $appointment->isAwaitingVerification()) {
                throw new BookingRefused('bad_status');
            }

            $was = $appointment->status;
            $restored = $was === AppointmentStatus::Cancelled;

            if ($restored && ! $force) {
                $this->lockDoctors([$appointment->doctor_id]);
                $start = CarbonImmutable::instance($appointment->starts_at);
                $date = ClinicTime::date($shop, $start);
                $schedule = ClinicSchedule::load($shop, $date, $date);
                $doctor = $schedule->doctor($appointment->doctor_id) ?? throw new BookingRefused('no_doctor');
                $problem = $this->slots->problem($schedule, $doctor, null, $start, $appointment->durationMinutes(), BookingAudience::Staff, $appointment->id);

                if ($problem !== null && $problem !== 'past' && ! ($problem === 'outside_hours' && $appointment->is_forced)) {
                    throw new BookingRefused($problem);
                }
            }

            $appointment->update([
                'status' => $status,
                'attention' => in_array($status, AppointmentStatus::upcoming(), true) ? $appointment->attention : null,
                'cancel_reason' => null,
            ]);
        });

        if ($restored) {
            $this->notifier->booked($appointment, $actor);
        } elseif ($status === AppointmentStatus::Confirmed && $was === AppointmentStatus::Pending) {
            $this->notifier->patientTold($appointment, 'confirmed');
        }

        AppointmentUpdated::dispatch($appointment->shop_id, $appointment->id);

        return $appointment;
    }

    /**
     * The patient's appointments, known by customer or phone; null when neither is known.
     *
     * @return Builder<Appointment>|null
     */
    public function patientQuery(?int $customerId, ?string $phone, bool $withHeld = false): ?Builder
    {
        if ($customerId === null && $phone === null) {
            return null;
        }

        return Appointment::query()->when($withHeld, fn (Builder $query) => $query->withoutGlobalScope(VerifiedBookingScope::class))->where(function (Builder $query) use ($customerId, $phone): void {
            if ($customerId !== null) {
                $query->orWhere('customer_id', $customerId);
            }

            if ($phone !== null) {
                $query->orWhere('patient_phone', $phone);
            }
        });
    }

    /**
     * @param  string|null  $sameName  Only a visit under this name counts: one phone books several people (a companion's visit)
     */
    private function patientIsBusy(?int $customerId, ?string $phone, CarbonImmutable $start, CarbonImmutable $end, ?int $ignoreId = null, ?string $sameName = null, bool $withHeld = true): bool
    {
        return $this->patientQuery($customerId, $phone, $withHeld)
            ?->when($ignoreId !== null, fn (Builder $query) => $query->whereKeyNot($ignoreId))
            ->when($sameName !== null, fn (Builder $query) => $query->whereRaw('lower(patient_name) = ?', [mb_strtolower((string) $sameName)]))
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->whereIn('status', AppointmentStatus::active())
            ->when($withHeld, fn (Builder $query) => $query->holdingTime())
            ->exists() ?? false;
    }

    private function shop(): Shop
    {
        // Fresh, so a rule changed a moment ago is the one applied.
        return $this->currentShop->get()->refresh();
    }

    /**
     * @param  list<int>|null  $ids  Null: every doctor (one is yet to be chosen)
     */
    /**
     * Visits of one clinic are decided one at a time, in the order they arrive: a booking from the website, one from a chat and
     * one from the calendar that want the same time wait in line, so the second always sees what the first did. The turn is
     * held until the transaction ends. Past a wait of 12 seconds the request is refused as "busy" instead of hanging.
     *
     * @throws BookingRefused
     */
    public function waitForTurn(Shop $shop): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        try {
            DB::statement("SET LOCAL lock_timeout = '12s'");
            DB::statement('select pg_advisory_xact_lock(?, ?)', [self::TURN_LOCK, $shop->id]);
        } catch (QueryException $exception) {
            // 55P03: the wait ran out.
            if ($exception->getCode() === '55P03') {
                throw new BookingRefused('busy');
            }

            throw $exception;
        }
    }

    private function lockDoctors(?array $ids): void
    {
        // Always in the same order, so two moves between the same doctors cannot deadlock.
        Doctor::query()->when($ids !== null, fn (Builder $query) => $query->whereKey($ids))->orderBy('id')->lockForUpdate()->pluck('id');
    }

    private function refuseUnless(?string $problem, bool $force): void
    {
        if ($problem === null) {
            return;
        }

        $refusal = new BookingRefused($problem);

        if (! $force || ! $refusal->forceable()) {
            throw $refusal;
        }
    }

    private function assertNotTooLate(Appointment $appointment, BookingRules $rules): void
    {
        if ($appointment->starts_at->lt(now()->addHours($rules->cancelNoticeHours))) {
            throw new BookingRefused('too_late');
        }
    }

    /**
     * The person in the clinic's customers: the one given or in the chat, else found by phone, else added.
     *
     * @param  array<string, mixed>  $data
     */
    private function customerFor(array $data, ?string $phone): ?Customer
    {
        $id = $data['customer_id'] ?? (($data['chat_conversation_id'] ?? null) !== null
            ? ChatConversation::query()->find($data['chat_conversation_id'])?->customer_id
            : null);
        $customer = $id !== null ? Customer::query()->lockForUpdate()->find($id) : null;

        if ($customer !== null || $phone === null) {
            return $customer;
        }

        return Customer::query()->where('phone', $phone)->lockForUpdate()->first()
            ?? Customer::query()->create(['name' => $data['patient_name'], 'phone' => $phone]);
    }
}
