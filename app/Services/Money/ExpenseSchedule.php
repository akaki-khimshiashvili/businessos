<?php

namespace App\Services\Money;

use App\Models\Expense;
use App\Models\RecurringExpense;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Keeps recurring expenses on schedule: works out the next payment date, records payments and skips.
 */
class ExpenseSchedule
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes, CarbonImmutable $today): RecurringExpense
    {
        $schedule = new RecurringExpense($attributes);
        $schedule->is_active = true;
        $this->reschedule($schedule, $today);
        $schedule->save();

        return $schedule;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(RecurringExpense $schedule, array $attributes, CarbonImmutable $today): RecurringExpense
    {
        $schedule->fill($attributes);

        // A new start date or frequency moves the whole schedule; the amount or name alone doesn't.
        if ($schedule->isDirty(['starts_on', 'frequency', 'ends_on'])) {
            $schedule->is_active = true;
            $this->reschedule($schedule, $today);
        }

        $schedule->save();

        return $schedule;
    }

    /**
     * Record the current payment as spent and move the schedule to the next date.
     */
    public function markPaid(RecurringExpense $schedule, ?User $by, ?int $amount, ?CarbonImmutable $paidOn, CarbonImmutable $today): Expense
    {
        return DB::transaction(function () use ($schedule, $by, $amount, $paidOn, $today): Expense {
            $expense = $schedule->payments()->create([
                'date' => ($paidOn ?? $today)->toDateString(),
                'category' => $schedule->category,
                'amount' => $amount ?? $schedule->amount,
                'note' => $schedule->name,
                'created_by' => $by?->id,
                'doctor_id' => $schedule->doctor_id,
            ]);

            $this->advance($schedule);

            return $expense;
        });
    }

    /**
     * Move to the next date without recording a payment (e.g. ads paused this month).
     */
    public function skip(RecurringExpense $schedule): void
    {
        $this->advance($schedule);
    }

    private function advance(RecurringExpense $schedule): void
    {
        $schedule->next_due_on = $schedule->dateAfter($schedule->next_due_on);

        if ($schedule->ends_on !== null && $schedule->next_due_on->gt($schedule->ends_on)) {
            $schedule->is_active = false;
        }

        $schedule->save();
    }

    /**
     * Payments before today are assumed already handled, so the next one is the first date from today on.
     */
    private function reschedule(RecurringExpense $schedule, CarbonImmutable $today): void
    {
        $schedule->next_due_on = $schedule->firstDueOnOrAfter($today);

        if ($schedule->ends_on !== null && $schedule->next_due_on->gt($schedule->ends_on)) {
            $schedule->is_active = false;
        }
    }
}
