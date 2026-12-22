<?php

namespace App\Http\Requests\Clinic;

use App\Rules\WorkingHours;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveBookingSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', app(CurrentShop::class)->get()) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'enabled' => ['sometimes', 'boolean'],
            'doctors_set_prices' => ['sometimes', 'boolean'],
            'sms_enabled' => ['sometimes', 'boolean'],
            'booking_slug' => ['sometimes', 'nullable', 'string', 'max:60'],
            'booking_page_enabled' => ['sometimes', 'boolean'],
            'days_ahead' => ['sometimes', 'required', 'integer', 'min:0', 'max:'.BookingRules::MAX_DAYS_AHEAD],
            'min_notice_minutes' => ['sometimes', 'required', 'integer', 'min:0', 'max:43200'],
            'slot_step_minutes' => ['sometimes', 'required', Rule::in(BookingRules::SLOT_STEPS)],
            'buffer_minutes' => ['sometimes', 'required', 'integer', 'min:0', 'max:240'],
            'confirmation' => ['sometimes', 'required', Rule::in(BookingRules::CONFIRMATIONS)],
            'assignment' => ['sometimes', 'required', Rule::in(BookingRules::ASSIGNMENTS)],
            'max_upcoming_per_patient' => ['sometimes', 'required', 'integer', 'min:1', 'max:20'],
            'cancel_notice_hours' => ['sometimes', 'required', 'integer', 'min:0', 'max:720'],
            'sick_policy' => ['sometimes', 'required', Rule::in(BookingRules::SICK_POLICIES)],
            'hours' => ['sometimes', 'array', 'max:42', new WorkingHours],
        ];
    }
}
