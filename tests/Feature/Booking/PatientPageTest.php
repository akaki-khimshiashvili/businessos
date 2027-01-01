<?php

use App\Enums\AppointmentStatus;
use App\Enums\ConsentAnswer;
use App\Models\Appointment;
use App\Models\ChatConsent;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Shop;
use App\Models\User;
use App\Services\Assistant\ChatConsentGate;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

function patient(Shop $shop, string $name, ?string $phone = null): Customer
{
    return inShop($shop, fn (): Customer => Customer::factory()->create(['shop_id' => $shop->id, 'name' => $name, 'phone' => $phone]));
}

/**
 * A chat that is listed because a consent record points at it.
 */
function patientThread(Shop $shop, ?Customer $customer, string $account, ?ConsentAnswer $answer = null, int $minutesAgo = 10): ChatConversation
{
    return inShop($shop, function () use ($shop, $customer, $account, $answer, $minutesAgo): ChatConversation {
        $chat = ChatConversation::factory()->create([
            'shop_id' => $shop->id, 'customer_id' => $customer?->id, 'external_thread_id' => $account, 'buyer_name' => $account,
            'last_message_at' => now()->subMinutes($minutesAgo), 'ai_consent' => $answer,
            'ai_consent_version' => $answer !== null ? ChatConsentGate::version() : null, 'ai_consent_at' => $answer !== null ? now() : null,
        ]);
        ChatConsent::query()->create([
            'shop_id' => $shop->id, 'chat_conversation_id' => $chat->id, 'customer_id' => $customer?->id, 'answer' => $answer ?? ConsentAnswer::Declined,
            'reply' => 'კი', 'version' => ChatConsentGate::version(), 'channel' => $chat->channel->value, 'account_id' => $account,
        ]);

        return $chat;
    });
}

function patientRows(User $user, array $query = []): array
{
    return test()->actingAs($user)->get(route('patients.index', $query))->assertOk()->inertiaProps('people.data');
}

it('lists someone who only booked, and folds a person’s chats and visits into one row', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [], ['name' => 'Dr Giorgi']);
    $booked = patient($shop, 'Booked Only', '+995555111222');
    clinicVisit($doctor, '2026-12-15 11:00', attributes: ['customer_id' => $booked->id]);
    clinicVisit($doctor, '2026-12-10 11:00', attributes: ['customer_id' => $booked->id, 'status' => AppointmentStatus::NoShow]);

    $writer = patient($shop, 'Writer', '+995555333444');
    patientThread($shop, $writer, 'writer.ig', ConsentAnswer::Declined, 60);
    patientThread($shop, $writer, 'writer.fb', ConsentAnswer::Granted, 5);
    clinicVisit($doctor, '2026-12-11 12:00', attributes: ['customer_id' => $writer->id, 'status' => AppointmentStatus::Completed]);
    patient($shop, 'Never anything');

    $rows = collect(patientRows($owner))->keyBy('key');

    expect($rows)->toHaveCount(2)
        ->and($rows["p{$booked->id}"])->toMatchArray([
            'name' => 'Booked Only', 'channel' => null, 'consent' => null, 'noShows' => 1,
            'next' => ['date' => '2026-12-15', 'time' => '11:00', 'doctorName' => 'Dr Giorgi'], 'last' => null,
        ])
        ->and($rows["p{$writer->id}"]['consent']['answer'])->toBe('granted')
        ->and($rows["p{$writer->id}"]['last']['date'])->toBe('2026-12-11');

    $this->get(route('patients.index'))->assertInertia(fn (Assert $page) => $page->where('counts', ['all' => 2, 'coming' => 1, 'granted' => 1, 'declined' => 0, 'none' => 0]));

    expect(array_column(patientRows($owner, ['answer' => 'coming']), 'key'))->toBe(["p{$booked->id}"])
        ->and(array_column(patientRows($owner, ['answer' => 'granted']), 'key'))->toBe(["p{$writer->id}"])
        ->and(patientRows($owner, ['answer' => 'none']))->toBe([])
        ->and(array_column(patientRows($owner, ['q' => '555 111']), 'key'))->toBe(["p{$booked->id}"])
        ->and(array_column(patientRows($owner, ['q' => 'writer.ig']), 'key'))->toBe(["p{$writer->id}"]);
});

