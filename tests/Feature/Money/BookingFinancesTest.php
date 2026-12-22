<?php

use App\Enums\AppointmentStatus;
use App\Enums\ExpenseCategory;
use App\Events\AppointmentUpdated;
use App\Models\Appointment;
use App\Models\Expense;
use App\Models\RecurringExpense;
use App\Models\Shop;
use App\Models\ShopMember;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;

/** A clinic with two doctors; "now" is Wednesday 16 December 2026, 12:00 in Tbilisi. */
function moneyClinic(): array
{
    [$owner, $shop] = bookingClinic();
    $anna = clinicDoctor($shop, [], ['name' => 'Anna']);
    $beka = clinicDoctor($shop, [], ['name' => 'Beka', 'position' => 1]);
    test()->travelTo(CarbonImmutable::parse('2026-12-16 12:00', 'Asia/Tbilisi'));

    return [$owner, $shop, $anna, $beka];
}

function moneyVisit($doctor, string $at, AppointmentStatus $status, ?int $price, array $attributes = []): Appointment
{
    return clinicVisit($doctor, $at, 30, ['status' => $status, 'price' => $price, 'service_name' => 'Check-up', ...$attributes]);
}

function moneyExpense(Shop $shop, int $amount, ?int $doctorId = null, string $date = '2026-12-10'): Expense
{
    return inShop($shop, fn (): Expense => Expense::factory()->create([
        'shop_id' => $shop->id, 'amount' => $amount, 'doctor_id' => $doctorId, 'date' => $date, 'category' => ExpenseCategory::Salaries,
    ]));
}

it('counts the business and one doctor by the status of each visit', function () {
    [$owner, $shop, $anna, $beka] = moneyClinic();
    moneyVisit($anna, '2026-12-14 10:00', AppointmentStatus::Completed, 10000);
    moneyVisit($anna, '2026-12-14 11:00', AppointmentStatus::Completed, null);
    moneyVisit($anna, '2026-12-14 12:00', AppointmentStatus::NoShow, 4000, ['patient_name' => 'Gone']);
    moneyVisit($anna, '2026-12-14 13:00', AppointmentStatus::Cancelled, 9000);
    moneyVisit($anna, '2026-12-15 10:00', AppointmentStatus::Confirmed, 3000, ['patient_name' => 'Forgotten']);
    moneyVisit($anna, '2026-12-17 10:00', AppointmentStatus::Pending, 2000);
    moneyVisit($beka, '2026-12-15 10:00', AppointmentStatus::Completed, 30000, ['service_name' => 'Whitening']);
    clinicVisit($beka, '2026-12-16 15:00', 30, ['price' => 7000, 'status' => AppointmentStatus::Pending, 'verification_expires_at' => now()->addMinutes(5)]);
    moneyVisit($beka, '2026-11-10 10:00', AppointmentStatus::Completed, 500);
    moneyExpense($shop, 2000, $anna->id);
    moneyExpense($shop, 5000);
    moneyExpense($shop, 1000, $beka->id, '2026-11-05');

    $this->actingAs($owner)->get(route('money.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Money/Bookings')
        ->where('scope.kind', 'business')
        ->has('people', 2)
        ->where('report.summary', [
            'income' => 40000, 'visits' => 3, 'averageVisit' => 20000, 'noShows' => 1, 'noShowLoss' => 4000, 'noShowRate' => 25,
            'cancelled' => 1, 'unmarked' => 1, 'unmarkedAmount' => 3000, 'expected' => 2000, 'expectedVisits' => 1, 'withoutPrice' => 1,
            'expenses' => 7000, 'profit' => 33000,
        ])
        ->where('report.previous', ['income' => 500, 'visits' => 1, 'noShowLoss' => 0, 'profit' => -500])
        ->where('report.doctors.0.name', 'Beka')
        ->where('report.doctors.0.left', 30000)
        ->where('report.doctors.1.costs', 2000)
        ->where('report.doctors.1.left', 8000)
        ->where('report.sharedCosts', 5000)
        ->where('report.expensesByCategory.0.amount', 7000)
        ->where('report.services.0', ['name' => 'Whitening', 'visits' => 1, 'income' => 30000])
        ->where('report.unmarkedVisits.0.patientName', 'Forgotten')
        ->where('report.unmarkedVisits.0.date', '2026-12-15')
        ->where('report.unmarkedVisits.0.time', '10:00')
        ->where('report.noShowVisits.0.patientName', 'Gone')
        ->has('report.series', 31));

    $this->get(route('money.doctor', $anna))->assertInertia(fn (Assert $page) => $page
        ->where('scope.kind', 'doctor')
        ->where('scope.doctor.name', 'Anna')
        ->where('report.summary.income', 10000)
        ->where('report.summary.expenses', 2000)
        ->where('report.summary.profit', 8000)
        ->where('report.doctors', null)
        ->where('report.sharedCosts', null)
        ->has('report.services', 1));
});

