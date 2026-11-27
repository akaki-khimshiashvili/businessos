<?php

namespace App\Http\Requests\Sales;

use App\Enums\PromotionType;
use App\Models\Product;
use App\Models\Promotion;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A sale: its name, kind and numbers, which products, and when it runs. Money comes as typed ("12.50") and is kept in tetri.
 */
class SavePromotionRequest extends FormRequest
{
    private const MONEY_FIELDS = ['amount', 'price', 'min_total'];

    public function authorize(): bool
    {
        $promotion = $this->route('promotion');

        return $promotion instanceof Promotion
            ? $this->user()?->can('update', $promotion) === true
            : $this->user()?->can('create', Promotion::class) === true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        foreach (self::MONEY_FIELDS as $field) {
            $value = $this->input($field);
            $merge[$field] = $value === null || $value === '' ? null : (Money::parse($value) ?? $value);
        }

        foreach (['starts_on', 'ends_on', 'note', 'percent', 'gift_product_id'] as $field) {
            if ($this->input($field) === '') {
                $merge[$field] = null;
            }
        }

        $this->merge($merge);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $type = PromotionType::tryFrom((string) $this->input('type'));
        $is = fn (PromotionType ...$types): bool => in_array($type, $types, true);
        $products = Rule::exists(Product::class, 'id')->where('shop_id', $this->shopId());

        return [
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::enum(PromotionType::class)],
            'percent' => [Rule::requiredIf($is(PromotionType::Percent) || ($is(PromotionType::OrderDiscount) && $this->input('amount') === null)), 'nullable', 'integer', 'min:1', 'max:90'],
            'amount' => [Rule::requiredIf($is(PromotionType::AmountOff)), 'nullable', 'integer', 'min:1', 'max:100000000'],
            'price' => [Rule::requiredIf($is(PromotionType::FixedPrice, PromotionType::Bundle)), 'nullable', 'integer', 'min:1', 'max:100000000'],
            'buy' => [Rule::requiredIf($is(PromotionType::BuyGet)), 'nullable', 'integer', 'min:1', 'max:20'],
            'get' => [Rule::requiredIf($is(PromotionType::BuyGet)), 'nullable', 'integer', 'min:1', 'max:20'],
            'get_percent' => [Rule::requiredIf($is(PromotionType::BuyGet)), 'nullable', 'integer', 'min:1', 'max:100'],
            'quantity' => [Rule::requiredIf($is(PromotionType::Bundle)), 'nullable', 'integer', 'min:2', 'max:20'],
            'min_total' => [Rule::requiredIf($is(PromotionType::OrderDiscount)), 'nullable', 'integer', 'min:0', 'max:100000000'],
            'gift_product_id' => [Rule::requiredIf($is(PromotionType::Gift)), 'nullable', 'integer', $products],
            'all_products' => ['required', 'boolean'],
            'product_ids' => ['array', 'max:1000'],
            'product_ids.*' => ['integer', $products],
            'starts_on' => ['nullable', 'date', 'after:2000-01-01'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on', 'after_or_equal:'.now()->subYear()->toDateString()],
            'is_active' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * A sale on chosen products needs at least one.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->boolean('all_products') && $this->input('product_ids', []) === []) {
                    $validator->errors()->add('product_ids', __('Pick the products on sale, or choose all products.'));
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $money = __('Enter an amount like 120 or 45.50.');

        return [
            'amount.integer' => $money,
            'price.integer' => $money,
            'min_total.integer' => $money,
            'ends_on.after_or_equal' => __('The last day must be on or after the first day.'),
        ];
    }

    /**
     * @return array{name: string, type: PromotionType, settings: array<string, int|null>, all_products: bool, starts_on: string|null, ends_on: string|null, is_active: bool, note: string|null}
     */
    public function promotionAttributes(): array
    {
        $type = PromotionType::from($this->string('type')->toString());
        $int = fn (string $key): ?int => $this->input($key) === null ? null : (int) $this->input($key);

        $settings = match ($type) {
            PromotionType::Percent => ['percent' => $int('percent')],
            PromotionType::AmountOff => ['amount' => $int('amount')],
            PromotionType::FixedPrice => ['price' => $int('price')],
            PromotionType::BuyGet => ['buy' => $int('buy'), 'get' => $int('get'), 'get_percent' => $int('get_percent')],
            PromotionType::Bundle => ['quantity' => $int('quantity'), 'price' => $int('price')],
            PromotionType::OrderDiscount => $int('percent') !== null
                ? ['min_total' => $int('min_total'), 'percent' => $int('percent')]
                : ['min_total' => $int('min_total'), 'amount' => $int('amount')],
            PromotionType::FreeDelivery => ['min_total' => $int('min_total')],
            PromotionType::Gift => ['gift_product_id' => $int('gift_product_id'), 'min_total' => $int('min_total')],
        };

        return [
            'name' => trim($this->string('name')->toString()),
            'type' => $type,
            'settings' => $settings,
            'all_products' => $this->boolean('all_products'),
            'starts_on' => $this->input('starts_on'),
            'ends_on' => $this->input('ends_on'),
            'is_active' => $this->boolean('is_active'),
            'note' => $this->input('note') !== null ? trim((string) $this->input('note')) : null,
        ];
    }

    /**
     * @return list<int>
     */
    public function productIds(): array
    {
        return $this->boolean('all_products') ? [] : array_values(array_unique(array_map('intval', (array) $this->input('product_ids', []))));
    }

    private function shopId(): ?int
    {
        return app(CurrentShop::class)->id();
    }
}