it('leaves out an unverified web booking', function () {
    [$owner, $shop] = bookingClinic();
    $customer = patient($shop, 'Unverified', '+995555999000');
    clinicVisit(clinicDoctor($shop), '2026-12-15 11:00', attributes: ['customer_id' => $customer->id, 'verification_expires_at' => now()->addMinutes(10)]);

    expect(patientRows($owner))->toBe([]);
});

it('keeps another clinic’s patients away', function () {
    [$owner] = bookingClinic();
    $other = Shop::factory()->clinic()->create();
    $stranger = patient($other, 'Stranger');

    $this->actingAs($owner)->get(route('patients.show', "p{$stranger->id}"))->assertNotFound();
    $this->patch(route('patients.notes', "p{$stranger->id}"), ['notes' => 'x'])->assertNotFound();
    $this->delete(route('patients.destroy', "p{$stranger->id}"))->assertNotFound();
});

it('shows the whole page for an old chat address, with visits and numbers', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [], ['name' => 'Dr Giorgi']);
    $customer = patient($shop, 'Nino', '+995555111222');
    $chat = patientThread($shop, $customer, 'nino.ig', ConsentAnswer::Granted);
    patientThread($shop, $customer, 'nino.fb');
    $coming = clinicVisit($doctor, '2026-12-15 11:00', attributes: ['customer_id' => $customer->id, 'price' => 7000]);
    clinicVisit($doctor, '2026-12-10 11:00', attributes: ['customer_id' => $customer->id, 'status' => AppointmentStatus::Completed, 'price' => 5000]);
    clinicVisit($doctor, '2026-12-09 11:00', attributes: ['patient_phone' => '+995555111222', 'status' => AppointmentStatus::Completed, 'price' => 3000]);
    clinicVisit($doctor, '2026-12-08 11:00', attributes: ['customer_id' => $customer->id, 'status' => AppointmentStatus::Cancelled]);

    $this->actingAs($owner)->get(route('patients.show', "c{$chat->id}"))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Patients/Show')
        ->where('person.key', "c{$chat->id}")
        ->where('person.name', 'Nino')
        ->has('chats', 2)
        ->has('records', 2)
        ->where('visits.numbers.done', 2)
        ->where('visits.numbers.noShows', 0)
        ->where('visits.numbers.cancelled', 1)
        ->where('visits.numbers.paid', 8000)
        ->where('visits.numbers.next.date', '2026-12-15')
        ->has('visits.coming', 1)
        ->where('visits.coming.0.url', route('calendar.index', ['appointment' => $coming->id]))
        ->has('visits.past', 3)
        ->where('visits.past.0.price', 5000)
        ->where('visits.retentionDays', 30));

    $operator = staffWith($shop, ['chats' => true, 'money' => false]);
    $this->actingAs($operator)->get(route('patients.show', "p{$customer->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('visits.numbers.paid', null)
        ->where('visits.coming.0.price', null)
        ->where('canDelete', false));
});

it('saves the team’s notes, only for those with chats and only for a person with a contact', function () {
    [$owner, $shop] = bookingClinic();
    $customer = patient($shop, 'Nino');
    $loose = patientThread($shop, null, 'anon');

    $this->actingAs($owner)->patch(route('patients.notes', "p{$customer->id}"), ['notes' => 'Afraid of needles'])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $customer->fresh()->notes))->toBe('Afraid of needles');
    $this->patch(route('patients.notes', "p{$customer->id}"), ['notes' => str_repeat('a', 2001)])->assertSessionHasErrors('notes');
    $this->patch(route('patients.notes', "c{$loose->id}"), ['notes' => 'x'])->assertNotFound();

    $this->actingAs(staffWith($shop, ['chats' => false]))->patch(route('patients.notes', "p{$customer->id}"), ['notes' => 'no'])->assertForbidden();
});

it('erases chats and records but keeps the visits and the contact', function () {
    [$owner, $shop] = bookingClinic();
    $customer = patient($shop, 'Nino', '+995555111222');
    patientThread($shop, $customer, 'nino.ig');
    patientThread($shop, $customer, 'nino.fb');
    inShop($shop, fn () => $customer->update(['notes' => 'Afraid of needles']));
    clinicVisit(clinicDoctor($shop), '2026-12-15 11:00', attributes: ['customer_id' => $customer->id]);

    $this->actingAs($owner)->delete(route('patients.records.destroy', "p{$customer->id}"))->assertRedirect(route('patients.show', "p{$customer->id}"));
    expect(inShop($shop, fn () => ChatConsent::query()->count()))->toBe(0);

    $this->delete(route('patients.destroy', "p{$customer->id}"))->assertRedirect(route('patients.show', "p{$customer->id}"));
    expect(inShop($shop, fn () => [ChatConversation::query()->count(), Appointment::query()->count(), Customer::query()->count()]))->toBe([0, 1, 1])
        ->and($customer->refresh()->notes)->toBeNull();
    $this->get(route('patients.show', "p{$customer->id}"))->assertInertia(fn (Assert $page) => $page->where('canDeleteAll', false)->where('person.consent', null));
});

