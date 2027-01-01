<?php

namespace App\Services\Booking;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\ServiceRecord;
use App\Models\Shop;
use Illuminate\Support\Collection;

/**
 * What a clinic's patient had done so far, newest first: the finished visits still in the calendar and, before those,
 * the records left of deleted ones. Only what was done, when and by whom, for the doctor about to see the patient.
 */
class ServiceHistory
{
    /** On the sheet of a visit: enough for a consultation, without loading everything. */
    private const LIMIT = 50;

    public function __construct(private AppointmentService $appointments) {}

    /**
     * What this visit's patient had done besides it. One phone can book for the whole family, and what a relative had
     * done is not this visit's business: those are only counted.
     *
     * @return array{list: list<array{date: string, serviceName: string|null, doctorName: string|null}>, others: int}
     */
    public function besides(Appointment $appointment, Shop $shop): array
    {
        $visits = $this->appointments->patientQuery($appointment->customer_id, $appointment->patient_phone)
            ?->whereKeyNot($appointment->id)
            ->where('status', AppointmentStatus::Completed)
            ->with('doctor:id,name')->latest('starts_at')->limit(self::LIMIT)->get()
            ->map(fn (Appointment $visit): array => [
                'date' => ClinicTime::local($shop, $visit->starts_at)->toDateString(),
                'serviceName' => $visit->service_name,
                'doctorName' => $visit->doctor?->name,
                'name' => $visit->patient_name,
            ]) ?? collect();

        $records = $appointment->customer_id === null ? collect() : $this->kept($appointment->customer_id, self::LIMIT)
            // A record without a name is the contact's own.
            ->map(fn (ServiceRecord $record): array => [...$this->line($record), 'name' => $record->patient_name ?? $appointment->customer?->name]);

        [$own, $others] = $visits->toBase()->concat($records)->partition(fn (array $one): bool => self::isSamePerson($one['name'], $appointment->patient_name));

        return [
            'list' => $own->take(self::LIMIT)->map(fn (array $one): array => array_diff_key($one, ['name' => true]))->values()->all(),
            'others' => $others->count(),
        ];
    }

    /**
     * The records left of a contact's deleted visits, with whose each was when it was not theirs.
     *
     * @return list<array{date: string, serviceName: string|null, doctorName: string|null, patientName: string|null}>
     */
    public function records(int $customerId, int $limit): array
    {
        return $this->kept($customerId, $limit)->map(fn (ServiceRecord $record): array => [...$this->line($record), 'patientName' => $record->patient_name])->values()->all();
    }

    /**
     * Whether two names can be the same person's: "Nino" and "Beridze Nino" can, "Nino Beridze" and "Luka Beridze" cannot.
     */
    public static function isSamePerson(?string $name, ?string $other): bool
    {
        $words = fn (?string $name): array => preg_split('/\s+/u', mb_strtolower((string) $name), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        [$first, $second] = [$words($name), $words($other)];

        return $first === [] || $second === [] || array_diff($first, $second) === [] || array_diff($second, $first) === [];
    }

    /**
     * @return Collection<int, ServiceRecord>
     */
    private function kept(int $customerId, int $limit): Collection
    {
        return ServiceRecord::query()->where('customer_id', $customerId)->with('doctor:id,name')->latest('date')->latest('id')->limit($limit)->get()->toBase();
    }

    /**
     * @return array{date: string, serviceName: string|null, doctorName: string|null}
     */
    private function line(ServiceRecord $record): array
    {
        return ['date' => $record->date->toDateString(), 'serviceName' => $record->service_name, 'doctorName' => $record->doctor?->name];
    }
}
