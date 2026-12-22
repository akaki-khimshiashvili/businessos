<?php

namespace App\Support\ChatEval;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\Shop;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Booking\ClinicTime;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;

/**
 * What a scenario's setup closure can do to the business before the buyer writes: put bookings of other people in the
 * calendar (to fill slots or reach the visit limit).
 */
final class ChatEvalContext
{
    public function __construct(public Shop $shop, public CarbonImmutable $now) {}

    /**
     * An existing booking of someone else. Keys: doctor (position, default 0), day (days from the frozen today),
     * time (HH:MM), service (exact name; default the business's first), name, phone, status.
     *
     * @param  array{doctor?: int, day?: int, time?: string, service?: string, name?: string, phone?: string, status?: string}  $booking
     */
    public function seedAppointment(array $booking): Appointment
    {
        return app(CurrentShop::class)->runAs($this->shop, function () use ($booking): Appointment {
            $doctor = Doctor::query()->orderBy('position')->orderBy('id')->get()->values()[$booking['doctor'] ?? 0];
            $service = isset($booking['service'])
                ? Service::query()->where('name', $booking['service'])->firstOrFail()
                : Service::query()->orderBy('id')->firstOrFail();
            $date = $this->now->setTimezone($this->shop->timezone())->addDays($booking['day'] ?? 1)->toDateString();
            $start = ClinicTime::at($this->shop, $date, $booking['time'] ?? '12:00');
            $phone = PhoneNormalizer::normalizeMobile($booking['phone'] ?? '599000000') ?? '+995599000000';
            $name = $booking['name'] ?? 'Seed Person';
            $customer = Customer::query()->firstOrCreate(['phone' => $phone], ['name' => $name]);

            return Appointment::query()->create([
                'doctor_id' => $doctor->id,
                'service_id' => $service->id,
                'service_name' => $service->name,
                'price' => $service->price,
                'customer_id' => $customer->id,
                'patient_name' => $name,
                'patient_phone' => $phone,
                'starts_at' => $start,
                'ends_at' => $start->addMinutes(max(5, (int) $service->duration_minutes)),
                'status' => AppointmentStatus::from($booking['status'] ?? 'confirmed'),
                'source' => AppointmentSource::Staff,
            ]);
        });
    }
}
