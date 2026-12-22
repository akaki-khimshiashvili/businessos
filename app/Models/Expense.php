<?php

namespace App\Models;

use App\Enums\ExpenseCategory;
use App\Models\Concerns\BelongsToShop;
use Database\Factories\ExpenseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Money actually spent on a day.
 *
 * @property int $id
 * @property int $shop_id
 * @property Carbon $date
 * @property ExpenseCategory $category
 * @property int $amount Tetri
 * @property string|null $note
 * @property int|null $recurring_expense_id
 * @property int|null $created_by
 * @property int|null $doctor_id
 */
#[Fillable(['shop_id', 'date', 'category', 'amount', 'note', 'recurring_expense_id', 'created_by', 'doctor_id'])]
class Expense extends Model
{
    /** @use HasFactory<ExpenseFactory> */
    use BelongsToShop, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'category' => ExpenseCategory::class,
            'amount' => 'integer',
            'doctor_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<RecurringExpense, $this>
     */
    public function recurring(): BelongsTo
    {
        return $this->belongsTo(RecurringExpense::class, 'recurring_expense_id');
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
