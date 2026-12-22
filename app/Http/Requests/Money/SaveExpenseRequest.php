<?php

namespace App\Http\Requests\Money;

use App\Enums\ExpenseCategory;
use App\Http\Requests\Concerns\AuthorizesFinancials;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A one-off expense: what, how much, when.
 */
class SaveExpenseRequest extends FormRequest
{
    use AuthorizesFinancials;

    protected function prepareForValidation(): void
    {
        $this->convertAmountToTetri();

        if ($this->input('doctor_id') === '') {
            $this->merge(['doctor_id' => null]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'category' => ['required', Rule::enum(ExpenseCategory::class)],
            'date' => ['required', 'date', 'after:2000-01-01', 'before_or_equal:'.now()->addYear()->toDateString()],
            'note' => ['nullable', 'string', 'max:255'],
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
        ];
    }
}
