<?php

namespace App\Http\Requests\Settings;

use App\Enums\Plan;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        $shop = app(CurrentShop::class)->get();

        return $shop !== null && ($this->user()?->can('update', $shop) ?? false);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'plan' => ['required', Rule::enum(Plan::class)],
            'period' => ['required', Rule::in(['monthly', 'yearly'])],
        ];
    }
}