it('splits weeks, months and years on the business’s own clock', function () {
    [$owner, $shop, $anna] = moneyClinic();
    $shop->update(['timezone' => 'America/New_York']);
    // Tuesday 03:00 in Tbilisi is Monday 18:00 in New York.
    moneyVisit($anna, '2026-12-15 03:00', AppointmentStatus::Completed, 1000);
    // 1 December 05:00 in Tbilisi is still 30 November in New York.
    moneyVisit($anna, '2026-12-01 05:00', AppointmentStatus::Completed, 200);
    $this->actingAs($owner);

    $this->get(route('money.index', ['range' => 'week']))->assertInertia(fn (Assert $page) => $page
        ->has('report.series', 7)
        ->where('report.series.0.key', '2026-12-14')
        ->where('report.series.0.income', 1000)
        ->where('report.series.1.income', 0)
        ->where('report.series.6.isFuture', true)
        ->where('report.summary.income', 1000));

    $this->get(route('money.index'))->assertInertia(fn (Assert $page) => $page->where('report.summary.income', 1000)->where('report.previous.income', 200));

    $this->get(route('money.index', ['range' => 'year']))->assertInertia(fn (Assert $page) => $page
        ->has('report.series', 12)
        ->where('report.series.10.income', 200)
        ->where('report.series.11.income', 1000)
        ->where('report.summary.income', 1200));
});

