<?php

namespace App\Http\Requests\Settings;

use App\Enums\AppointmentKind;
use App\Enums\Currency;
use App\Enums\PaymentType;
use App\Enums\ShopFact;
use App\Enums\ShopType;
use App\Http\Requests\Concerns\NormalizesContactFields;
use App\Models\Shop;
use App\Rules\MobileNumber;
use App\Rules\NoMarkup;
use App\Rules\PublicWebsiteAddress;
use App\Services\Reports\MorningSummary;
use App\Support\Countries;
use App\Support\Money;
use App\Support\Net\PublicUrlGuard;
use App\Support\Tenancy\CurrentShop;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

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
        $this->normalizeContactFields([], country: $this->shopCountry());

        $fee = $this->input('delivery_fee');

        if (is_string($fee)) {
            $this->merge(['delivery_fee' => trim($fee) === '' ? null : (Money::parse($fee) ?? $fee)]);
        }

        // Zone rows arrive as typed text; rows left blank are dropped.
        $zones = $this->input('delivery_zones');

        if (is_array($zones)) {
            $rows = [];

            foreach ($zones as $zone) {
                if (! is_array($zone)) {
                    $rows[] = $zone;

                    continue;
                }

                $name = trim((string) ($zone['name'] ?? ''));
                $fee = $zone['fee'] ?? null;
                $fee = is_string($fee) ? (trim($fee) === '' ? null : (Money::parse($fee) ?? $fee)) : $fee;

                if ($name !== '' || $fee !== null) {
                    $rows[] = ['name' => $name, 'fee' => $fee];
                }
            }

            $this->merge(['delivery_zones' => $rows]);
        }

        // Question rows left blank are dropped; the others keep their place, so errors point at the right row.
        if ($this->has('faq')) {
            $items = $this->input('faq') ?? [];

            if (is_array($items)) {
                $this->merge(['faq' => array_filter($items, fn (mixed $item): bool => ! is_array($item) || filled($item['question'] ?? null) || filled($item['answer'] ?? null))]);
            }
        }

        $slots = $this->input('delivery_slots');

        if (is_array($slots)) {
            $this->merge(['delivery_slots' => array_values(array_filter(array_map(fn (mixed $slot): mixed => is_string($slot) ? trim($slot) : $slot, $slots), fn (mixed $slot): bool => $slot !== '' && $slot !== null))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', new NoMarkup, 'max:120'],
            /* What an appointments business does (barbershop, salon...). Left out by other forms (then unchanged). */
            'appointment_kind' => ['sometimes', Rule::enum(AppointmentKind::class)],
            /* Where the shop sells from, what it sells in and its time zone. Left out by older forms (then unchanged). */
            'country' => ['sometimes', 'string', Rule::in(Countries::codes())],
            'currency' => ['sometimes', 'string', Rule::in(array_map(fn (Currency $currency): string => $currency->value, Currency::forCountry($this->shopCountry())))],
            'timezone' => ['sometimes', 'string', Rule::in(Countries::timezones($this->shopCountry()))],
            'phone' => ['nullable', 'string', new MobileNumber($this->shopCountry())],
            'address' => ['nullable', 'string', new NoMarkup, 'max:255'],
            'city' => ['nullable', 'string', new NoMarkup, 'max:80'],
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
            /* Everything the shop sells, when the owner ticks more than one (the first is the main type). */
            'types' => ['nullable', 'array', 'max:4'],
            'types.*' => ['string', Rule::in(ShopType::values())],
            'option_first' => ['nullable', 'string', new NoMarkup, 'max:30'],
            'option_second' => ['nullable', 'string', new NoMarkup, 'max:30'],
            /* Whether buyers can return or exchange items, and the shop's conditions: the AI assistant answers with these. Left out by older forms (then unchanged). */
            'accepts_returns' => ['sometimes', 'boolean'],
            'return_policy' => ['nullable', 'string', 'max:600'],
            /* Delivery prices by city or district (fees in tetri), time windows buyers pick from, and the last time for same-day delivery. Left out by older forms (then unchanged). */
            'delivery_zones' => ['sometimes', 'array', 'max:20'],
            'delivery_zones.*.name' => ['required', 'string', new NoMarkup, 'max:60'],
            'delivery_zones.*.fee' => ['required', 'integer', 'min:0', 'max:10000000'],
            'delivery_slots' => ['sometimes', 'array', 'max:8'],
            'delivery_slots.*' => ['string', new NoMarkup, 'max:40'],
            'same_day_until' => ['nullable', 'date_format:H:i'],
            /* Answers to what buyers often ask: shown on the website and used by the AI assistant. Left out by older forms (then unchanged). */
            'faq' => ['sometimes', 'array', 'max:'.$this->shop()->faqMaxItems()],
            'faq.*.question' => ['required', 'string', new NoMarkup, 'max:200'],
            'faq.*.answer' => ['required', 'string', 'max:1000'],
            /* The owner's morning summary (in the bell and on this page): on or off, its hour and what it tells. Left out by older forms (then unchanged). */
            'morning_summary' => ['sometimes', 'boolean'],
            'morning_summary_hour' => ['sometimes', 'integer', 'between:5,12'],
            'morning_summary_topics' => ['sometimes', 'array', 'min:1'],
            'morning_summary_topics.*' => ['string', 'distinct', Rule::in(array_keys(MorningSummary::TOPICS))],
            /* The assistant's first message to buyers (a clinic's is fixed, so its own is never saved); empty puts the built-in one back. Left out by older forms (then unchanged). */
            'ai_intro' => ['sometimes', 'nullable', 'string', 'max:600'],
            /* True when the owner emptied the first message on purpose: the assistant then answers without introducing itself. */
            'ai_intro_off' => ['sometimes', 'boolean'],
            /* The business's own website: the profile import reads it (and a clinic's or AI responder's assistant may point customers to it). Left out by older forms (then unchanged). */
            'website_url' => ['sometimes', 'nullable', 'string', 'max:255', new PublicWebsiteAddress],
            /* What the owner tells the assistant about the shop, in their own words (see ShopFact). Left out by older forms (then unchanged). */
            ...collect(ShopFact::cases())->mapWithKeys(fn (ShopFact $fact): array => [$fact->value => ['sometimes', 'nullable', 'string', 'max:'.$fact->maxLength()]])->all(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'delivery_zones.*.fee.integer' => __('Enter a price like 25 or 25.50.'),
            'delivery_zones.*.fee.required' => __('Enter a price like 25 or 25.50.'),
            'delivery_zones.*.name.required' => __('Write the city or district.'),
            'faq.*.question.required' => __('Write the question.'),
            'faq.*.answer.required' => __('Write the answer.'),
            'morning_summary_topics.min' => __('Pick at least one thing, or turn the summary off.'),
        ];
    }

    /**
     * @return list<Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $items = $this->input('faq');
            $limit = $this->shop()->faqMaxChars();

            if (is_array($items) && Shop::faqLength($items) > $limit) {
                $validator->errors()->add('faq', __('All questions and answers together can be up to :count characters.', ['count' => $limit]));
            }
        }];
    }

    /**
     * Columns of the shop row; the rest goes into its settings.
     *
     * @return array{name: string, phone: string|null, address: string|null, city: string|null, country?: string, currency?: string, timezone?: string}
     */
    public function shopAttributes(): array
    {
        return $this->safe()->only(['name', 'phone', 'address', 'city', 'country', 'currency', 'timezone']);
    }

    private function shop(): Shop
    {
        return app(CurrentShop::class)->get() ?? throw new \LogicException('Shop details need a shop.');
    }

    /**
     * The country being saved: the one sent with the form, else the shop's own.
     */
    private function shopCountry(): string
    {
        $sent = strtoupper((string) $this->input('country'));

        if (Countries::exists($sent)) {
            return $sent;
        }

        return app(CurrentShop::class)->get()?->country ?? Countries::GEORGIA;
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
     * @return array{appointment_kind?: string, payment_details?: string|null, delivery_fee?: int|null, delivery_zones?: list<array{name: string, fee: int}>, delivery_slots?: list<string>, same_day_until?: string|null, faq?: list<array{question: string, answer: string}>, payment_methods?: list<string>, payment_link?: string|null, type?: string, type_manual?: bool, option_labels?: array{0: string|null, 1: string|null}, accepts_returns?: bool, return_policy?: string|null, morning_summary?: bool, morning_summary_hour?: int, morning_summary_topics?: list<string>, ai_intro?: string|null, ai_intro_off?: bool, website_url?: string|null, about?: string|null, opening_hours?: string|null, reply_hours?: string|null, delivery_time_city?: string|null, delivery_time_elsewhere?: string|null, delivery_abroad?: string|null, authenticity?: string|null, warranty?: string|null, size_guide?: string|null, discounts_note?: string|null, gift_wrapping?: string|null, preorders?: string|null, wholesale?: string|null, extra_info?: string|null}
     */
    public function settings(): array
    {
        $details = trim((string) $this->validated('payment_details', ''));
        $fee = $this->validated('delivery_fee');
        $blankToNull = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;
        $faq = $this->has('faq') ? ['faq' => array_values(array_map(fn (array $item): array => ['question' => (string) $item['question'], 'answer' => (string) $item['answer']], (array) $this->validated('faq', [])))] : [];

        $intro = [
            ...($this->has('ai_intro') && ! $this->shop()->isClinic() ? ['ai_intro' => $blankToNull($this->validated('ai_intro'))] : []),
            ...($this->has('ai_intro_off') && ! $this->shop()->isClinic() ? ['ai_intro_off' => $this->boolean('ai_intro_off')] : []),
        ];
        $website = $this->has('website_url') ? ['website_url' => app(PublicUrlGuard::class)->normalize($this->validated('website_url'))] : [];

        $kind = $this->shop()->isAppointments() && $this->has('appointment_kind') ? ['appointment_kind' => (string) $this->validated('appointment_kind')] : [];

        // A clinic's or responder's form has no payment, delivery, product, return or shop fact fields: nothing of theirs is written or cleared.
        if (! $this->shop()->isShop()) {
            return [...$faq, ...$intro, ...$website, ...$kind];
        }

        $facts = collect(ShopFact::cases())
            ->filter(fn (ShopFact $fact): bool => $this->has($fact->value))
            ->mapWithKeys(fn (ShopFact $fact): array => [$fact->value => $blankToNull($this->validated($fact->value))])
            ->all();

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
                default => [
                    'type' => (string) ($this->validated('types.0') ?? $this->validated('type')),
                    'types' => array_values(array_unique((array) ($this->validated('types') ?? [$this->validated('type')]))),
                    'type_manual' => true,
                ],
            },
            'option_labels' => [$blankToNull($this->validated('option_first')), $blankToNull($this->validated('option_second'))],
            // Left out when not sent, so saving older forms never changes the return policy.
            ...($this->has('accepts_returns') ? [
                'accepts_returns' => $this->boolean('accepts_returns'),
                'return_policy' => $blankToNull($this->validated('return_policy')),
            ] : []),
            ...($this->has('morning_summary') ? ['morning_summary' => $this->boolean('morning_summary')] : []),
            ...($this->has('morning_summary_hour') ? ['morning_summary_hour' => (int) $this->validated('morning_summary_hour')] : []),
            ...($this->has('morning_summary_topics') ? ['morning_summary_topics' => array_values((array) $this->validated('morning_summary_topics'))] : []),
            ...($this->has('delivery_zones') || $this->has('delivery_slots') ? [
                'delivery_zones' => array_map(fn (array $zone): array => ['name' => (string) $zone['name'], 'fee' => (int) $zone['fee']], array_values((array) $this->validated('delivery_zones', []))),
                'delivery_slots' => array_values(array_map('strval', (array) $this->validated('delivery_slots', []))),
                'same_day_until' => $blankToNull($this->validated('same_day_until')),
            ] : []),
            ...$faq,
            ...$intro,
            ...$website,
            ...$facts,
        ];
    }
}
