<?php

namespace App\Http\Requests\Clinic;

use App\Http\Requests\Concerns\NormalizesContactFields;
use App\Models\Doctor;
use App\Rules\MobileNumber;
use App\Rules\NoMarkup;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveDoctorRequest extends FormRequest
{
    use NormalizesContactFields;

    public function authorize(): bool
    {
        $doctor = $this->route('doctor');

        return $doctor instanceof Doctor
            ? ($this->user()?->can('update', $doctor) ?? false)
            : ($this->user()?->can('create', Doctor::class) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeContactFields([]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', new NoMarkup, 'max:120'],
            'specialty' => ['nullable', 'string', new NoMarkup, 'max:120'],
            'phone' => ['nullable', 'string', new MobileNumber],
            'color' => ['required', Rule::in(Doctor::COLORS)],
            'accepts_bookings' => ['boolean'],
            'daily_limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'services' => ['array'],
            'services.*.id' => ['required', 'integer', 'distinct', Rule::exists('services', 'id')->where('shop_id', app(CurrentShop::class)->id())],
            'services.*.duration_minutes' => ['nullable', 'integer', 'min:5', 'max:720'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function doctorAttributes(): array
    {
        return [
            'name' => trim((string) $this->validated('name')),
            'specialty' => $this->filled('specialty') ? trim($this->string('specialty')->toString()) : null,
            'phone' => $this->filled('phone') ? $this->string('phone')->toString() : null,
            'color' => $this->validated('color'),
            'accepts_bookings' => $this->boolean('accepts_bookings', true),
            'daily_limit' => $this->filled('daily_limit') ? $this->integer('daily_limit') : null,
        ];
    }

    /**
     * For sync(): the services they do, each with their own duration if any.
     *
     * @return array<int, array{duration_minutes: int|null}>
     */
    public function services(): array
    {
        return collect($this->validated('services', []))
            ->mapWithKeys(fn (array $service): array => [(int) $service['id'] => ['duration_minutes' => isset($service['duration_minutes']) ? (int) $service['duration_minutes'] : null]])
            ->all();
    }
}
