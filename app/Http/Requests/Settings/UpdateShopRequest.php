<?php

namespace App\Http\Requests\Settings;

use App\Enums\ShopType;
use App\Http\Requests\Concerns\NormalizesContactFields;
use App\Rules\GeorgianMobile;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateShopRequest extends FormRequest
{
    use NormalizesContactFields;

    public function authorize(): bool
    {
        $shop = app(CurrentShop::class)->get();

        return $shop !== null && ($this->user()?->can('update', $shop) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeContactFields([]);

        $fee = $this->input('delivery_fee');

        if (is_string($fee)) {
            $this->merge(['delivery_fee' => trim($fee) === '' ? null : (Money::parse($fee) ?? $fee)]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', new GeorgianMobile],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:80'],
            /* Pasted into the "Payment details" message for buyers. */
            'payment_details' => ['nullable', 'string', 'max:1000'],
            /* Tetri; pre-filled on new orders. */
            'delivery_fee' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            /* What the shop sells, and the owner's own names for a product's two options (blank = the type's names). */
            'type' => ['nullable', Rule::enum(ShopType::class)],
            'option_first' => ['nullable', 'string', 'max:30'],
            'option_second' => ['nullable', 'string', 'max:30'],
        ];
    }

    /**
     * Columns of the shop row; the rest goes into its settings.
     *
     * @return array{name: string, phone: string|null, address: string|null, city: string|null}
     */
    public function shopAttributes(): array
    {
        return $this->safe()->only(['name', 'phone', 'address', 'city']);
    }

    /**
     * @return array{payment_details: string|null, delivery_fee: int|null, type?: string, option_labels: array{0: string|null, 1: string|null}}
     */
    public function settings(): array
    {
        $details = trim((string) $this->validated('payment_details', ''));
        $fee = $this->validated('delivery_fee');
        $blankToNull = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;

        return [
            'payment_details' => $details !== '' ? $details : null,
            'delivery_fee' => $fee !== null ? (int) $fee : null,
            // Left out when not sent, so saving older forms never resets what the shop sells.
            ...($this->filled('type') ? ['type' => (string) $this->validated('type')] : []),
            'option_labels' => [$blankToNull($this->validated('option_first')), $blankToNull($this->validated('option_second'))],
        ];
    }
}
