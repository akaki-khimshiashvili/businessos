<?php

namespace App\Http\Requests\Orders;

use App\Enums\Courier;
use App\Enums\OrderChannel;
use App\Enums\PaymentType;
use App\Models\Order;
use App\Rules\MobileNumber;
use App\Rules\NoMarkup;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Delivery\DeliveryService;
use App\Services\Delivery\DeliveryServices;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * A new order or changes to one. Prices arrive as typed GEL ("25", "25,50") and are validated as tetri.
 */
class SaveOrderRequest extends FormRequest
{
    public const MAX_ITEMS = 50;

    public function authorize(): bool
    {
        $order = $this->route('order');

        return $order instanceof Order
            ? ($this->user()?->can('update', $order) ?? false)
            : ($this->user()?->can('create', Order::class) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $customer = $this->input('customer');
        $customer = is_array($customer) ? $customer : [];

        if (is_string($customer['phone'] ?? null)) {
            $customer['phone'] = trim($customer['phone']) === '' ? null : (PhoneNormalizer::normalizeMobile($customer['phone']) ?? $customer['phone']);
        }

        if (is_string($customer['instagram_handle'] ?? null)) {
            $customer['instagram_handle'] = ltrim(trim($customer['instagram_handle']), '@') ?: null;
        }

        $items = $this->input('items');
        $items = is_array($items) ? array_values($items) : $items;

        if (is_array($items)) {
            foreach ($items as $index => $item) {
                if (is_array($item) && array_key_exists('unit_price', $item)) {
                    $items[$index]['unit_price'] = $this->tetri($item['unit_price']);
                }
            }
        }

        $delivery = $this->input('delivery');
        $delivery = is_array($delivery) ? $delivery : [];
        $service = $this->deliveryService();

        if ($service !== null && is_array($delivery[$service->courier()->value] ?? null)) {
            $delivery[$service->courier()->value] = $service->normalizeInput($delivery[$service->courier()->value]);
        }

        $this->merge([
            'delivery' => $delivery,
            'customer' => $customer,
            'items' => $items,
            'delivery_fee' => $this->tetri($this->input('delivery_fee')) ?? 0,
            'discount' => $this->tetri($this->input('discount')) ?? 0,
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $shopId = app(CurrentShop::class)->id();

        return [...$this->baseRules($shopId), ...($this->deliveryService()?->createRules() ?? [])];
    }

    /**
     * The delivery service this new order is handed to when it is saved: the chosen courier's, when it sends on create
     * (picking a courier on an existing order only records it). It adds its own rules and input to the order.
     */
    public function deliveryService(): ?DeliveryService
    {
        if ($this->route('order') instanceof Order) {
            return null;
        }

        $courier = Courier::tryFrom((string) $this->input('courier'));
        $service = $courier === null ? null : app(DeliveryServices::class)->for($courier);

        return $service?->sendsOnCreate() ? $service : null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    private function baseRules(?int $shopId): array
    {
        return [
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('shop_id', $shopId)],
            'customer.name' => ['required', 'string', new NoMarkup, 'max:120'],
            'customer.phone' => ['nullable', 'string', new MobileNumber],
            'customer.instagram_handle' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._]+$/'],
            'channel' => ['required', Rule::enum(OrderChannel::class)],
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS],
            'items.*.variant_id' => ['nullable', 'integer', Rule::exists('product_variants', 'id')->where('shop_id', $shopId)],
            'items.*.name' => ['required_without:items.*.variant_id', 'nullable', 'string', new NoMarkup, 'max:160'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:999'],
            'items.*.unit_price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'delivery_fee' => ['integer', 'min:0', 'max:10000000'],
            'discount' => ['integer', 'min:0', 'max:100000000'],
            'payment_type' => ['required', Rule::enum(PaymentType::class)],
            'paid' => ['boolean'],
            'courier' => ['nullable', Rule::enum(Courier::class)->when(
                ! (app(CurrentShop::class)->get()?->isGeorgian() ?? true),
                fn (Enum $rule) => $rule->except([Courier::Trackings]),
            )],
            'city' => ['nullable', 'string', new NoMarkup, 'max:80'],
            'delivery_address' => ['nullable', 'string', new NoMarkup, 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
            'confirm' => ['boolean'],
            'chat_conversation_id' => ['nullable', 'integer', Rule::exists('chat_conversations', 'id')->where('shop_id', $shopId)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...($this->deliveryService()?->createMessages() ?? []),
            'customer.name.required' => __('Who is the order for? Add a name.'),
            'items.required' => __('Add at least one item.'),
            'items.min' => __('Add at least one item.'),
            'items.*.name.required_without' => __('Name the item.'),
            'items.*.unit_price.required' => __('Enter a price.'),
            'items.*.unit_price.integer' => __('Enter a price, like 45 or 45,50.'),
            'customer.instagram_handle.regex' => __('Use letters, numbers, dots and underscores only.'),
        ];
    }

    /**
     * The courier to save. With delivery services switched off a submitted courier is ignored: a new order has none and
     * an edited order keeps the one it had.
     */
    private function courierInput(mixed $submitted): ?Courier
    {
        if (! DeliveryServices::enabled()) {
            $order = $this->route('order');

            return $order instanceof Order ? $order->courier : null;
        }

        return isset($submitted) ? Courier::from($submitted) : null;
    }

    /**
     * The validated order, shaped for OrderService.
     *
     * @return array{customer_id: int|null, customer: array{name: string, phone: string|null, instagram_handle: string|null, city: string|null, address: string|null}, channel: OrderChannel, items: list<array{variant_id: int|null, name: string|null, qty: int, unit_price: int}>, delivery_fee: int, discount: int, payment_type: PaymentType, paid: bool, courier: Courier|null, delivery_address: string|null, city: string|null, note: string|null}
     */
    public function orderInput(): array
    {
        $data = $this->validated();
        $blank = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;

        $input = [
            'customer_id' => isset($data['customer_id']) ? (int) $data['customer_id'] : null,
            'customer' => [
                'name' => trim((string) $data['customer']['name']),
                'phone' => $blank($data['customer']['phone'] ?? null),
                'instagram_handle' => $blank($data['customer']['instagram_handle'] ?? null),
                'city' => null,
                'address' => null,
            ],
            'channel' => OrderChannel::from($data['channel']),
            'items' => array_map(fn (array $item): array => [
                'variant_id' => isset($item['variant_id']) ? (int) $item['variant_id'] : null,
                'name' => $blank($item['name'] ?? null),
                'qty' => (int) $item['qty'],
                'unit_price' => (int) $item['unit_price'],
            ], array_values($data['items'])),
            'delivery_fee' => (int) ($data['delivery_fee'] ?? 0),
            'discount' => (int) ($data['discount'] ?? 0),
            'payment_type' => PaymentType::from($data['payment_type']),
            'paid' => (bool) ($data['paid'] ?? false),
            'courier' => $this->courierInput($data['courier'] ?? null),
            'delivery_address' => $blank($data['delivery_address'] ?? null),
            'city' => $blank($data['city'] ?? null),
            'note' => $blank($data['note'] ?? null),
        ];

        return [...$input, ...($this->deliveryService()?->orderOverrides($this->deliveryInput()) ?? [])];
    }

    /**
     * What the chosen delivery service was given on the form (its validated `delivery.<courier>` input).
     *
     * @return array<string, mixed>
     */
    public function deliveryInput(): array
    {
        $service = $this->deliveryService();

        return $service === null ? [] : (array) ($this->validated()['delivery'][$service->courier()->value] ?? []);
    }

    /**
     * Typed GEL to tetri; anything unreadable is left as is, so validation reports it.
     */
    private function tetri(mixed $value): mixed
    {
        if (is_string($value) && trim($value) === '') {
            return null;
        }

        if (is_string($value) || is_float($value)) {
            return Money::parse($value) ?? $value;
        }

        // Whole numbers come from the form as GEL too.
        return is_int($value) ? $value * 100 : $value;
    }
}
