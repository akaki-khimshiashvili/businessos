<?php

namespace App\Http\Requests\Money;

use App\Http\Requests\Concerns\AuthorizesFinancials;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Record a scheduled payment. Amount and date default to the schedule's amount and today.
 */
class MarkRecurringPaidRequest extends FormRequest
{
    use AuthorizesFinancials;

    protected function prepareForValidation(): void
    {
        $this->convertAmountToTetri();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'amount' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'date' => ['nullable', 'date', 'after:2000-01-01', 'before_or_equal:'.now()->addMonth()->toDateString()],
        ];
    }

    public function amount(): ?int
    {
        return $this->filled('amount') ? (int) $this->input('amount') : null;
    }

    public function paidOn(): ?CarbonImmutable
    {
        return $this->filled('date') ? CarbonImmutable::parse($this->string('date')->toString()) : null;
    }
}
