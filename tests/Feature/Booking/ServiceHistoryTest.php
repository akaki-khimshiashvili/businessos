<?php

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Doctor;
use App\Models\ServiceRecord;
use App\Models\Shop;
use App\Services\Booking\ServiceHistory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;

/*
| A clinic keeps what each patient had done, when and by whom, after the visit itself is deleted. Nothing else of it.
*/

function servedPatient(Shop $shop, string $name = 'Nino Beridze', ?string $phone = '+995555111222'): Customer
{
    return inShop($shop, fn (): Customer => Customer::factory()->create(['shop_id' => $shop->id, 'name' => $name, 'phone' => $phone]));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function finishedVisit(Doctor $doctor, Customer $customer, string $at, string $service, array $attributes = []): Appointment
{
    return clinicVisit($doctor, $at, attributes: [
        'customer_id' => $customer->id, 'patient_name' => $customer->name, 'patient_phone' => $customer->phone, 'service_name' => $service, 'status' => AppointmentStatus::Completed, ...$attributes,
    ]);
}

/** A month and a half on: everything in December is old. */
function deleteOldVisits(string $at = '2027-02-01 12:00'): void
{
    test()->travelTo(CarbonImmutable::parse($at, 'Asia/Tbilisi'));
    test()->artisan('visits:delete-old')->assertSuccessful();
}

/**
 * @return list<array{string, string|null, string|null}>
 */
function servicesKept(Shop $shop): array
{
    return inShop($shop, fn (): array => ServiceRecord::query()->orderBy('date')->orderBy('id')->get()
        ->map(fn (ServiceRecord $record): array => [$record->date->toDateString(), $record->service_name, $record->patient_name])->all());
}

it('keeps only the service, the day and the doctor of a finished visit', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [], ['name' => 'Dr Giorgi']);
    $nino = servedPatient($shop);
    finishedVisit($doctor, $nino, '2026-12-15 11:00', 'Root canal', ['note' => 'Secret diagnosis', 'price' => 7777, 'patient_email' => 'nino@example.com']);

    deleteOldVisits();

    $record = inShop($shop, fn () => ServiceRecord::query()->sole());

    expect($record->getAttributes())->toMatchArray(['shop_id' => $shop->id, 'customer_id' => $nino->id, 'doctor_id' => $doctor->id, 'date' => '2026-12-15', 'service_name' => 'Root canal', 'patient_name' => null])
        // Adding a column here is a decision about patients' privacy: the policy must say so first.
        ->and(Schema::getColumnListing('service_records'))->toEqualCanonicalizing(['id', 'shop_id', 'customer_id', 'doctor_id', 'date', 'service_name', 'patient_name'])
        ->and(json_encode($record))->not->toContain('Secret', '7777', 'example.com', '555111222', '11:00')
        ->and(Appointment::withoutGlobalScopes()->count())->toBe(0);
});

it('keeps nothing of a visit that did not happen or of someone unknown', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop);
    $nino = servedPatient($shop);
    finishedVisit($doctor, $nino, '2026-12-15 10:00', 'Missed', ['status' => AppointmentStatus::NoShow]);
    finishedVisit($doctor, $nino, '2026-12-15 11:00', 'Cancelled', ['status' => AppointmentStatus::Cancelled]);
    finishedVisit($doctor, $nino, '2026-12-15 12:00', 'Never verified', ['status' => AppointmentStatus::Pending, 'verification_expires_at' => '2026-12-15 12:05:00']);
    clinicVisit($doctor, '2026-12-15 13:00', attributes: ['service_name' => 'No contact', 'patient_phone' => null, 'status' => AppointmentStatus::Completed]);
    // Nobody marked it: the day's end made it done.
    finishedVisit($doctor, $nino, '2026-12-15 14:00', 'Unmarked', ['status' => AppointmentStatus::Confirmed]);

    deleteOldVisits();

    expect(servicesKept($shop))->toBe([['2026-12-15', 'Unmarked', null]]);
});

