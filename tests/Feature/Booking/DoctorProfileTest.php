<?php

use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * A photo GD can read, built in memory: a 20 KB jpeg-sized image is plenty.
 */
function profilePhoto(string $name = 'doctor.jpg', int $kilobytes = 50): UploadedFile
{
    return UploadedFile::fake()->image($name, 400, 300)->size($kilobytes);
}

beforeEach(function () {
    Storage::fake(config('filesystems.default'));
});

// --- Policy ---

it('lets a doctor change only their own profile, the owner anyone’s, and nobody else', function () {
    [$owner, $shop] = bookingClinic();
    [$me, $colleague] = [clinicDoctor($shop, []), clinicDoctor($shop, [])];
    $body = ['bio' => 'Kind and thorough.', 'languages' => ['ka', 'en'], 'experience_years' => 12, 'show_on_booking_page' => true];
    [, $otherShop] = bookingClinic();
    $stranger = User::factory()->owner($otherShop)->create();

    $this->actingAs(doctorUser($me))->post(route('doctors.profile', $me), $body)->assertSessionHasNoErrors();
    $this->post(route('doctors.profile', $colleague), $body)->assertForbidden();
    $this->actingAs($owner)->post(route('doctors.profile', $colleague), $body)->assertSessionHasNoErrors();
    $this->actingAs(staffWith($shop, ['manage_doctors' => false]))->post(route('doctors.profile', $me), $body)->assertForbidden();
    $this->actingAs($stranger)->post(route('doctors.profile', $me), $body)->assertNotFound();
    $this->post(route('doctors.profile', $me), $body)->assertNotFound();

    $fresh = inShop($shop, fn () => $me->fresh());
    expect($fresh->bio)->toBe('Kind and thorough.')->and($fresh->languages)->toBe(['ka', 'en'])->and($fresh->experience_years)->toBe(12);
});

it('changes nothing but the profile through the profile route', function () {
    [, $shop] = bookingClinic();
    $me = clinicDoctor($shop, [], ['name' => 'Dr Original', 'is_active' => true, 'daily_limit' => 5]);
    $this->actingAs(doctorUser($me));

    $this->post(route('doctors.profile', $me), ['bio' => 'x', 'name' => 'Hacked', 'is_active' => false, 'daily_limit' => 99, 'position' => 9, 'user_id' => 1])->assertSessionHasNoErrors();

    $fresh = inShop($shop, fn () => $me->fresh());
    expect($fresh->name)->toBe('Dr Original')->and($fresh->is_active)->toBeTrue()->and($fresh->daily_limit)->toBe(5)->and($fresh->position)->toBe(0)->and($fresh->user_id)->not->toBe(1);
});

it('shows the profile to the doctor on My schedule and to the owner on the doctors list', function () {
    [$owner, $shop] = bookingClinic();
    $me = clinicDoctor($shop, [], ['bio' => 'Hello', 'languages' => ['ru'], 'experience_years' => 3, 'show_on_booking_page' => false]);

    $this->actingAs(doctorUser($me))->get(route('my-schedule'))->assertInertia(fn (Assert $page) => $page
        ->where('doctor.profile.bio', 'Hello')->where('doctor.profile.languages', ['ru'])->where('doctor.profile.experienceYears', 3)->where('doctor.profile.showOnBookingPage', false)->where('doctor.profile.photoUrl', null));
    $this->actingAs($owner)->get(route('doctors.index'))->assertInertia(fn (Assert $page) => $page->where('doctors.0.profile.bio', 'Hello'));
});

// --- Validation ---

it('refuses a profile that is out of range', function (array $body, string $field) {
    [, $shop] = bookingClinic();
    $me = clinicDoctor($shop, []);
    $this->actingAs(doctorUser($me));

    $this->post(route('doctors.profile', $me), $body)->assertSessionHasErrors($field);
})->with([
    'bio too long' => [['bio' => str_repeat('a', 1501)], 'bio'],
    'seven languages' => [['languages' => ['ka', 'en', 'ru', 'tr', 'uk', 'de', 'fr']], 'languages'],
    'language too short' => [['languages' => ['k']], 'languages.0'],
    'experience too high' => [['experience_years' => 71], 'experience_years'],
    'negative experience' => [['experience_years' => -1], 'experience_years'],
]);

