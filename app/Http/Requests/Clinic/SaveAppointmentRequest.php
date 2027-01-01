<?php

namespace App\Http\Requests\Clinic;

use App\Http\Requests\Concerns\NormalizesContactFields;
use App\Models\Appointment;
use App\Rules\MobileNumber;
use App\Rules\NoMarkup;
use App\Services\Booking\ClinicTime;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Book a visit, or change one (then only the given fields change).
 */
class SaveAppointmentRequest extends FormRequest
{
    use NormalizesContactFields;

    public function authorize(): bool
    {
        $appointment = $this->route('appointment');

        return $appointment instanceof Appointment
            ? ($this->user()?->can('update', $appointment) ?? false)
            : ($this->user()?->can('create', Appointment::class) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeContactFields([], ['patient_phone']);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $editing = $this->route('appointment') instanceof Appointment;
        $shopId = app(CurrentShop::class)->id();
        $sometimes = $editing ? ['sometimes'] : [];

        return [
            'doctor_id' => [...$sometimes, 'required', 'integer', Rule::exists('doctors', 'id')->where('shop_id', $shopId)],
            'service_id' => ['nullable', 'integer', Rule::exists('services', 'id')->where('shop_id', $shopId)],
            'date' => [$editing ? 'required_with:time' : 'required', 'date_format:Y-m-d'],
            'time' => [$editing ? 'required_with:date' : 'required', 'date_format:H:i'],
            'duration_minutes' => ['nullable', 'integer', 'min:5', 'max:720'],
            'patient_name' => [...$sometimes, 'required', 'string', new NoMarkup, 'max:120', 'not_regex:/[\[\]()<>`\\\\]/'],
            'patient_phone' => ['nullable', 'string', new MobileNumber],
            'note' => ['nullable', 'string', 'max:1000'],
            'chat_conversation_id' => ['nullable', 'integer', Rule::exists('chat_conversations', 'id')->where('shop_id', $shopId)],
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('shop_id', $shopId)],
            'force' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['patient_name.not_regex' => __('The name cannot contain links, email addresses, brackets or other symbols.')];
    }

    public function startsAt(): ?CarbonImmutable
    {
        return $this->filled(['date', 'time'])
            ? ClinicTime::at(app(CurrentShop::class)->get(), $this->string('date')->toString(), $this->string('time')->toString())
            : null;
    }
}