it('does this only for clinics, once per visit, on the clinic’s own day and never in another clinic', function () {
    [, $shop] = bookingClinic();
    $nino = servedPatient($shop);
    // 20:30 UTC is already the next day in Tbilisi.
    finishedVisit(clinicDoctor($shop), $nino, '2026-12-16 00:30', 'Night shift');

    $salon = Shop::factory()->clinic()->create(['business_type' => 'appointments']);
    finishedVisit(clinicDoctor($salon), servedPatient($salon), '2026-12-15 11:00', 'Haircut');
    $other = Shop::factory()->clinic()->create();
    finishedVisit(clinicDoctor($other), servedPatient($other), '2026-12-15 11:00', 'Theirs');

    deleteOldVisits();
    deleteOldVisits('2027-02-02 12:00');

    expect(servicesKept($shop))->toBe([['2026-12-16', 'Night shift', null]])
        ->and(servicesKept($salon))->toBe([])
        ->and(servicesKept($other))->toBe([['2026-12-15', 'Theirs', null]]);
});

it('shows the history on the patient’s page and keeps the patient in the list', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [], ['name' => 'Dr Giorgi']);
    $nino = servedPatient($shop);
    finishedVisit($doctor, $nino, '2026-12-15 11:00', 'Root canal', ['price' => 5000]);
    finishedVisit($doctor, $nino, '2026-12-17 11:00', 'Cleaning', ['patient_name' => 'Luka Beridze']);
    deleteOldVisits();
    finishedVisit($doctor, $nino, '2027-01-28 11:00', 'Check-up', ['price' => 3000]);

    $this->actingAs($owner)->get(route('patients.show', "p{$nino->id}"))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('visits.numbers.done', 3)
        ->where('visits.numbers.paid', 3000)
        ->has('visits.past', 1)
        ->where('visits.earlier', [
            ['date' => '2026-12-17', 'serviceName' => 'Cleaning', 'doctorName' => 'Dr Giorgi', 'patientName' => 'Luka Beridze'],
            ['date' => '2026-12-15', 'serviceName' => 'Root canal', 'doctorName' => 'Dr Giorgi', 'patientName' => null],
        ])
        ->where('canDeleteAll', true));

    // The latest visit is known to the minute; once it is deleted too, only its day is.
    $last = fn () => $this->actingAs($owner)->get(route('patients.index'))->assertOk()->inertiaProps('people.data.0');
    expect($last())->toMatchArray(['key' => "p{$nino->id}", 'last' => ['date' => '2027-01-28', 'time' => '11:00', 'doctorName' => 'Dr Giorgi']]);
    deleteOldVisits('2027-04-01 12:00');
    expect($last())->toMatchArray(['key' => "p{$nino->id}", 'consent' => null, 'last' => ['date' => '2027-01-28', 'time' => null, 'doctorName' => 'Dr Giorgi']]);
});

it('tells the doctor what the patient had done before, by any doctor, without notes, prices or relatives', function () {
    [$owner, $shop] = bookingClinic();
    $giorgi = clinicDoctor($shop, [], ['name' => 'Dr Giorgi']);
    $tamar = clinicDoctor($shop, [], ['name' => 'Dr Tamar']);
    $nino = servedPatient($shop);
    finishedVisit($giorgi, $nino, '2026-12-15 11:00', 'Root canal', ['note' => 'Secret diagnosis', 'price' => 5000]);
    finishedVisit($giorgi, $nino, '2026-12-16 11:00', 'For a relative', ['patient_name' => 'Luka Beridze']);
    deleteOldVisits();
    finishedVisit($giorgi, $nino, '2027-01-28 11:00', 'Check-up', ['note' => 'Secret too', 'patient_name' => 'Nino']);
    finishedVisit($giorgi, $nino, '2027-01-29 11:00', 'Did not come', ['status' => AppointmentStatus::NoShow]);
    $today = finishedVisit($tamar, $nino, '2027-02-02 11:00', 'Whitening', ['status' => AppointmentStatus::Confirmed]);
    $login = doctorUser($tamar);

    $expected = ['list' => [
        ['date' => '2027-01-28', 'serviceName' => 'Check-up', 'doctorName' => 'Dr Giorgi'],
        ['date' => '2026-12-15', 'serviceName' => 'Root canal', 'doctorName' => 'Dr Giorgi'],
    ], 'others' => 1];

    $seen = $this->actingAs($login)->getJson(route('appointments.show', $today))->assertOk()->assertJsonPath('services', $expected);
    expect($seen->getContent())->not->toContain('Secret', 'For a relative', 'Luka');
    $this->actingAs($owner)->getJson(route('appointments.show', $today))->assertJsonPath('services', $expected);

    // A colleague's patient stays the colleague's.
    $this->actingAs(doctorUser($giorgi))->getJson(route('appointments.show', $today))->assertForbidden();
});