it('keeps blank fields empty and drops repeated languages', function () {
    [, $shop] = bookingClinic();
    $me = clinicDoctor($shop, [], ['bio' => 'Old', 'languages' => ['ka'], 'experience_years' => 5]);
    $this->actingAs(doctorUser($me));

    $this->post(route('doctors.profile', $me), ['bio' => '  ', 'languages' => ['EN', 'en', ' ', 'ka'], 'experience_years' => ''])->assertSessionHasNoErrors();

    $fresh = inShop($shop, fn () => $me->fresh());
    expect($fresh->bio)->toBeNull()->and($fresh->languages)->toBe(['en', 'ka'])->and($fresh->experience_years)->toBeNull()->and($fresh->show_on_booking_page)->toBeTrue();

    $this->post(route('doctors.profile', $me), ['languages' => []]);
    expect(inShop($shop, fn () => $me->fresh()->languages))->toBeNull();
});

// --- Photo ---

it('stores a photo re-encoded under a new name, replaces it and deletes the old file, and removes it', function () {
    [$owner, $shop] = bookingClinic();
    $me = clinicDoctor($shop, []);
    $disk = Storage::disk(config('filesystems.default'));
    $this->actingAs(doctorUser($me));

    $this->post(route('doctors.profile', $me), ['photo' => profilePhoto('..\\evil name.jpg')])->assertSessionHasNoErrors();
    $first = inShop($shop, fn () => $me->fresh()->photo_path);
    expect($first)->toStartWith("doctor-photos/{$shop->id}/")->toEndWith('.jpg')->not->toContain('evil')->and($disk->exists($first))->toBeTrue();

    $this->post(route('doctors.profile', $me), ['photo' => profilePhoto('second.png')])->assertSessionHasNoErrors();
    $second = inShop($shop, fn () => $me->fresh()->photo_path);
    expect($second)->not->toBe($first)->and($disk->exists($first))->toBeFalse()->and($disk->exists($second))->toBeTrue();

    // Saving the text again keeps the photo.
    $this->post(route('doctors.profile', $me), ['bio' => 'Hi'])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $me->fresh()->photo_path))->toBe($second);

    $this->get(route('my-schedule'))->assertInertia(fn (Assert $page) => $page->where('doctor.profile.photoUrl', fn ($url) => str_contains($url, "/doctors/{$me->id}/photo")));
    $this->get(route('doctors.photo', $me))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->actingAs($owner)->get(route('doctors.photo', $me))->assertOk();

    $this->actingAs(doctorUser($me))->post(route('doctors.profile', $me), ['remove_photo' => true])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $me->fresh()->photo_path))->toBeNull()->and($disk->exists($second))->toBeFalse();
    $this->get(route('doctors.photo', $me))->assertNotFound();
});

it('refuses a photo that is too big, the wrong type or not a picture, and keeps the old one', function (UploadedFile $file) {
    [, $shop] = bookingClinic();
    $me = clinicDoctor($shop, []);
    $this->actingAs(doctorUser($me));
    $this->post(route('doctors.profile', $me), ['photo' => profilePhoto()])->assertSessionHasNoErrors();
    $kept = inShop($shop, fn () => $me->fresh()->photo_path);

    $this->post(route('doctors.profile', $me), ['photo' => $file])->assertSessionHasErrors('photo');

    expect(inShop($shop, fn () => $me->fresh()->photo_path))->toBe($kept)->and(Storage::disk(config('filesystems.default'))->exists($kept))->toBeTrue()
        ->and(Storage::disk(config('filesystems.default'))->allFiles('doctor-photos'))->toHaveCount(1);
})->with([
    'over 2 MB' => [fn () => profilePhoto('big.jpg', 2049)],
    'a pdf' => [fn () => UploadedFile::fake()->create('cv.pdf', 20, 'application/pdf')],
    'a script' => [fn () => UploadedFile::fake()->create('x.php', 5, 'text/x-php')],
    'text named jpg' => [fn () => UploadedFile::fake()->createWithContent('fake.jpg', 'this is not a picture')],
]);

it('keeps another clinic’s photo out of reach', function () {
    [$owner, $shop] = bookingClinic();
    [, $otherShop] = bookingClinic();
    $theirs = clinicDoctor($otherShop, []);
    inShop($otherShop, fn () => $theirs->update(['photo_path' => "doctor-photos/{$otherShop->id}/x.jpg"]));
    Storage::disk(config('filesystems.default'))->put("doctor-photos/{$otherShop->id}/x.jpg", 'x');

    $this->actingAs($owner)->get(route('doctors.photo', $theirs))->assertNotFound();
});

