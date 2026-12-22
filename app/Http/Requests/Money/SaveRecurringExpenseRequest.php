<?php

namespace App\Http\Requests\Money;

use App\Enums\ExpenseCategory;
use App\Enums\ExpenseFrequency;
use App\Http\Requests\Concerns\AuthorizesFinancials;
use App\Rules\NoMarkup;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A cost that repeats: name, amount per payment, how often, from when (and optionally until when).
 */
class SaveRecurringExpenseRequest extends FormRequest
{
    use AuthorizesFinancials;

    protected function prepareForValidation(): void
    {
        $this->convertAmountToTetri();

        if ($this->input('doctor_id') === '') {
            $this->merge(['doctor_id' => null]);
        }

        if ($this->input('ends_on') === '') {
            $this->merge(['ends_on' => null]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', new NoMarkup, 'max:120'],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'category' => ['required', Rule::enum(ExpenseCategory::class)],
            'frequency' => ['required', Rule::enum(ExpenseFrequency::class)],
            'starts_on' => ['required', 'date', 'after:2000-01-01', 'before_or_equal:'.now()->addYears(2)->toDateString()],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'note' => ['nullable', 'string', 'max:1000'],
            'doctor_id' => ['bail', 'nullable', 'integer', Rule::exists('doctors', 'id')->where('shop_id', app(CurrentShop::class)->id())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'amount.integer' => __('Enter an amount like 120 or 45.50.'),
            'amount.min' => __('Enter an amount like 120 or 45.50.'),
            'ends_on.after_or_equal' => __('The end date must be after the first payment.'),
        ];
    }
}
