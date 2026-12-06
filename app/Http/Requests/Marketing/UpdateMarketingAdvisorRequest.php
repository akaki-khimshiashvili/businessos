<?php

namespace App\Http\Requests\Marketing;

use App\Enums\MarketingGoal;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * The owner's marketing goal, monthly ad budget and a note for the advisor.
 */
class UpdateMarketingAdvisorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manageAds', app(CurrentShop::class)->get());
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'goal' => ['nullable', 'string', Rule::in(MarketingGoal::values())],
            'budget' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'note' => ['nullable', 'string', 'max:300'],
        ];
    }
}
