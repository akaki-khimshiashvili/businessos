<?php

namespace App\Http\Requests\Products;

use App\Models\Product;
use App\Rules\NoMarkup;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A category made or edited on the Categories page: its name and the products on it. "original" is the name it had
 * (editing), so a new name renames it on every product.
 */
class SaveProductCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Product::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $ids = $this->input('product_ids', []);

        $this->merge([
            'name' => is_string($this->input('name')) ? preg_replace('/\s+/u', ' ', trim($this->input('name'))) : $this->input('name'),
            // Sent with an uploaded photo they come as one "1,2,3" text: a big shop's list as separate form fields
            // would be cut off at PHP's limit on their number.
            'product_ids' => is_string($ids) ? array_values(array_filter(explode(',', $ids), fn (string $id): bool => $id !== '')) : $ids,
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'original' => ['nullable', 'string', new NoMarkup, 'max:60'],
            'name' => ['required', 'string', new NoMarkup, 'max:60'],
            'name_en' => ['nullable', 'string', new NoMarkup, 'max:60'],
            'product_ids' => ['array', 'max:5000'],
            'product_ids.*' => ['integer', Rule::exists('products', 'id')->where('shop_id', app(CurrentShop::class)->id())],
            /* The category's photo on the website; "keep" (or left out) leaves it as it is. */
            'photo_source' => ['sometimes', Rule::in(['keep', 'auto', 'product', 'upload'])],
            'photo_product_id' => ['nullable', 'required_if:photo_source,product', 'integer', Rule::exists('products', 'id')->where('shop_id', app(CurrentShop::class)->id())->whereNotNull('image_path')],
            'photo' => ['nullable', 'required_if:photo_source,upload', 'file', 'mimes:jpg,jpeg,png,webp', 'max:15360'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'photo_product_id.required_if' => __('Choose a product with a photo.'),
            'photo.required_if' => __('Choose a photo to upload.'),
        ];
    }

    /**
     * @return list<int>
     */
    public function productIds(): array
    {
        return array_values(array_unique(array_map(intval(...), $this->validated('product_ids') ?? [])));
    }
}