// --- Services both ways ---

/**
 * @param  list<array<string, mixed>>  $doctors
 * @return array<string, mixed>
 */
function serviceBody(array $doctors, array $extra = []): array
{
    return ['name' => 'Cleaning', 'duration_minutes' => 30, 'price' => '50', 'doctors' => $doctors, ...$extra];
}

it('gives a service to doctors with their own time, price and note, and shows them in the form', function () {
    [$owner, $shop] = bookingClinic();
    [$a, $b] = [clinicDoctor($shop, []), clinicDoctor($shop, [])];
    $this->actingAs($owner);

    $this->post(route('services.store'), serviceBody([
        ['id' => $a->id, 'duration_minutes' => 45, 'price' => '80,50', 'note' => 'X-ray included'],
        ['id' => $b->id, 'duration_minutes' => '', 'price' => '', 'note' => ''],
    ]))->assertSessionHasNoErrors();

    $service = inShop($shop, fn () => Service::sole());
    $pivotA = inShop($shop, fn () => $a->fresh()->services()->first()->pivot);
    $pivotB = inShop($shop, fn () => $b->fresh()->services()->first()->pivot);
    expect([$pivotA->duration_minutes, $pivotA->price, $pivotA->note])->toBe([45, 8050, 'X-ray included'])
        ->and([$pivotB->duration_minutes, $pivotB->price, $pivotB->note])->toBe([null, null, null]);

    $this->get(route('services.index'))->assertInertia(fn (Assert $page) => $page
        ->has('doctors', 2)->where('services.0.doctorsCount', 2)->where('services.0.doctors.0.priceInput', '80.50')->where('services.0.doctors.0.duration', 45)->where('services.0.doctors.0.note', 'X-ray included'));

    // The doctor's own price wins; the service's is the fallback.
    $loaded = inShop($shop, fn () => Doctor::with('services')->find($a->id));
    $other = inShop($shop, fn () => Doctor::with('services')->find($b->id));
    expect($loaded->priceFor($service))->toBe(8050)->and($other->priceFor($service))->toBe(5000)
        ->and($loaded->noteFor($service))->toBe('X-ray included')->and($other->noteFor($service))->toBeNull();
});

it('detaches doctors taken off the list, keeps the links of doctors who are switched off, and leaves them alone without a list', function () {
    [$owner, $shop] = bookingClinic();
    [$a, $b, $off] = [clinicDoctor($shop, []), clinicDoctor($shop, []), clinicDoctor($shop, [], ['is_active' => false])];
    $service = clinicService($shop, 30, ['name' => 'Cleaning', 'price' => 5000]);
    inShop($shop, fn () => $service->doctors()->attach([$a->id => ['price' => 100], $b->id => ['price' => null], $off->id => ['price' => 777]]));
    $this->actingAs($owner);
    $ids = fn () => inShop($shop, fn () => $service->doctors()->pluck('doctors.id')->sort()->values()->all());

    $this->put(route('services.update', $service), serviceBody([['id' => $a->id]]))->assertSessionHasNoErrors();
    expect($ids())->toBe(collect([$a->id, $off->id])->sort()->values()->all())
        ->and(inShop($shop, fn () => $service->doctors()->where('doctors.id', $off->id)->first()->pivot->price))->toBe(777)
        // Taken at their word: the doctor's old price override was not sent, so it is gone.
        ->and(inShop($shop, fn () => $service->doctors()->where('doctors.id', $a->id)->first()->pivot->price))->toBeNull();

    $this->put(route('services.update', $service), ['name' => 'Cleaning', 'duration_minutes' => 30])->assertSessionHasNoErrors();
    expect($ids())->toBe(collect([$a->id, $off->id])->sort()->values()->all());

    $this->put(route('services.update', $service), serviceBody([]))->assertSessionHasNoErrors();
    expect($ids())->toBe([$off->id]);
});

