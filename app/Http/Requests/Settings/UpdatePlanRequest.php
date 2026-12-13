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
            // Only the plans of this business's type: a shop cannot buy a clinic plan, nor the other way round.
            'plan' => ['required', Rule::enum(Plan::class)->only(Plan::forType(app(CurrentShop::class)->get()->business_type))],
            'period' => ['required', Rule::in(['monthly', 'yearly'])],
        ];
    }
}
