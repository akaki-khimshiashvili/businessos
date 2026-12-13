<?php

namespace App\Http\Requests\Clinic;

use App\Models\Doctor;
use App\Rules\WorkingHours;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A doctor's whole week (empty: follow the clinic's hours), or one date's own hours (empty ranges: back to the week's).
 */
class SaveHoursRequest extends FormRequest
{
    public function authorize(): bool
    {
        $doctor = $this->route('doctor');

        return $doctor instanceof Doctor && ($this->user()?->can('update', $doctor) ?? false);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->routeIs('doctors.dates.store')
            ? ['date' => ['required', 'date_format:Y-m-d', 'after_or_equal:yesterday'], 'ranges' => ['present', 'array', 'max:6', new WorkingHours(withWeekday: false)]]
            : ['hours' => ['present', 'array', 'max:42', new WorkingHours]];
    }
}
