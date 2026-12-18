<?php

namespace App\Http\Requests\Clinic;

use App\Models\Doctor;
use App\Models\Service;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Which of the clinic's active services a doctor does, each with their own time and note (and price, where the clinic lets
 * doctors set prices). A doctor never creates or deletes services.
 */
class SaveDoctorServicesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $doctor = $this->route('doctor');

        return $doctor instanceof Doctor && ($this->user()?->can('manageServices', $doctor) ?? false);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'services' => ['present', 'array'],
            'services.*.id' => ['required', 'integer', 'distinct', Rule::exists('services', 'id')->where('shop_id', app(CurrentShop::class)->id())],
            'services.*.duration_minutes' => ['nullable', 'integer', 'min:5', 'max:480', 'multiple_of:5'],
            'services.*.price' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'services.*.note' => ['nullable', 'string', 'max:200'],
            'confirm' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Whether this person may set the doctor's own prices: the owner (or reception allowed to change doctors) always, the
     * doctor only when the clinic switched "Doctors set their own prices" on.
     */
    public function mayPrice(): bool
    {
        $doctor = $this->route('doctor');
        $own = $doctor instanceof Doctor && $doctor->user_id === $this->user()?->id && ! app(CurrentShop::class)->isOwner();

        return ! $own || BookingRules::for(app(CurrentShop::class)->get())->doctorsSetPrices;
    }

    /**
     * The chosen links by service id; a price is only taken when this person may set prices, else null (kept as it was).
     *
     * @return array<int, array{duration_minutes: int|null, price: int|null, note: string|null, has_price: bool}>
     */
    public function links(): array
    {
        $mayPrice = $this->mayPrice();

        return collect((array) $this->validated('services', []))->mapWithKeys(fn (array $row): array => [(int) $row['id'] => [
            'duration_minutes' => isset($row['duration_minutes']) ? (int) $row['duration_minutes'] : null,
            'price' => $mayPrice && isset($row['price']) ? (int) $row['price'] : null,
            'note' => isset($row['note']) && trim((string) $row['note']) !== '' ? trim((string) $row['note']) : null,
            'has_price' => $mayPrice,
        ]])->all();
    }

    /**
     * Only active services can be newly chosen; the rest of the clinic's list stays as it is.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator): void {
            $doctor = $this->route('doctor');
            $ids = collect((array) $this->input('services', []))->pluck('id')->filter()->map(fn ($id): int => (int) $id);
            $inactive = Service::query()->whereIn('id', $ids)->where('is_active', false)->pluck('id');
            $already = $doctor instanceof Doctor ? $doctor->services()->pluck('services.id') : collect();

            if ($inactive->diff($already)->isNotEmpty()) {
                $validator->errors()->add('services', __('This service is switched off.'));
            }
        });
    }
}
