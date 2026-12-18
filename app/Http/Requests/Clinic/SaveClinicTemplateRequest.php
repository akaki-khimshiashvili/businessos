<?php

namespace App\Http\Requests\Clinic;

use App\Enums\WebsiteTemplate;
use App\Models\ShopWebsite;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The design the owner picked for the clinic's website: one of the four clinic designs.
 */
class SaveClinicTemplateRequest extends FormRequest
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
            'template' => ['required', 'string', Rule::in(self::values())],
        ];
    }

    /**
     * The values of the four clinic designs.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (WebsiteTemplate $template): string => $template->value, WebsiteTemplate::clinicOptions());
    }
}
