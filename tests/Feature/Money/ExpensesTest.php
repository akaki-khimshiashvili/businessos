<?php

use App\Enums\ExpenseCategory;
use App\Enums\ExpenseFrequency;
use App\Models\Expense;
use App\Models\RecurringExpense;
use App\Models\Scopes\ShopScope;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Carbon::setTestNow('2026-11-21 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('records a one-off expense in tetri', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/money/expenses', ['amount' => '125,50', 'category' => 'packaging', 'date' => '2026-11-20', 'note' => 'ყუთები'])
        ->assertSessionHasNoErrors();

    $expense = inShop($shop, fn () => Expense::sole());

    expect($expense)->amount->toBe(12550)->category->toBe(ExpenseCategory::Packaging)
        ->and($expense->date->toDateString())->toBe('2026-11-20')
        ->and($expense->created_by)->toBe($owner->id);
});

it('works out the next payment from the start date when adding a repeating cost', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/money/recurring', [
        'name' => 'საწყობის ქირა', 'amount' => '650', 'category' => 'rent', 'frequency' => 'monthly', 'starts_on' => '2026-06-05',
    ])->assertSessionHasNoErrors();

    $schedule = inShop($shop, fn () => RecurringExpense::sole());

    expect($schedule->next_due_on->toDateString())->toBe('2026-12-05')
        ->and($schedule->monthlyAmount())->toBe(65000)
        ->and($schedule->is_active)->toBeTrue();
});

it('marks a payment as paid: saves the expense and moves to the next date', function () {
    [$owner, $shop] = ownerWithShop();
    $schedule = inShop($shop, fn () => RecurringExpense::factory()->create([
        'shop_id' => $shop->id, 'amount' => 12000, 'category' => ExpenseCategory::Ads,
        'frequency' => ExpenseFrequency::Weekly, 'starts_on' => '2026-11-02', 'next_due_on' => '2026-11-23',
    ]));

    $this->actingAs($owner)->post("/money/recurring/{$schedule->id}/paid")->assertSessionHasNoErrors();
    $this->actingAs($owner)->post("/money/recurring/{$schedule->id}/paid", ['amount' => '99'])->assertSessionHasNoErrors();

    $payments = inShop($shop, fn () => Expense::orderBy('id')->get());

    expect($schedule->fresh()->next_due_on->toDateString())->toBe('2026-12-07')
        ->and($payments->pluck('amount')->all())->toBe([12000, 9900])
        ->and($payments->every(fn (Expense $expense) => $expense->recurring_expense_id === $schedule->id && $expense->category === ExpenseCategory::Ads))->toBeTrue();
});

it('skips a payment without recording it', function () {
    [$owner, $shop] = ownerWithShop();
    $schedule = inShop($shop, fn () => RecurringExpense::factory()->create(['shop_id' => $shop->id, 'starts_on' => '2026-01-10', 'next_due_on' => '2026-12-10']));

    $this->actingAs($owner)->post("/money/recurring/{$schedule->id}/skip")->assertSessionHasNoErrors();

    expect($schedule->fresh()->next_due_on->toDateString())->toBe('2027-01-10')
        ->and(inShop($shop, fn () => Expense::count()))->toBe(0);
});

it('ends a schedule after its last payment', function () {
    [$owner, $shop] = ownerWithShop();
    $schedule = inShop($shop, fn () => RecurringExpense::factory()->create([
        'shop_id' => $shop->id, 'starts_on' => '2026-10-01', 'next_due_on' => '2026-12-01', 'ends_on' => '2026-12-31',
    ]));

    $this->actingAs($owner)->post("/money/recurring/{$schedule->id}/paid");

    expect($schedule->fresh()->is_active)->toBeFalse();
    $this->actingAs($owner)->post("/money/recurring/{$schedule->id}/paid")->assertStatus(422);
});

it('validates amounts and dates', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/money/expenses', ['amount' => 'ბევრი', 'category' => 'cars', 'date' => 'yesterday?'])
        ->assertSessionHasErrors(['amount', 'category', 'date']);

    $this->actingAs($owner)->post('/money/recurring', [
        'name' => '', 'amount' => '0', 'category' => 'rent', 'frequency' => 'daily', 'starts_on' => '2026-11-10', 'ends_on' => '2026-11-01',
    ])->assertSessionHasErrors(['name', 'amount', 'frequency', 'ends_on']);
});

