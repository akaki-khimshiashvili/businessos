<?php

namespace App\Http\Requests\Products;

use App\Models\Product;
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
        $this->merge([
            'name' => is_string($this->input('name')) ? preg_replace('/\s+/u', ' ', trim($this->input('name'))) : $this->input('name'),
            'product_ids' => $this->input('product_ids', []),
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'original' => ['nullable', 'string', 'max:60'],
            'name' => ['required', 'string', 'max:60'],
            'name_en' => ['nullable', 'string', 'max:60'],
            'product_ids' => ['array', 'max:5000'],
            'product_ids.*' => ['integer', Rule::exists('products', 'id')->where('shop_id', app(CurrentShop::class)->id())],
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
