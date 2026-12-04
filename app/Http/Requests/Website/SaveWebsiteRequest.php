<?php

namespace App\Http\Requests\Website;

use App\Enums\WebsiteTemplate;
use App\Models\ShopWebsite;
use App\Services\Website\HeroPhotos;
use App\Services\Website\StorefrontBundle;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * How the website looks and what it says: the template, a short line under the shop's name, a few words about the
 * shop, whether sold-out items stay visible, and which "Order on …" buttons it shows.
 */
class SaveWebsiteRequest extends FormRequest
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
            'template' => ['required', Rule::enum(WebsiteTemplate::class)],
            'tagline' => ['nullable', 'string', 'max:120'],
            'about' => ['nullable', 'string', 'max:600'],
            'show_sold_out' => ['boolean'],
            'contacts' => ['array'],
            'contacts.instagram' => ['boolean'],
            'contacts.messenger' => ['boolean'],
            'contacts.whatsapp' => ['boolean'],
            'hero_photos' => ['sometimes', 'array', 'max:'.HeroPhotos::MAX],
            'hero_photos.*.id' => ['required', 'uuid'],
            'hero_photos.*.product' => ['nullable', 'integer'],
            'look' => ['sometimes', 'array'],
            'look.accent' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'look.titleFont' => ['nullable', Rule::in(StorefrontBundle::fontIds())],
            'look.bodyFont' => ['nullable', Rule::in(StorefrontBundle::fontIds())],
            'look.ctaLabel' => ['nullable', 'string', 'max:'.ShopWebsite::CTA_LABEL_MAX],
            ...collect(ShopWebsite::LOOK)->except(['accent', 'titleFont', 'bodyFont', 'ctaLabel'])->mapWithKeys(fn (array $options, string $key): array => [
                "look.{$key}" => ['nullable', Rule::in($options)],
            ])->all(),
        ];
    }

    /**
     * @return array{tagline: string|null, about: string|null, show_sold_out: bool, contacts: array{instagram: bool, messenger: bool, whatsapp: bool}, look?: array<string, string|int>, hero_photos?: list<array{id: string, product: int|null}>}
     */
    public function websiteSettings(): array
    {
        return [
            ...($this->has('look') ? ['look' => ShopWebsite::cleanLook($this->input('look'))] : []),
            ...($this->has('hero_photos') ? ['hero_photos' => app(HeroPhotos::class)->clean((int) app(CurrentShop::class)->id(), $this->input('hero_photos'))] : []),
            'tagline' => trim((string) $this->input('tagline')) ?: null,
            'about' => trim((string) $this->input('about')) ?: null,
            'show_sold_out' => $this->boolean('show_sold_out', true),
            'contacts' => [
                'instagram' => $this->boolean('contacts.instagram', true),
                'messenger' => $this->boolean('contacts.messenger', true),
                'whatsapp' => $this->boolean('contacts.whatsapp', true),
            ],
        ];
    }
}
