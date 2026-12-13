<?php

namespace App\Http\Requests\Clinic;

use App\Models\Appointment;
use App\Services\Booking\ClinicTime;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApplyReassignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Appointment::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'max:200'],
            'items.*.appointment_id' => ['required', 'integer', 'distinct'],
            'items.*.action' => ['required', Rule::in(['move', 'reschedule'])],
            'items.*.doctor_id' => ['required', 'integer', Rule::exists('doctors', 'id')->where('shop_id', app(CurrentShop::class)->id())],
            'items.*.date' => ['required_if:items.*.action,reschedule', 'nullable', 'date_format:Y-m-d'],
            'items.*.time' => ['required_if:items.*.action,reschedule', 'nullable', 'date_format:H:i'],
        ];
    }

    /**
     * For ReassignmentPlanner::apply().
     *
     * @return list<array<string, mixed>>
     */
    public function items(): array
    {
        $shop = app(CurrentShop::class)->get();

        return array_values(array_map(fn (array $item): array => [
            'appointment_id' => (int) $item['appointment_id'],
            'action' => $item['action'],
            'doctor_id' => (int) $item['doctor_id'],
            'starts_at' => isset($item['date'], $item['time']) ? ClinicTime::at($shop, $item['date'], $item['time']) : null,
        ], $this->validated('items')));
    }
}
