<?php

namespace App\Http\Requests\ProfileImport;

use App\Rules\PublicWebsiteAddress;
use App\Support\Net\PublicUrlGuard;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The business's website address (empty removes it). Owner only.
 */
class SaveWebsiteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', app(CurrentShop::class)->get()) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'website_url' => ['nullable', 'string', 'max:255', new PublicWebsiteAddress],
            'read' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The address as it is stored; null when removed.
     */
    public function websiteAddress(): ?string
    {
        return app(PublicUrlGuard::class)->normalize($this->validated('website_url'));
    }
}
