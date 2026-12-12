<?php

namespace App\Http\Requests\Website;

use App\Models\ShopWebsite;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A logo the owner uploads for their website. No SVG: it can carry scripts.
 */
class UploadLogoRequest extends FormRequest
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
            'logo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'logo.mimes' => __('Upload a PNG, JPG or WebP picture.'),
            'logo.max' => __('The logo file can be up to 5 MB.'),
        ];
    }
}
