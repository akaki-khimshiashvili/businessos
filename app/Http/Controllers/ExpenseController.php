<?php

namespace App\Http\Controllers;

use App\Http\Requests\Money\MarkRecurringPaidRequest;
use App\Http\Requests\Money\SaveExpenseRequest;
use App\Http\Requests\Money\SaveRecurringExpenseRequest;
use App\Models\Doctor;
use App\Models\Expense;
use App\Models\RecurringExpense;
use App\Services\Money\ExpenseSchedule;
use App\Services\Money\FinanceReport;
use App\Support\Dates;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Expenses: one-off spending plus recurring schedules (rent, salaries, ads) with their next payment dates.
 * Owner-only. Records of other shops are invisible through the tenant scope (404 on binding).
 */
class ExpenseController extends Controller
{
    private const UPCOMING_DAYS = 30;

    public function __construct(private CurrentShop $currentShop) {}

    public function index(FinanceReport $report): Response
    {
        $this->authorizeFinancials();

        $today = CarbonImmutable::today();
        $locale = app()->getLocale();
        $horizon = $today->addDays(self::UPCOMING_DAYS);

        $schedules = RecurringExpense::query()->with('doctor:id,name')->orderByDesc('is_active')->orderBy('next_due_on')->orderBy('id')->get();
        $active = $schedules->where('is_active', true);

        $upcoming = $active
            ->flatMap(fn (RecurringExpense $schedule) => collect($schedule->dueDatesUntil($horizon))->map(fn (CarbonImmutable $date): array => [
                'scheduleId' => $schedule->id,
                'name' => $schedule->name,
                'category' => $schedule->category->value,
                'amount' => $schedule->amount,
                'iso' => $date->toDateString(),
                'date' => $date->locale($locale)->translatedFormat('D, j M'),
                'daysLeft' => (int) $today->diffInDays($date, false),
            ]))
            ->sortBy('iso')
            ->values();

        $monthStart = $today->startOfMonth();
        $spentThisMonth = (int) Expense::query()->whereBetween('date', [$monthStart->toDateString(), $today->endOfMonth()->toDateString()])->sum('amount');
        $spentLastMonth = (int) Expense::query()->whereBetween('date', [$monthStart->subMonth()->toDateString(), $monthStart->subDay()->toDateString()])->sum('amount');

        $history = Expense::query()
            ->with('recurring:id,name', 'doctor:id,name')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate(30)
            ->through(fn (Expense $expense): array => [
                'id' => $expense->id,
                'date' => $expense->date->locale($locale)->translatedFormat('j M Y'),
                'iso' => $expense->date->toDateString(),
                'month' => Dates::monthYear($expense->date),
                'category' => $expense->category->value,
                'amount' => $expense->amount,
                'amountInput' => Money::toInput($expense->amount),
                'note' => $expense->note,
                'fromSchedule' => $expense->recurring_expense_id !== null,
                'doctorId' => $expense->doctor_id,
                'doctorName' => $expense->doctor?->name,
            ]);

        return Inertia::render('Money/Expenses', [
            'summary' => [
                'spentThisMonth' => $spentThisMonth,
                'spentLastMonth' => $spentLastMonth,
                'monthlyFixed' => (int) $active->sum(fn (RecurringExpense $schedule): int => $schedule->monthlyAmount()),
                'yearlyFixed' => (int) round($active->sum(fn (RecurringExpense $schedule): float => $schedule->amount * $schedule->frequency->monthlyFactor() * 12)),
                'dueNext30Days' => (int) $upcoming->sum('amount'),
                'overdue' => $upcoming->where('daysLeft', '<', 0)->count(),
                'monthName' => Dates::monthName($today),
            ],
            'next' => $upcoming->first(),
            'upcoming' => $upcoming->take(8)->all(),
            'schedules' => $schedules->map(fn (RecurringExpense $schedule): array => [
                'id' => $schedule->id,
                'name' => $schedule->name,
                'category' => $schedule->category->value,
                'amount' => $schedule->amount,
                'amountInput' => Money::toInput($schedule->amount),
                'frequency' => $schedule->frequency->value,
                'monthlyAmount' => $schedule->monthlyAmount(),
                'startsOn' => $schedule->starts_on->toDateString(),
                'endsOn' => $schedule->ends_on?->toDateString(),
                'nextDueOn' => $schedule->next_due_on->toDateString(),
                'nextDueLabel' => $schedule->next_due_on->locale($locale)->translatedFormat('j F'),
                'daysLeft' => (int) $today->diffInDays($schedule->next_due_on, false),
                'isActive' => $schedule->is_active,
                'note' => $schedule->note,
                'doctorId' => $schedule->doctor_id,
                'doctorName' => $schedule->doctor?->name,
            ])->values()->all(),
            'byCategory' => $report->expensesByCategory($monthStart, $today->endOfMonth()),
            'history' => Inertia::scroll($history),
            'today' => $today->toDateString(),
            // Who a cost can belong to; a shop has no such people.
            'doctors' => $this->currentShop->get()->hasBookings()
                ? Doctor::query()->orderBy('position')->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Doctor $doctor): array => ['id' => $doctor->id, 'name' => $doctor->name])->all()
                : [],
        ]);
    }

    public function store(SaveExpenseRequest $request): RedirectResponse
    {
        Expense::create([...$request->validated(), 'created_by' => $request->user()?->id]);

        Inertia::flash('success', __('Expense saved.'));

        return back();
    }

    public function update(SaveExpenseRequest $request, Expense $expense): RedirectResponse
    {
        $expense->update($request->validated());

        Inertia::flash('success', __('Saved.'));

        return back();
    }

    public function destroy(Expense $expense): RedirectResponse
    {
        $this->authorizeFinancials();

        $expense->delete();

        Inertia::flash('success', __('Expense deleted.'));

        return back();
    }

    public function storeRecurring(SaveRecurringExpenseRequest $request, ExpenseSchedule $schedules): RedirectResponse
    {
        $schedule = $schedules->create($request->validated(), CarbonImmutable::today());

        Inertia::flash('success', __(':name added. Next payment: :date.', [
            'name' => $schedule->name,
            'date' => $schedule->next_due_on->locale(app()->getLocale())->translatedFormat('j F'),
        ]));

        return back();
    }

    public function updateRecurring(SaveRecurringExpenseRequest $request, RecurringExpense $recurringExpense, ExpenseSchedule $schedules): RedirectResponse
    {
        $schedules->update($recurringExpense, $request->validated(), CarbonImmutable::today());

        Inertia::flash('success', __('Saved.'));

        return back();
    }

    public function destroyRecurring(RecurringExpense $recurringExpense): RedirectResponse
    {
        $this->authorizeFinancials();

        // Past payments stay in the history; they just lose the link to the schedule.
        $recurringExpense->delete();

        Inertia::flash('success', __(':name deleted.', ['name' => $recurringExpense->name]));

        return back();
    }

    public function markPaid(MarkRecurringPaidRequest $request, RecurringExpense $recurringExpense, ExpenseSchedule $schedules): RedirectResponse
    {
        abort_unless($recurringExpense->is_active, 422);

        $schedules->markPaid($recurringExpense, $request->user(), $request->amount(), $request->paidOn(), CarbonImmutable::today());

        // Paying the last instalment ends the schedule, so read its state back after the payment.
        $updated = $recurringExpense->fresh();

        Inertia::flash('success', $updated?->is_active
            ? __('Paid. Next payment: :date.', ['date' => $updated->next_due_on->locale(app()->getLocale())->translatedFormat('j F')])
            : __('Paid. That was the last payment.'));

        return back();
    }

    public function skip(RecurringExpense $recurringExpense, ExpenseSchedule $schedules): RedirectResponse
    {
        $this->authorizeFinancials();
        abort_unless($recurringExpense->is_active, 422);

        $schedules->skip($recurringExpense);

        Inertia::flash('success', __('Skipped. Next payment: :date.', ['date' => $recurringExpense->next_due_on->locale(app()->getLocale())->translatedFormat('j F')]));

        return back();
    }

    private function authorizeFinancials(): void
    {
        Gate::authorize('viewFinancials', $this->currentShop->get());
    }
}