it('summarises fixed costs, what is due and what is overdue', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, function () use ($shop) {
        RecurringExpense::factory()->create(['shop_id' => $shop->id, 'name' => 'Rent', 'amount' => 60000, 'starts_on' => '2026-05-25', 'next_due_on' => '2026-11-25']);
        RecurringExpense::factory()->create(['shop_id' => $shop->id, 'name' => 'Internet', 'amount' => 5500, 'starts_on' => '2026-05-19', 'next_due_on' => '2026-11-19']);
        RecurringExpense::factory()->create(['shop_id' => $shop->id, 'name' => 'Domain', 'amount' => 12000, 'frequency' => ExpenseFrequency::Yearly, 'starts_on' => '2026-03-01', 'next_due_on' => '2027-03-01']);
        Expense::factory()->create(['shop_id' => $shop->id, 'date' => '2026-11-03', 'amount' => 20000, 'category' => ExpenseCategory::Packaging]);
        Expense::factory()->create(['shop_id' => $shop->id, 'date' => '2026-10-03', 'amount' => 10000, 'category' => ExpenseCategory::Packaging]);
    });

    $this->actingAs($owner)->get('/money/expenses')->assertInertia(fn (Assert $page) => $page
        ->component('Money/Expenses')
        ->where('summary.spentThisMonth', 20000)
        ->where('summary.spentLastMonth', 10000)
        ->where('summary.monthlyFixed', 60000 + 5500 + 1000)
        // Internet (overdue, 19 Nov) + rent 25 Nov + internet 19 Dec — the yearly domain is outside 30 days.
        ->where('summary.dueNext30Days', 5500 + 60000 + 5500)
        ->where('summary.overdue', 1)
        ->where('next.name', 'Internet')
        ->where('next.daysLeft', -2)
        ->has('upcoming', 3)
        ->has('schedules', 3)
        ->has('history.data', 2));
});

it('keeps staff out of expenses entirely', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $schedule = inShop($shop, fn () => RecurringExpense::factory()->create(['shop_id' => $shop->id]));

    $this->actingAs($staff)->get('/money/expenses')->assertForbidden();
    $this->actingAs($staff)->post('/money/expenses', ['amount' => '10', 'category' => 'other', 'date' => '2026-11-20'])->assertForbidden();
    $this->actingAs($staff)->post('/money/recurring', ['name' => 'x', 'amount' => '10', 'category' => 'rent', 'frequency' => 'monthly', 'starts_on' => '2026-11-20'])->assertForbidden();
    $this->actingAs($staff)->post("/money/recurring/{$schedule->id}/paid")->assertForbidden();
    $this->actingAs($staff)->delete("/money/recurring/{$schedule->id}")->assertForbidden();
});

it('never shows or changes another shop’s expenses', function () {
    [$ownerA] = ownerWithShop();
    [, $shopB] = ownerWithShop();
    $expenseB = inShop($shopB, fn () => Expense::factory()->create(['shop_id' => $shopB->id, 'amount' => 77700]));
    $scheduleB = inShop($shopB, fn () => RecurringExpense::factory()->create(['shop_id' => $shopB->id]));
    app(CurrentShop::class)->clear();

    $this->actingAs($ownerA)->get('/money/expenses')->assertInertia(fn (Assert $page) => $page->has('history.data', 0)->has('schedules', 0));
    $this->actingAs($ownerA)->put("/money/expenses/{$expenseB->id}", ['amount' => '1', 'category' => 'other', 'date' => '2026-11-20'])->assertNotFound();
    $this->actingAs($ownerA)->delete("/money/expenses/{$expenseB->id}")->assertNotFound();
    $this->actingAs($ownerA)->post("/money/recurring/{$scheduleB->id}/paid")->assertNotFound();
    $this->actingAs($ownerA)->delete("/money/recurring/{$scheduleB->id}")->assertNotFound();

    expect(Expense::withoutGlobalScope(ShopScope::class)->find($expenseB->id)->amount)->toBe(77700)
        ->and(RecurringExpense::withoutGlobalScope(ShopScope::class)->whereKey($scheduleB->id)->exists())->toBeTrue();
});
