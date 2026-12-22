<?php

namespace App\Http\Requests\Clinic;

use App\Models\ShopWebsite;
use App\Rules\NoMarkup;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The words on a clinic's website: a short line under its name and a few lines about the clinic.
 */
class SaveClinicWebsiteRequest extends FormRequest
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
            'tagline' => ['nullable', 'string', new NoMarkup, 'max:120'],
            'about' => ['nullable', 'string', 'max:600'],
        ];
    }

    /**
     * What is kept of the words: trimmed, and null when empty.
     *
     * @return array{tagline: string|null, about: string|null}
     */
    public function words(): array
    {
        return [
            'tagline' => trim((string) $this->validated('tagline')) ?: null,
            'about' => trim((string) $this->validated('about')) ?: null,
        ];
    }
}
