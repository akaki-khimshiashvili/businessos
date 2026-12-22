<?php

namespace App\Http\Requests\Products;

use App\Models\Product;
use App\Models\ProductPhoto;
use App\Models\ProductVariant;
use App\Rules\NoMarkup;
use App\Services\Catalog\OptionLists;
use App\Services\Catalog\ProductLimit;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create or update a product with its variants. Prices arrive as typed GEL text and are stored as tetri.
 * Staff never send cost prices; if they do, the value is ignored.
 */
class SaveProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        $product = $this->route('product');

        return $product instanceof Product
            ? ($this->user()?->can('update', $product) ?? false)
            : ($this->user()?->can('create', Product::class) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        foreach (['sell_price', 'cost_price'] as $field) {
            $value = $this->input($field);

            if (is_string($value) && trim($value) !== '') {
                $merge[$field] = Money::parse($value) ?? $value;
            }
        }

        $weight = $this->input('weight_kg');
        $merge['weight_kg'] = is_string($weight) ? (trim($weight) === '' ? null : str_replace(',', '.', trim($weight))) : $weight;

        $sku = $this->input('sku');
        $merge['sku'] = is_string($sku) && trim($sku) !== '' ? trim($sku) : null;

        $variants = $this->input('variants');

        if (is_array($variants)) {
            $merge['variants'] = array_map(fn (mixed $variant): mixed => is_array($variant) ? [
                ...$variant,
                'size' => self::blankToNull($variant['size'] ?? null),
                'color' => self::blankToNull($variant['color'] ?? null),
            ] : $variant, $this->withKnownNames(array_values($variants)));
        }

        $this->merge($merge);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $product = $this->route('product');

        return [
            'name' => ['required', 'string', new NoMarkup, 'max:160'],
            'name_en' => ['nullable', 'string', new NoMarkup, 'max:160'],
            'description' => ['nullable', 'string', 'max:3000'],
            'ai_notes' => ['nullable', 'string', 'max:1000'],
            'category' => ['nullable', 'string', new NoMarkup, 'max:60'],
            'sku' => [
                'nullable', 'string', 'max:64',
                Rule::unique('products', 'sku')
                    ->where('shop_id', app(CurrentShop::class)->id())
                    ->ignore($product instanceof Product ? $product->id : null),
            ],
            'sell_price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'cost_price' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'weight_kg' => ['nullable', 'numeric', 'min:0.001', 'max:1000'],
            'is_active' => ['boolean'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'remove_image' => ['boolean'],
            'photos' => ['nullable', 'array', 'max:'.ProductPhoto::MAX],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'remove_photos' => ['nullable', 'array'],
            'remove_photos.*' => ['integer'],
            'variants' => ['required', 'array', 'min:1', 'max:100'],
            'variants.*.id' => ['nullable', 'integer'],
            'variants.*.size' => ['nullable', 'string', new NoMarkup, 'max:32'],
            'variants.*.color' => ['nullable', 'string', new NoMarkup, 'max:48'],
            'variants.*.stock_qty' => ['required', 'integer', 'min:0', 'max:1000000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'sell_price.integer' => __('Enter a price like 25 or 25.50.'),
            'cost_price.integer' => __('Enter a price like 25 or 25.50.'),
            'weight_kg.numeric' => __('Enter the weight in kg, like 0.5 or 2.'),
            'weight_kg.min' => __('The weight must be more than 0 kg.'),
            'weight_kg.max' => __('The weight can be at most 1000 kg.'),
            'variants.*.stock_qty.integer' => __('Enter a whole number.'),
            'variants.*.stock_qty.required' => __('Enter a whole number.'),
            'photos.max' => __('A product can have up to :count more photos.', ['count' => ProductPhoto::MAX]),
            'photos.*.image' => __('Choose a photo (JPG, PNG or WebP, up to 4 MB).'),
            'photos.*.mimes' => __('Choose a photo (JPG, PNG or WebP, up to 4 MB).'),
            'photos.*.max' => __('Choose a photo (JPG, PNG or WebP, up to 4 MB).'),
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $seen = [];

                foreach ((array) $this->input('variants', []) as $index => $variant) {
                    $key = mb_strtolower(($variant['size'] ?? '').'|'.($variant['color'] ?? ''));

                    if (isset($seen[$key])) {
                        $validator->errors()->add("variants.{$index}.size", __('This size and color is already in the list.'));
                    }

                    $seen[$key] = true;
                }

                $product = $this->route('product');
                $shop = app(CurrentShop::class)->get();
                $limit = app(ProductLimit::class);

                // Adding a product for sale, or putting a hidden one back up, needs room on the plan.
                if ($this->boolean('is_active', true) && ! ($product instanceof Product && $product->is_active) && $shop !== null && ! $limit->hasRoom($shop)) {
                    $validator->errors()->add('is_active', $limit->message($shop));
                }

                $kept = $product instanceof Product ? $product->photos()->whereNotIn('id', $this->removedPhotoIds())->count() : 0;

                if ($kept + count($this->uploadedPhotos()) > ProductPhoto::MAX) {
                    $validator->errors()->add('photos', __('A product can have up to :count more photos.', ['count' => ProductPhoto::MAX]));
                }
            },
        ];
    }

    /**
     * @return array{name: string, name_en: string|null, description: string|null, ai_notes: string|null, category: string|null, sku: string|null, sell_price: int, is_active: bool, weight_kg: string|null, cost_price?: int}
     */
    public function productAttributes(bool $canSetCost): array
    {
        $attributes = [
            'name' => trim($this->string('name')->toString()),
            'name_en' => self::blankToNull($this->input('name_en')),
            'description' => self::blankToNull($this->input('description')),
            'ai_notes' => self::blankToNull($this->input('ai_notes')),
            'category' => self::blankToNull($this->input('category')),
            'sku' => $this->input('sku'),
            'sell_price' => (int) $this->input('sell_price'),
            'weight_kg' => $this->input('weight_kg') === null ? null : number_format((float) $this->input('weight_kg'), 3, '.', ''),
            'is_active' => $this->boolean('is_active', true),
        ];

        if ($canSetCost) {
            $attributes['cost_price'] = (int) ($this->input('cost_price') ?? 0);
        }

        return $attributes;
    }

    /**
     * @return list<array{id: int|null, size: string|null, color: string|null, stock_qty: int}>
     */
    public function variants(): array
    {
        return array_map(fn (array $variant): array => [
            'id' => isset($variant['id']) ? (int) $variant['id'] : null,
            'size' => $variant['size'] ?? null,
            'color' => $variant['color'] ?? null,
            'stock_qty' => (int) $variant['stock_qty'],
        ], array_values((array) $this->validated('variants')));
    }

    public function uploadedImage(): ?UploadedFile
    {
        $file = $this->file('image');

        return $file instanceof UploadedFile ? $file : null;
    }

    /**
     * @return list<UploadedFile>
     */
    public function uploadedPhotos(): array
    {
        return array_values(array_filter((array) $this->file('photos', []), fn (mixed $file): bool => $file instanceof UploadedFile));
    }

    /**
     * @return list<int>
     */
    public function removedPhotoIds(): array
    {
        return array_values(array_map('intval', array_filter((array) $this->input('remove_photos', []), 'is_numeric')));
    }

    /**
     * Sizes and colors spelled as in the ready lists ("black" → "შავი"). A name that came from Shopify and was not changed
     * stays as it is: Shopify knows the variant by it.
     *
     * @param  list<mixed>  $variants
     * @return list<mixed>
     */
    private function withKnownNames(array $variants): array
    {
        $shop = app(CurrentShop::class)->get();
        $product = $this->route('product');

        if ($shop === null) {
            return $variants;
        }

        $options = new OptionLists($shop);
        $fromShopify = $product instanceof Product ? $product->variants()->whereNotNull('shopify_id')->get()->keyBy('id') : collect();

        return array_map(function (mixed $variant) use ($options, $fromShopify): mixed {
            if (! is_array($variant)) {
                return $variant;
            }

            $id = $variant['id'] ?? null;
            $saved = is_numeric($id) ? $fromShopify->get((int) $id) : null;

            foreach (['size', 'color'] as $option => $field) {
                $value = $variant[$field] ?? null;

                if (is_string($value) && ! ($saved instanceof ProductVariant && $saved->{$field} === trim($value))) {
                    $variant[$field] = $options->canonical($option, $value);
                }
            }

            return $variant;
        }, $variants);
    }

    private static function blankToNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
