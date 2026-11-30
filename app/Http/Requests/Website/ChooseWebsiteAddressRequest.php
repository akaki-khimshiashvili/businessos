<?php

namespace App\Http\Requests\Website;

use App\Models\Scopes\ShopScope;
use App\Models\ShopWebsite;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The name in the website's address: ninos-butiki → ninos-butiki.netlify.app. Latin letters, digits and dashes,
 * like any web address; unique across all shops.
 */
class ChooseWebsiteAddressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', ShopWebsite::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['subdomain' => self::normalize((string) $this->input('subdomain'))]);
    }

    /**
     * Lower case, spaces and underscores as dashes, no dashes at the ends.
     */
    public static function normalize(string $name): string
    {
        return trim((string) preg_replace('/[\s_]+/', '-', mb_strtolower(trim($name))), '-');
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $current = ShopWebsite::query()->value('id');

        return [
            'subdomain' => [
                'required', 'string', 'min:3', 'max:40',
                'regex:/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/',
                'not_regex:/--/',
                Rule::notIn(ShopWebsite::RESERVED),
                Rule::unique('shop_websites', 'subdomain')->ignore($current),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'subdomain.regex' => __('Use Latin letters, numbers and dashes, like ninos-boutique.'),
            'subdomain.not_regex' => __('Use Latin letters, numbers and dashes, like ninos-boutique.'),
            'subdomain.not_in' => __('This address is taken. Try another name.'),
            'subdomain.unique' => __('This address is taken. Try another name.'),
            'subdomain.min' => __('At least 3 characters.'),
            'subdomain.max' => __('At most 40 characters.'),
        ];
    }

    /**
     * Whether another shop already uses the name (for the live check while typing).
     */
    public static function isTaken(string $name): bool
    {
        $shopId = app(CurrentShop::class)->id();

        return in_array($name, ShopWebsite::RESERVED, true)
            || ShopWebsite::withoutGlobalScope(ShopScope::class)->where('subdomain', $name)->where('shop_id', '!=', $shopId)->exists();
    }
}
