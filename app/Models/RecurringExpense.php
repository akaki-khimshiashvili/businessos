<?php

namespace App\Models;

use App\Enums\ExpenseCategory;
use App\Enums\ExpenseFrequency;
use App\Models\Concerns\BelongsToShop;
use Carbon\CarbonImmutable;
use Database\Factories\RecurringExpenseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A cost that comes back on a schedule: rent, salaries, a monthly ads budget.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $name
 * @property ExpenseCategory $category
 * @property int $amount Tetri per payment
 * @property ExpenseFrequency $frequency
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $next_due_on
 * @property CarbonImmutable|null $due_notified_on The due date the owner was last reminded about
 * @property CarbonImmutable|null $ends_on
 * @property bool $is_active
 * @property string|null $note
 * @property int|null $doctor_id
 */
#[Fillable(['shop_id', 'name', 'category', 'amount', 'frequency', 'starts_on', 'next_due_on', 'ends_on', 'is_active', 'note', 'doctor_id'])]
class RecurringExpense extends Model
{
    /** @use HasFactory<RecurringExpenseFactory> */
    use BelongsToShop, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => ExpenseCategory::class,
            'frequency' => ExpenseFrequency::class,
            'amount' => 'integer',
            'doctor_id' => 'integer',
            'starts_on' => 'immutable_date',
            'next_due_on' => 'immutable_date',
            'due_notified_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<Expense, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /**
     * Average cost per month, in tetri.
     */
    public function monthlyAmount(): int
    {
        return (int) round($this->amount * $this->frequency->monthlyFactor());
    }

    /**
     * The payment date after $date on this schedule.
     */
    public function dateAfter(CarbonImmutable $date): CarbonImmutable
    {
        return $this->frequency->next($date, $this->starts_on->day);
    }

    /**
     * The first payment date on or after $from, counting from the start date.
     */
    public function firstDueOnOrAfter(CarbonImmutable $from): CarbonImmutable
    {
        $date = $this->starts_on;

        while ($date->lt($from->startOfDay())) {
            $date = $this->dateAfter($date);
        }

        return $date;
    }

    /**
     * Payment dates from the next one up to $until, inclusive.
     *
     * @return list<CarbonImmutable>
     */
    public function dueDatesUntil(CarbonImmutable $until): array
    {
        $dates = [];
        $date = $this->next_due_on;

        while ($date->lte($until) && ($this->ends_on === null || $date->lte($this->ends_on)) && count($dates) < 60) {
            $dates[] = $date;
            $date = $this->dateAfter($date);
        }

        return $dates;
    }

    /**
     * The doctor or specialist the cost belongs to; null: the whole business.
     *
     * @return BelongsTo<Doctor, $this>
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }
}
