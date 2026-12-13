<?php

namespace App\Http\Requests\Clinic;

use App\Enums\TimeOffReason;
use App\Models\TimeOff;
use App\Services\Booking\ClinicTime;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Time off for a doctor, or (no doctor) the whole clinic. Without times it covers whole days.
 */
class StoreTimeOffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', [TimeOff::class, $this->filled('doctor_id') ? $this->integer('doctor_id') : null]) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'doctor_id' => ['nullable', 'integer', Rule::exists('doctors', 'id')->where('shop_id', app(CurrentShop::class)->id())],
            'reason' => ['required', Rule::enum(TimeOffReason::class)],
            'note' => ['nullable', 'string', 'max:200'],
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date', 'before:+2 years'],
            'from_time' => ['nullable', 'required_with:to_time', 'date_format:H:i'],
            'to_time' => ['nullable', 'required_with:from_time', 'date_format:H:i'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isEmpty() && $this->endsAt()->lte($this->startsAt())) {
                    $validator->errors()->add('to_time', __('The end must be after the start.'));
                }
            },
        ];
    }

    public function startsAt(): CarbonImmutable
    {
        return ClinicTime::at(app(CurrentShop::class)->get(), $this->string('from_date')->toString(), $this->filled('from_time') ? $this->string('from_time')->toString() : '00:00');
    }

    public function endsAt(): CarbonImmutable
    {
        $shop = app(CurrentShop::class)->get();
        $date = $this->string('to_date')->toString();

        return $this->filled('to_time')
            ? ClinicTime::at($shop, $date, $this->string('to_time')->toString())
            : ClinicTime::at($shop, ClinicTime::addDays($date, 1));
    }
}
