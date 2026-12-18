<?php

namespace App\Http\Requests\Clinic;

use App\Models\Doctor;
use App\Rules\ScheduleIntervals;
use App\Support\BookingRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A doctor's own calendar settings: their weekly hours, whether they follow the clinic's, and their booking preferences
 * (empty: the clinic's rule). Or, on the exceptions route, the hours of one date. Sent again with `confirm` once the doctor
 * has seen how many booked visits no longer fit.
 */
class SaveScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $doctor = $this->route('doctor');

        return $doctor instanceof Doctor && ($this->user()?->can('manageSchedule', $doctor) ?? false);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        if ($this->routeIs('doctors.exceptions.store')) {
            return [
                'date' => ['required', 'date_format:Y-m-d'],
                'ranges' => ['present', 'array', 'max:'.ScheduleIntervals::MAX_PER_DAY, new ScheduleIntervals(withWeekday: false)],
                'confirm' => ['boolean'],
            ];
        }

        return [
            'uses_clinic_hours' => ['required', 'boolean'],
            'hours' => ['present', 'array', 'max:'.(7 * ScheduleIntervals::MAX_PER_DAY), new ScheduleIntervals],
            'slot_step_minutes' => ['nullable', 'integer', Rule::in(BookingRules::SLOT_STEPS)],
            'buffer_minutes' => ['nullable', 'integer', 'min:0', 'max:60'],
            'min_notice_minutes' => ['nullable', 'integer', 'min:0', 'max:43200'],
            'days_ahead' => ['nullable', 'integer', 'min:0', 'max:'.BookingRules::MAX_DAYS_AHEAD],
            'daily_limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'confirm' => ['boolean'],
        ];
    }

    /**
     * The preferences as saved: blank means "the clinic's rule".
     *
     * @return array<string, int|null>
     */
    public function preferences(): array
    {
        $value = fn (string $key): ?int => $this->filled($key) ? $this->integer($key) : null;

        return [
            'slot_step_minutes' => $value('slot_step_minutes'),
            'buffer_minutes' => $value('buffer_minutes'),
            'min_notice_minutes' => $value('min_notice_minutes'),
            'days_ahead' => $value('days_ahead'),
            'daily_limit' => $value('daily_limit'),
        ];
    }
}
