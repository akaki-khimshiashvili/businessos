<?php

namespace App\Http\Requests\Settings;

use App\Enums\PaymentType;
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

    /** The "type" value that means: work it out from the products. */
    public const AUTOMATIC_TYPE = 'auto';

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
            /* Pasted into the "Payment details" message for buyers, and given by the AI assistant; needed to accept transfers. */
            'payment_details' => ['nullable', Rule::requiredIf(fn (): bool => $this->acceptsPayment(PaymentType::BankTransfer)), 'string', 'max:1000'],
            /* How buyers may pay: the AI assistant offers exactly these. Left out by older forms (then unchanged). */
            'payment_methods' => ['sometimes', 'array', 'min:1'],
            'payment_methods.*' => ['distinct', Rule::enum(PaymentType::class)],
            /* An online payment page buyers can pay on (optional: without it the team sends a link). */
            'payment_link' => ['nullable', 'url:https', 'max:500'],
            /* Tetri; pre-filled on new orders. */
            'delivery_fee' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            /* What the shop sells ("auto" = detect it from the products), and the owner's own names for a product's two options (blank = the type's names). */
            'type' => ['nullable', Rule::in([self::AUTOMATIC_TYPE, ...ShopType::values()])],
            'option_first' => ['nullable', 'string', 'max:30'],
            'option_second' => ['nullable', 'string', 'max:30'],
            /* Whether buyers can return or exchange items, and the shop's conditions: the AI assistant answers with these. Left out by older forms (then unchanged). */
            'accepts_returns' => ['sometimes', 'boolean'],
            'return_policy' => ['nullable', 'string', 'max:600'],
            /* The owner's morning summary (bell and email). Left out by older forms (then unchanged). */
            'morning_summary' => ['sometimes', 'boolean'],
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

    private function acceptsPayment(PaymentType $type): bool
    {
        return in_array($type->value, (array) $this->input('payment_methods', []), true);
    }

    /**
     * Whether the owner asked for the type to be detected from the products again.
     */
    public function wantsAutomaticType(): bool
    {
        return $this->validated('type') === self::AUTOMATIC_TYPE;
    }

    /**
     * @return array{payment_details: string|null, delivery_fee: int|null, payment_methods?: list<string>, payment_link?: string|null, type?: string, type_manual?: bool, option_labels: array{0: string|null, 1: string|null}, accepts_returns?: bool, return_policy?: string|null, morning_summary?: bool}
     */
    public function settings(): array
    {
        $details = trim((string) $this->validated('payment_details', ''));
        $fee = $this->validated('delivery_fee');
        $blankToNull = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;

        return [
            'payment_details' => $details !== '' ? $details : null,
            'delivery_fee' => $fee !== null ? (int) $fee : null,
            // Kept in the order of the choices on screen.
            ...($this->has('payment_methods') ? [
                'payment_methods' => array_values(array_filter(
                    array_map(fn (PaymentType $type): string => $type->value, PaymentType::cases()),
                    fn (string $value): bool => in_array($value, (array) $this->validated('payment_methods'), true),
                )),
                'payment_link' => $blankToNull($this->validated('payment_link')),
            ] : []),
            // Left out when not sent, so saving older forms never resets what the shop sells.
            // "auto" only drops the override here; the controller then detects the type from the products.
            ...match (true) {
                ! $this->filled('type') => [],
                $this->wantsAutomaticType() => ['type_manual' => false],
                default => ['type' => (string) $this->validated('type'), 'type_manual' => true],
            },
            'option_labels' => [$blankToNull($this->validated('option_first')), $blankToNull($this->validated('option_second'))],
            // Left out when not sent, so saving older forms never changes the return policy.
            ...($this->has('accepts_returns') ? [
                'accepts_returns' => $this->boolean('accepts_returns'),
                'return_policy' => $blankToNull($this->validated('return_policy')),
            ] : []),
            ...($this->has('morning_summary') ? ['morning_summary' => $this->boolean('morning_summary')] : []),
        ];
    }
}
