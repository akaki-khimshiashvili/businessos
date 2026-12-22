<?php

namespace App\Http\Requests\Clinic;

use App\Enums\TimeOffReason;
use App\Models\TimeOff;
use App\Services\Booking\ClinicTime;
use App\Support\Tenancy\CurrentShop;
use App\Support\Terms;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * One whole day the clinic is closed (a holiday, a rest day), within the current year, from today on.
 */
class StoreClosedDayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', [TimeOff::class, null]) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['nullable', Rule::enum(TimeOffReason::class)],
            'note' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $shop = app(CurrentShop::class)->get();
                $today = ClinicTime::today($shop);
                $date = $this->string('date')->toString();

                if ($date < $today) {
                    $validator->errors()->add('date', __('Choose today or a day to come.'));
                } elseif (substr($date, 0, 4) !== substr($today, 0, 4)) {
                    $validator->errors()->add('date', __('Closed days can be set for this year only.'));
                } elseif (TimeOff::query()->whereNull('doctor_id')->where('starts_at', '<=', ClinicTime::at($shop, $date))->where('ends_at', '>=', ClinicTime::at($shop, ClinicTime::addDays($date, 1)))->exists()) {
                    $validator->errors()->add('date', Terms::current()->t('The clinic is already closed on this day.'));
                }
            },
        ];
    }
}