it('refuses a doctor’s own time, price or note that is out of range, and doctors of another clinic or switched off', function (array $row, string $error) {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    clinicDoctor($shop, [], ['is_active' => false]);
    [, $otherShop] = bookingClinic();
    $stranger = clinicDoctor($otherShop, []);
    $row = array_map(fn ($value) => $value === '__me__' ? $doctor->id : ($value === '__stranger__' ? $stranger->id : $value), $row);
    $this->actingAs($owner);

    $this->post(route('services.store'), serviceBody([['id' => $doctor->id, ...$row]]))->assertSessionHasErrors($error);
    expect(inShop($shop, fn () => Service::count()))->toBe(0);
})->with([
    'under 5 minutes' => [['duration_minutes' => 4], 'doctors.0.duration_minutes'],
    'over 480 minutes' => [['duration_minutes' => 485], 'doctors.0.duration_minutes'],
    'not a multiple of 5' => [['duration_minutes' => 32], 'doctors.0.duration_minutes'],
    'negative price' => [['price' => '-5'], 'doctors.0.price'],
    'not a price' => [['price' => 'abc'], 'doctors.0.price'],
    'long note' => [['note' => str_repeat('n', 201)], 'doctors.0.note'],
    'another clinic’s doctor' => [['id' => '__stranger__'], 'doctors.0.id'],
]);

it('refuses a switched off doctor on a service and a duplicate doctor', function () {
    [$owner, $shop] = bookingClinic();
    $off = clinicDoctor($shop, [], ['is_active' => false]);
    $doctor = clinicDoctor($shop, []);
    $this->actingAs($owner);

    $this->post(route('services.store'), serviceBody([['id' => $off->id]]))->assertSessionHasErrors('doctors.0.id');
    $this->post(route('services.store'), serviceBody([['id' => $doctor->id], ['id' => $doctor->id]]))->assertSessionHasErrors('doctors.0.id');
});

it('keeps the clinic’s price on request when neither the service nor the doctor has one', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, []);
    $this->actingAs($owner)->post(route('services.store'), serviceBody([['id' => $doctor->id]], ['price' => '']))->assertSessionHasNoErrors();

    $service = inShop($shop, fn () => Service::sole());
    expect(inShop($shop, fn () => Doctor::with('services')->find($doctor->id)->priceFor($service)))->toBeNull();
});

it('flags booked visits when a service is taken away from a doctor', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [$service = clinicService($shop)]);
    $visit = clinicVisit($doctor, '2026-12-15 11:00', 30, ['service_id' => $service->id]);
    $this->actingAs($owner);

    $this->put(route('services.update', $service), serviceBody([]))->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => $visit->fresh()->attention?->value))->toBe('service_not_offered');
});

it('lets only those who manage services change who does them', function () {
    [, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [], []);
    $service = clinicService($shop);

    $this->actingAs(doctorUser($doctor))->put(route('services.update', $service), serviceBody([]))->assertForbidden();
});

it('shows each doctor’s own price on the doctors list', function () {
    [$owner, $shop] = bookingClinic();
    $doctor = clinicDoctor($shop, [$service = clinicService($shop, 30, ['price' => 5000])]);
    inShop($shop, fn () => $doctor->services()->updateExistingPivot($service->id, ['price' => 9000, 'note' => 'With X-ray']));

    $this->actingAs($owner)->get(route('doctors.index'))->assertInertia(fn (Assert $page) => $page
        ->where('doctors.0.services.0.price', 9000)->where('doctors.0.services.0.note', 'With X-ray')->where('services.0.price', 5000));
});

// --- Price in bookings ---

it('books at the doctor’s price when set and the service’s otherwise, and follows a change of service', function () {
    [$owner, $shop] = bookingClinic();
    $first = clinicService($shop, 30, ['price' => 5000]);
    $second = clinicService($shop, 30, ['price' => 6000]);
    $own = clinicDoctor($shop, [$first, $second]);
    $plain = clinicDoctor($shop, [$first]);
    inShop($shop, fn () => $own->services()->updateExistingPivot($first->id, ['price' => 9000]));
    $this->actingAs($owner);
    $book = fn (Doctor $doctor, Service $service, string $time) => $this->post(route('appointments.store'), [
        'doctor_id' => $doctor->id, 'service_id' => $service->id, 'date' => '2026-12-15', 'time' => $time, 'patient_name' => 'Mariam', 'patient_phone' => '555 12 34 56',
    ])->assertSessionHasNoErrors();

    $book($own, $first, '11:00');
    $book($plain, $first, '12:00');
    $prices = inShop($shop, fn () => Appointment::orderBy('starts_at')->pluck('price')->all());
    expect($prices)->toBe([9000, 5000]);

    $appointment = inShop($shop, fn () => Appointment::orderBy('starts_at')->first());
    $this->put(route('appointments.update', $appointment), ['service_id' => $second->id])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $appointment->fresh()->price))->toBe(6000);
});
