<?php

namespace App\Http\Requests\Services;

use App\Models\Service;
use App\Rules\NoMarkup;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Create or change a service. The price arrives as typed text and is stored in minor units; empty means "on request".
 */
class SaveServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $service = $this->route('service');

        return $service instanceof Service
            ? ($this->user()?->can('update', $service) ?? false)
            : ($this->user()?->can('create', Service::class) ?? false);
    }

    protected function prepareForValidation(): void
    {
        if ($this->isResponder()) {
            $this->merge(['category' => null, 'price' => null, 'sale_price' => null, 'price_from' => false]);

            return;
        }

        $price = $this->input('price');

        if (is_string($price)) {
            $this->merge(['price' => trim($price) === '' ? null : (Money::parse($price) ?? $price)]);
        }

        $sale = $this->input('sale_price');

        if (is_string($sale)) {
            $this->merge(['sale_price' => trim($sale) === '' ? null : (Money::parse($sale) ?? $sale)]);
        }

        // Each doctor's own price arrives as typed text, like the service's.
        $doctors = $this->input('doctors');

        if (is_array($doctors)) {
            $this->merge(['doctors' => array_values(array_map(function (mixed $row): mixed {
                if (is_array($row) && is_string($row['price'] ?? null)) {
                    $row['price'] = trim($row['price']) === '' ? null : (Money::parse($row['price']) ?? $row['price']);
                }

                return $row;
            }, $doctors))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', new NoMarkup, 'max:160'],
            'category' => ['nullable', 'string', new NoMarkup, 'max:60'],
            'description' => ['nullable', 'string', 'max:1000'],
            'price' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'price_from' => ['boolean'],
            'sale_price' => ['nullable', 'integer', 'min:0', function (string $attribute, mixed $value, Closure $fail): void {
                $price = $this->input('price');

                if (! is_int($price) || (int) $value >= $price) {
                    $fail(__('The sale price must be lower than the price.'));
                }
            }],
            'duration_minutes' => [$this->isResponder() ? 'nullable' : 'required', 'integer', 'min:5', 'max:720'],
            'is_active' => ['boolean'],
            // Only a group of services sends this: the services inside it. Groups do not hold groups.
            'items' => ['sometimes', 'array', 'min:2', 'max:10', function (string $attribute, mixed $value, Closure $fail): void {
                $service = $this->route('service');

                // A service already inside a group cannot become a group itself.
                if ($service instanceof Service && DB::table('service_group_items')->where('service_id', $service->id)->exists()) {
                    $fail(__('This service is part of a group, so it cannot be a group itself.'));
                }
            }],
            'items.*' => ['required', 'integer', 'distinct', Rule::exists('services', 'id')->where('shop_id', app(CurrentShop::class)->id()), function (string $attribute, mixed $value, Closure $fail): void {
                $service = $this->route('service');

                if (($service instanceof Service && (int) $value === $service->id) || DB::table('service_group_items')->where('group_id', (int) $value)->exists()) {
                    $fail(__('A group cannot be put inside a group.'));
                }
            }],
            // Who does the service, with their own time, price and note. Left out: the doctors stay as they are.
            'doctors' => ['sometimes', 'array', 'max:100'],
            'doctors.*.id' => ['required', 'integer', 'distinct', Rule::exists('doctors', 'id')->where('shop_id', app(CurrentShop::class)->id())->where('is_active', true)],
            'doctors.*.duration_minutes' => ['nullable', 'integer', 'min:5', 'max:480', 'multiple_of:5'],
            'doctors.*.price' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'doctors.*.note' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * An AI responder's service is a name and a text: it has no category, price or visit to time.
     */
    private function isResponder(): bool
    {
        return app(CurrentShop::class)->get()?->isResponder() ?? false;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.min' => __('Choose at least two services.'),
            'price.integer' => __('Enter a price like 25 or 25.50.'),
            'sale_price.integer' => __('Enter a price like 25 or 25.50.'),
            'sale_price.min' => __('A price cannot be negative.'),
            'duration_minutes.integer' => __('Enter the duration in minutes, from 5 to 720.'),
            'duration_minutes.required' => __('Enter the duration in minutes, from 5 to 720.'),
            'duration_minutes.min' => __('Enter the duration in minutes, from 5 to 720.'),
            'duration_minutes.max' => __('Enter the duration in minutes, from 5 to 720.'),
            'doctors.*.duration_minutes.min' => __('A visit takes 5 to 480 minutes, in steps of 5.'),
            'doctors.*.duration_minutes.max' => __('A visit takes 5 to 480 minutes, in steps of 5.'),
            'doctors.*.duration_minutes.multiple_of' => __('A visit takes 5 to 480 minutes, in steps of 5.'),
            'doctors.*.duration_minutes.integer' => __('A visit takes 5 to 480 minutes, in steps of 5.'),
            'doctors.*.price.integer' => __('Enter a price like 25 or 25.50.'),
            'doctors.*.price.min' => __('A price cannot be negative.'),
        ];
    }

    /**
     * The services of a group with their order, for the pivot; null when the request is not about a group.
     *
     * @return array<int, array{position: int}>|null
     */
    public function groupItems(): ?array
    {
        if ($this->isResponder() || ! $this->has('items')) {
            return null;
        }

        return collect((array) $this->validated('items', []))->values()
            ->mapWithKeys(fn (mixed $id, int $position): array => [(int) $id => ['position' => $position]])->all();
    }

    /**
     * The doctors who do the service, for the pivot; null when the request did not carry the list. A doctor's own time,
     * price and note stay empty (the service's apply) unless filled in.
     *
     * @return array<int, array{duration_minutes: int|null, price: int|null, note: string|null}>|null
     */
    public function doctorLinks(): ?array
    {
        if ($this->isResponder() || ! $this->has('doctors')) {
            return null;
        }

        return collect((array) $this->validated('doctors', []))->mapWithKeys(fn (array $row): array => [(int) $row['id'] => [
            'duration_minutes' => isset($row['duration_minutes']) ? (int) $row['duration_minutes'] : null,
            'price' => isset($row['price']) ? (int) $row['price'] : null,
            'note' => isset($row['note']) && trim((string) $row['note']) !== '' ? trim((string) $row['note']) : null,
        ]])->all();
    }

    /**
     * @return array{name: string, category: string|null, description: string|null, price: int|null, sale_price: int|null, price_from: bool, duration_minutes: int, is_active: bool}
     */
    public function serviceAttributes(): array
    {
        $blankToNull = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;
        $price = $this->validated('price');

        return [
            'name' => trim((string) $this->validated('name')),
            'category' => $blankToNull($this->validated('category')),
            'description' => $blankToNull($this->validated('description')),
            'price' => $price !== null ? (int) $price : null,
            'sale_price' => $this->validated('sale_price') !== null ? (int) $this->validated('sale_price') : null,
            // "From" only means something with a price.
            'price_from' => $price !== null && $this->boolean('price_from'),
            'duration_minutes' => (int) ($this->validated('duration_minutes') ?? 30),
            'is_active' => $this->boolean('is_active', true),
        ];
    }
}
