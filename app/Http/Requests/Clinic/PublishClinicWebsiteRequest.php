<?php

namespace App\Http\Requests\Clinic;

use App\Http\Requests\Website\ChooseWebsiteAddressRequest;
use App\Services\Website\ClinicLook;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The first deploy of a clinic's website: its address and design, and the look, words and sections the owner shaped in
 * the Studio before there was a site to save them on.
 */
class PublishClinicWebsiteRequest extends ChooseWebsiteAddressRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        if ($this->has('words')) {
            $this->merge(['words' => ClinicLook::squishWords($this->input('words'))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [...parent::rules(), ...ClinicLook::rules()];
    }

    /**
     * Whether the Studio's values came with the request.
     */
    public function hasStudio(): bool
    {
        return $this->has('look') || $this->has('words') || $this->has('sections');
    }

    /**
     * @return array{look: array<string, string>, words: array<string, string|null>, sections: array<string, bool>}
     */
    public function studio(): array
    {
        return ClinicLook::clean($this->validated('look'), $this->validated('words'), $this->validated('sections'));
    }
}