it('shows a doctor their own income and nothing about costs or colleagues', function () {
    [, $shop, $anna, $beka] = moneyClinic();
    moneyVisit($anna, '2026-12-14 10:00', AppointmentStatus::Completed, 10000);
    moneyVisit($beka, '2026-12-14 10:00', AppointmentStatus::Completed, 30000);
    moneyExpense($shop, 2000, $anna->id);
    $this->actingAs(doctorUser($anna));

    $this->get(route('money.mine'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('scope.kind', 'mine')
        ->where('report.summary.income', 10000)
        ->where('report.summary.expenses', null)
        ->where('report.summary.profit', null)
        ->where('report.previous.profit', null)
        ->where('report.doctors', null)
        ->where('report.expensesByCategory', null)
        ->where('report.sharedCosts', null)
        ->where('report.fixedCosts', null)
        ->where('people', [])
        ->where('can.viewFinancials', false)
        ->where('can.own_money', true));

    $this->get(route('money.index'))->assertForbidden();
    $this->get(route('money.doctor', $beka))->assertForbidden();
    $this->get(route('money.doctor', $anna))->assertForbidden();
    $this->get(route('money.expenses'))->assertForbidden();
});

it('lets the owner switch a doctor’s own finances off', function () {
    [, , $anna] = moneyClinic();
    $user = doctorUser($anna);
    ShopMember::query()->where('user_id', $user->id)->update(['permissions' => ['own_money' => false]]);

    $this->actingAs($user)->get(route('money.mine'))->assertForbidden();
});

it('opens the money screens for reception only with the money switch', function () {
    [, $shop, $anna] = moneyClinic();

    $this->actingAs(staffOf($shop));
    $this->get(route('money.index'))->assertForbidden();
    $this->get(route('money.doctor', $anna))->assertForbidden();
    $this->get(route('money.mine'))->assertNotFound();

    $this->actingAs(staffWith($shop, ['money' => true]));
    $this->get(route('money.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.viewFinancials', true)->where('can.money', true));
    $this->get(route('money.doctor', $anna))->assertOk();
    $this->get(route('money.mine'))->assertRedirect(route('money.index'));
    $this->get('/money/export')->assertNotFound();
});

it('gives an owner who is also a doctor their own page with costs', function () {
    [$owner, $shop, $anna] = moneyClinic();
    $this->actingAs($owner)->get(route('money.mine'))->assertRedirect(route('money.index'));

    inShop($shop, fn () => $anna->update(['user_id' => $owner->id]));
    moneyExpense($shop, 2000, $anna->id);

    $this->get(route('money.mine'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('scope.kind', 'mine')
        ->where('report.summary.expenses', 2000)
        ->where('people.0.isMe', true));
});

it('keeps another business’s doctors out', function () {
    [$owner, $shop] = moneyClinic();
    $other = clinicDoctor(Shop::factory()->clinic()->create());

    $this->actingAs($owner)->get(route('money.doctor', $other))->assertNotFound();
    $this->post(route('money.expenses.store'), ['amount' => '10', 'category' => 'salaries', 'date' => '2026-12-10', 'doctor_id' => $other->id])
        ->assertSessionHasErrors('doctor_id');
    $this->post(route('money.recurring.store'), ['name' => 'Salary', 'amount' => '10', 'category' => 'salaries', 'frequency' => 'monthly', 'starts_on' => '2026-12-20', 'doctor_id' => $other->id])
        ->assertSessionHasErrors('doctor_id');

    expect(inShop($shop, fn () => Expense::count() + RecurringExpense::count()))->toBe(0);
});

it('files a cost under a doctor, keeps it when a repeating one is paid, and lists it', function () {
    [$owner, $shop, $anna] = moneyClinic();
    $this->actingAs($owner);

    $this->post(route('money.expenses.store'), ['amount' => '10', 'category' => 'salaries', 'date' => '2026-12-10', 'doctor_id' => ''])->assertSessionHasNoErrors();
    $this->post(route('money.recurring.store'), ['name' => 'Salary', 'amount' => '500', 'category' => 'salaries', 'frequency' => 'monthly', 'starts_on' => '2026-12-20', 'doctor_id' => $anna->id])
        ->assertSessionHasNoErrors();
    $schedule = inShop($shop, fn () => RecurringExpense::sole());
    $this->post(route('money.recurring.paid', $schedule))->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Expense::orderBy('id')->pluck('doctor_id')->all()))->toBe([null, $anna->id]);

    $this->get(route('money.expenses'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('doctors', 2)
        ->where('schedules.0.doctorName', 'Anna')
        ->where('history.data.0.doctorId', $anna->id)
        ->where('history.data.1.doctorName', null));

    $this->get(route('money.doctor', $anna))->assertInertia(fn (Assert $page) => $page->where('report.fixedCosts.monthly', 50000)->where('report.summary.expenses', 50000));
});

it('lets the owner and reception correct what a visit cost, not a doctor', function () {
    Event::fake([AppointmentUpdated::class]);
    [$owner, $shop, $anna] = moneyClinic();
    $visit = moneyVisit($anna, '2026-12-14 10:00', AppointmentStatus::Completed, 1000);
    $price = fn () => inShop($shop, fn () => Appointment::findOrFail($visit->id))->price;

    $this->actingAs($owner)->patch(route('appointments.price', $visit), ['price' => '45.50'])->assertSessionHasNoErrors();
    expect($price())->toBe(4550);
    Event::assertDispatched(AppointmentUpdated::class);

    $this->actingAs(staffOf($shop))->patch(route('appointments.price', $visit), ['price' => ''])->assertSessionHasNoErrors();
    expect($price())->toBeNull();

    $this->patch(route('appointments.price', $visit), ['price' => 'abc'])->assertSessionHasErrors('price');
    $this->patch(route('appointments.price', $visit), ['price' => '-5'])->assertSessionHasErrors('price');

    $this->actingAs(doctorUser($anna))->patch(route('appointments.price', $visit), ['price' => '1'])->assertForbidden();
    expect($price())->toBeNull();
});

it('has no money screens for an AI responder, and leaves a shop’s page as it was', function () {
    $responder = Shop::factory()->responder()->create();
    [$owner] = ownerWithShop();
    $responderOwner = User::factory()->owner($responder)->create();

    $this->actingAs($responderOwner)->get('/money')->assertNotFound();
    $this->get('/my-money')->assertNotFound();

    $this->actingAs($owner)->get('/money')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Money/Index')->has('report.summary.revenue'));
    $this->get('/my-money')->assertNotFound();
    $this->get('/money/expenses')->assertInertia(fn (Assert $page) => $page->where('doctors', []));
});

it('counts the bookings made this week and month, and who made them', function () {
    [$owner, $shop, $anna, $beka] = moneyClinic();
    // Now is Wednesday 16 December, 12:00. The visit's own day does not matter, only when it was booked.
    $made = fn ($doctor, string $at, string $source, AppointmentStatus $status = AppointmentStatus::Confirmed) => moneyVisit($doctor, '2027-01-10 11:00', $status, 5000, [
        'source' => $source, 'created_at' => CarbonImmutable::parse($at, 'Asia/Tbilisi')->setTimezone(config('app.timezone')),
    ]);
    $made($anna, '2026-12-16 09:00', 'assistant');
    $made($anna, '2026-12-14 00:10', 'online');
    $made($beka, '2026-12-13 23:50', 'staff', AppointmentStatus::Cancelled);
    $made($beka, '2026-12-09 11:00', 'assistant');
    // Later in last week, and in last month, than now is in this one: not part of the comparison.
    $made($beka, '2026-12-09 13:00', 'assistant');
    $made($anna, '2026-11-16 11:00', 'staff');
    $made($anna, '2026-11-16 13:00', 'staff');
    // Waiting for its code: not a booking yet.
    $made($anna, '2026-12-16 10:00', 'online')->forceFill(['verification_expires_at' => now()->addMinutes(5)])->save();

    $this->actingAs($owner)->get(route('money.index'))->assertInertia(fn (Assert $page) => $page
        ->where('bookings.today', 1)
        ->where('bookings.week', 2)->where('bookings.weekBefore', 1)
        ->where('bookings.month', 5)->where('bookings.monthBefore', 1)
        ->where('bookings.monthCancelled', 1)
        ->where('bookings.sources', [
            ['source' => 'assistant', 'week' => 1, 'month' => 3, 'value' => 15000],
            ['source' => 'online', 'week' => 1, 'month' => 1, 'value' => 5000],
            ['source' => 'staff', 'week' => 0, 'month' => 1, 'value' => 0],
        ]));

    $this->actingAs(doctorUser($anna))->get(route('money.mine'))->assertInertia(fn (Assert $page) => $page
        ->where('bookings.month', 2)->where('bookings.sources.0.month', 1));
});

it('shows the operators the bookings made across every business', function () {
    [, , $anna] = moneyClinic();
    moneyVisit($anna, '2026-12-20 11:00', AppointmentStatus::Confirmed, 5000, ['source' => 'assistant']);
    [, $other] = bookingClinic();
    test()->travelTo(CarbonImmutable::parse('2026-12-16 12:00', 'Asia/Tbilisi'));
    moneyVisit(clinicDoctor($other), '2026-12-20 11:00', AppointmentStatus::Confirmed, 5000, ['source' => 'online']);

    asAdmin(adminUser())->get(route('admin.overview'))->assertInertia(fn (Assert $page) => $page
        ->where('bookings.week', 2)->where('bookings.month', 2)->where('bookings.businesses', 2)
        ->where('bookings.sources.0', ['source' => 'assistant', 'week' => 1, 'month' => 1])
        ->missing('bookings.sources.0.value'));
});
