<?php

namespace App\Http\Requests\Website;

use App\Models\Product;
use App\Models\ShopWebsite;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A photo for the top of the home page: one the owner uploads, or a product's photo, with the part they framed.
 */
class UploadHeroPhotoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', ShopWebsite::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'photo' => ['required_without:product', 'nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:15360'],
            'product' => ['required_without:photo', 'nullable', 'integer'],
            'crop' => ['required', 'array'],
            'crop.x' => ['required', 'numeric', 'between:0,1'],
            'crop.y' => ['required', 'numeric', 'between:0,1'],
            'crop.width' => ['required', 'numeric', 'gt:0', 'max:1'],
            'crop.height' => ['required', 'numeric', 'gt:0', 'max:1'],
        ];
    }

    /**
     * The product whose photo is used (it must have one).
     */
    public function product(): ?Product
    {
        if (! $this->filled('product') || $this->hasFile('photo')) {
            return null;
        }

        return Product::query()->whereNotNull('image_path')->findOrFail($this->integer('product'));
    }

    /**
     * @return array{x: float, y: float, width: float, height: float}
     */
    public function crop(): array
    {
        return [
            'x' => (float) $this->input('crop.x'),
            'y' => (float) $this->input('crop.y'),
            'width' => (float) $this->input('crop.width'),
            'height' => (float) $this->input('crop.height'),
        ];
    }
}