it('shows a relative their own history when the phone is the same', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [], ['name' => 'Dr Giorgi']);
    $nino = servedPatient($shop);
    finishedVisit($doctor, $nino, '2026-12-15 11:00', 'Hers');
    finishedVisit($doctor, $nino, '2026-12-16 11:00', 'His', ['patient_name' => 'Luka Beridze']);
    deleteOldVisits();
    $his = finishedVisit($doctor, $nino, '2027-02-02 11:00', 'Next', ['patient_name' => 'Beridze Luka', 'status' => AppointmentStatus::Confirmed]);

    $this->actingAs($owner)->getJson(route('appointments.show', $his))->assertJsonPath('services.list.0.serviceName', 'His')->assertJsonCount(1, 'services.list')->assertJsonPath('services.others', 1);
});

it('shows no history outside clinics', function () {
    [$owner, $shop] = bookingClinic();
    $shop->update(['business_type' => 'appointments']);
    $visit = finishedVisit(clinicDoctor($shop), servedPatient($shop), '2026-12-15 11:00', 'Haircut');

    $this->actingAs($owner)->getJson(route('appointments.show', $visit))->assertOk()->assertJsonPath('services', null);
});

it('deletes the history with the patient’s data, and visits from before then leave nothing later', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop);
    $nino = servedPatient($shop);
    finishedVisit($doctor, $nino, '2026-12-15 11:00', 'Old');
    deleteOldVisits();
    finishedVisit($doctor, $nino, '2027-01-30 11:00', 'Recent');
    finishedVisit($doctor, $nino, '2027-02-20 11:00', 'After');

    $this->actingAs(staffWith($shop, ['chats' => true]))->delete(route('patients.destroy', "p{$nino->id}"))->assertForbidden();
    expect(servicesKept($shop))->toHaveCount(1);

    $this->actingAs($owner)->delete(route('patients.destroy', "p{$nino->id}"))->assertRedirect(route('patients.show', "p{$nino->id}"));
    expect(servicesKept($shop))->toBe([]);

    deleteOldVisits('2027-05-01 12:00');
    expect(servicesKept($shop))->toBe([['2027-02-20', 'After', null]]);
});

it('deletes a contact of whom only the history was left', function () {
    [$owner, $shop] = bookingClinic();
    $nino = servedPatient($shop);
    finishedVisit(clinicDoctor($shop), $nino, '2026-12-15 11:00', 'Old');
    deleteOldVisits();

    $this->actingAs($owner)->delete(route('patients.destroy', "p{$nino->id}"))->assertRedirect(route('patients.index'));

    expect(inShop($shop, fn () => [Customer::query()->count(), ServiceRecord::query()->count(), ChatConversation::query()->count()]))->toBe([0, 0, 0]);
});

it('gives the owner the history in the export', function () {
    [$owner, $shop] = bookingClinic();
    finishedVisit(clinicDoctor($shop), servedPatient($shop), '2026-12-15 11:00', 'Root canal');
    deleteOldVisits();

    $export = json_decode($this->actingAs($owner)->get('/settings/shop/export')->assertOk()->streamedContent(), true);

    expect(array_column($export['service_records'], 'service_name'))->toBe(['Root canal']);
});

it('knows when two names can be one person', function (?string $name, ?string $other, bool $same) {
    expect(ServiceHistory::isSamePerson($name, $other))->toBe($same);
})->with([
    ['ნინო', 'ნინო ბერიძე', true], ['Beridze Nino', ' nino  BERIDZE ', true], ['ნინო ბერიძე', 'ლუკა ბერიძე', false], ['Nino', 'Luka', false], [null, 'Luka', true],
]);
