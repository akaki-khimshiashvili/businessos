<?php

namespace App\Http\Requests\Products;

use App\Models\PostProductScan;
use App\Models\ProductImport;
use App\Models\ProductPhoto;
use App\Rules\NoMarkup;
use App\Services\Catalog\ProductLimit;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * The suggestions the owner ticked (and may have edited) to add as products. Prices arrive as typed text and are stored
 * as minor units; every item must be one of the scan's suggestions that is not added yet. A key "{key}~{n}" is an extra
 * product the owner made from the same posts and photos as the suggestion {key} (which may even be added already).
 */
class AddPostProductsRequest extends FormRequest
{
    /** Extra products per suggestion. */
    public const MAX_EXTRA = 20;

    public function authorize(): bool
    {
        return $this->user()?->can('create', ProductImport::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $items = $this->input('items');

        if (! is_array($items)) {
            return;
        }

        $this->merge(['items' => array_map(function (mixed $item): mixed {
            if (! is_array($item)) {
                return $item;
            }

            $price = $item['price'] ?? null;

            if ((is_string($price) && trim($price) !== '') || is_int($price) || is_float($price)) {
                $item['price'] = Money::parse(is_string($price) ? $price : (string) $price) ?? $price;
            }

            return $item;
        }, array_values($items))]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.key' => ['required', 'string', 'distinct'],
            'items.*.name' => ['required', 'string', new NoMarkup, 'max:160'],
            'items.*.price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'items.*.sizes' => ['nullable', 'array', 'max:30'],
            'items.*.sizes.*' => ['string', new NoMarkup, 'max:32'],
            'items.*.colors' => ['nullable', 'array', 'max:30'],
            'items.*.colors.*' => ['string', new NoMarkup, 'max:48'],
            'items.*.category' => ['nullable', 'string', new NoMarkup, 'max:60'],
            'items.*.description' => ['nullable', 'string', 'max:3000'],
            'items.*.ai_notes' => ['nullable', 'string', 'max:1000'],
            'items.*.stock' => ['required', 'integer', 'min:0', 'max:100000'],
            'items.*.photos' => ['nullable', 'array', 'max:'.(1 + ProductPhoto::MAX)],
            // Not "distinct": with nested wildcards Laravel compares across every product, and each product
            // numbers its own photos from 0. Repeats within one product are checked in after().
            'items.*.photos.*' => ['integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => __('Choose at least one product.'),
            'items.min' => __('Choose at least one product.'),
            'items.*.price.required' => __('Enter a price like 25 or 25.50.'),
            'items.*.price.integer' => __('Enter a price like 25 or 25.50.'),
            'items.*.price.min' => __('Enter a price like 25 or 25.50.'),
            'items.*.price.max' => __('Enter a price like 25 or 25.50.'),
            'items.*.stock.required' => __('Enter a whole number.'),
            'items.*.stock.integer' => __('Enter a whole number.'),
            'items.*.photos.max' => __('Choose up to :count photos.', ['count' => 1 + ProductPhoto::MAX]),
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $shop = app(CurrentShop::class)->get();
                $limit = app(ProductLimit::class);
                $chosen = count((array) $this->input('items', []));

                // They are all added for sale, so all of them need room on the plan.
                if ($shop !== null && ! $limit->hasRoom($shop, $chosen)) {
                    $validator->errors()->add('items', __('Your plan allows :limit products for sale and there is room for :room more. Untick some, hide other products, or choose a bigger plan.', [
                        'limit' => $shop->productLimit(),
                        'room' => $limit->room($shop),
                    ]));
                }
            },
            function (Validator $validator): void {
                $scan = $this->route('scan');
                $suggestions = $scan instanceof PostProductScan ? array_column($scan->items ?? [], null, 'key') : [];

                foreach ((array) $this->input('items', []) as $index => $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $key = is_string($item['key'] ?? null) ? $item['key'] : '';
                    $base = $suggestions[self::baseKey($key)] ?? null;
                    $isExtra = self::isExtraKey($key);

                    if ($base === null || (! $isExtra && $base['addedProductId'] !== null)) {
                        $validator->errors()->add("items.{$index}.key", __('This product is not in the list or was already added.'));
                    } elseif (is_array($item['photos'] ?? null)) {
                        $choices = count($base['photoChoices']);

                        if (collect($item['photos'])->contains(fn (mixed $photo): bool => ! is_numeric($photo) || (int) $photo < 0 || (int) $photo >= $choices)) {
                            $validator->errors()->add("items.{$index}.photos", __('Some of the chosen photos are not from this post.'));
                        } elseif (count($item['photos']) !== count(array_unique(array_map('intval', $item['photos'])))) {
                            $validator->errors()->add("items.{$index}.photos", __('Choose each photo only once.'));
                        }
                    }

                    // Every size in every colour becomes an option: the product form's limit applies.
                    if (max(1, count((array) ($item['sizes'] ?? []))) * max(1, count((array) ($item['colors'] ?? []))) > 100) {
                        $validator->errors()->add("items.{$index}.sizes", __('Too many options: a product can have up to 100.'));
                    }
                }
            },
        ];
    }

    /**
     * What to create, with the typed lists cleaned.
     *
     * @return list<array{key: string, baseKey: string, isExtra: bool, name: string, price: int, sizes: list<string>, colors: list<string>, category: string|null, description: string|null, ai_notes: string|null, stock: int, photos: list<int>|null}>
     */
    public function products(): array
    {
        return array_map(fn (array $item): array => [
            'key' => (string) $item['key'],
            'baseKey' => self::baseKey((string) $item['key']),
            'isExtra' => self::isExtraKey((string) $item['key']),
            'name' => trim((string) $item['name']),
            'price' => (int) $item['price'],
            'sizes' => $this->cleaned($item['sizes'] ?? []),
            'colors' => $this->cleaned($item['colors'] ?? []),
            'category' => $this->textOrNull($item['category'] ?? null),
            'description' => $this->textOrNull($item['description'] ?? null),
            'ai_notes' => $this->textOrNull($item['ai_notes'] ?? null),
            'stock' => (int) $item['stock'],
            'photos' => is_array($item['photos'] ?? null) ? array_map(intval(...), array_values($item['photos'])) : null,
        ], array_values((array) $this->validated('items')));
    }

    /**
     * The suggestion a key belongs to: "{key}~{n}" is an extra product made from the suggestion {key}.
     */
    public static function baseKey(string $key): string
    {
        return self::isExtraKey($key) ? substr($key, 0, (int) strrpos($key, '~')) : $key;
    }

    public static function isExtraKey(string $key): bool
    {
        return preg_match('/^.+~(\d{1,2})$/', $key, $match) === 1 && (int) $match[1] >= 1 && (int) $match[1] <= self::MAX_EXTRA;
    }

    /**
     * @return list<string>
     */
    private function cleaned(mixed $values): array
    {
        $words = [];

        foreach (is_array($values) ? $values : [] as $value) {
            $word = $this->textOrNull($value);

            if ($word !== null && ! in_array(mb_strtolower($word), array_map(mb_strtolower(...), $words), true)) {
                $words[] = $word;
            }
        }

        return $words;
    }

    private function textOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
