<?php

namespace App\Http\Requests\Clinic;

use App\Models\ShopWebsite;
use App\Services\Website\ClinicLook;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The clinic website's Studio: the design, and the owner's look, words and sections on top of it (used to save a draft
 * and to save for real).
 */
class SaveClinicStudioRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', ShopWebsite::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('words')) {
            $this->merge(['words' => ClinicLook::squishWords($this->input('words'))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'template' => ['required', 'string', Rule::in(SaveClinicTemplateRequest::values())],
            ...ClinicLook::rules(),
        ];
    }

    /**
     * What is kept: the design with the cleaned look, words and sections.
     *
     * @return array{template: string, look: array<string, string>, words: array<string, string|null>, sections: array<string, bool>}
     */
    public function studio(): array
    {
        return ['template' => $this->validated('template'), ...ClinicLook::clean($this->validated('look'), $this->validated('words'), $this->validated('sections'))];
    }
}