it('deletes a contact that nothing needs', function () {
    [$owner, $shop] = bookingClinic();
    $customer = patient($shop, 'Nino');
    patientThread($shop, $customer, 'nino.ig');

    $this->actingAs($owner)->delete(route('patients.destroy', "p{$customer->id}"))->assertRedirect(route('patients.index'));
    expect(inShop($shop, fn () => [ChatConversation::query()->count(), ChatConsent::query()->count(), Customer::query()->count()]))->toBe([0, 0, 0]);
});

it('says whose visit it is when the phone booked for someone else', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop);
    $customer = patient($shop, 'Nino', '+995555111222');
    clinicVisit($doctor, '2026-12-15 11:00', attributes: ['customer_id' => $customer->id, 'patient_name' => 'nino ']);
    clinicVisit($doctor, '2026-12-16 11:00', attributes: ['customer_id' => $customer->id, 'patient_name' => 'Luka']);

    $this->actingAs($owner)->get(route('patients.show', "p{$customer->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('visits.coming.0.patientName', null)
        ->where('visits.coming.1.patientName', 'Luka'));
});

it('stays closed to doctors', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop);
    $customer = patient($shop, 'Nino');
    $visit = clinicVisit($doctor, '2026-12-15 11:00', attributes: ['customer_id' => $customer->id]);
    $login = doctorUser($doctor);

    $this->actingAs($login)->get(route('patients.index'))->assertForbidden();
    $this->get(route('patients.show', "p{$customer->id}"))->assertForbidden();
    $this->getJson(route('appointments.show', $visit))->assertOk()->assertJsonPath('patientUrl', null);
});

it('links a visit to the patient page only for those with chats', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop);
    $customer = patient($shop, 'Nino');
    $visit = clinicVisit($doctor, '2026-12-15 11:00', attributes: ['customer_id' => $customer->id]);

    $this->actingAs($owner)->getJson(route('appointments.show', $visit))->assertJsonPath('patientUrl', route('patients.show', "p{$customer->id}"));
    $this->actingAs(staffWith($shop, ['chats' => false]))->getJson(route('appointments.show', $visit))->assertJsonPath('patientUrl', null);
});

it('opens the booking form for a patient and links the visit to them', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop);
    $customer = patient($shop, 'No Phone');
    $stranger = patient(Shop::factory()->clinic()->create(), 'Stranger');

    $this->actingAs($owner)->get(route('calendar.index', ['new' => 1, 'customer' => $customer->id]))
        ->assertInertia(fn (Assert $page) => $page->where('prefillPatient', ['id' => $customer->id, 'name' => 'No Phone', 'phone' => null]));
    $this->get(route('calendar.index', ['new' => 1, 'customer' => $stranger->id]))->assertInertia(fn (Assert $page) => $page->where('prefillPatient', null));

    $booking = ['doctor_id' => $doctor->id, 'date' => '2026-12-15', 'time' => '11:00', 'duration_minutes' => 30, 'patient_name' => 'No Phone', 'patient_phone' => ''];
    $this->post(route('appointments.store'), [...$booking, 'customer_id' => $stranger->id])->assertSessionHasErrors('customer_id');
    $this->post(route('appointments.store'), [...$booking, 'customer_id' => $customer->id])->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Appointment::query()->sole()->customer_id))->toBe($customer->id);
});

it('does not run more queries for a longer list', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop);
    $add = function (int $number) use ($shop, $doctor): void {
        $customer = patient($shop, "Patient {$number}");
        patientThread($shop, $customer, "account-{$number}");
        clinicVisit($doctor, '2026-12-15 11:00', attributes: ['customer_id' => $customer->id]);
    };
    $queries = function () use ($owner): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        patientRows($owner);

        return count(DB::getQueryLog());
    };

    $add(1);
    $queries();
    $few = $queries();

    foreach (range(2, 8) as $number) {
        $add($number);
    }

    expect($queries())->toBe($few)->and(patientRows($owner))->toHaveCount(8);
});
