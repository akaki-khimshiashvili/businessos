<?php

namespace App\Services\Website;

use App\Enums\WebsiteTemplate;
use App\Models\Shop;
use App\Models\ShopWebsite;

/**
 * What the clinic's (or appointments business's) website card shows (on the Website page and in Booking settings): the site's status and address,
 * or, before the first deploy, the address the clinic's name makes.
 */
class ClinicWebsitePanel
{
    public function __construct(private WebsitePublisher $publisher, private WebsiteAddresses $addresses) {}

    /**
     * @return array<string, mixed>
     */
    public function props(Shop $shop, bool $canManage): array
    {
        $website = ShopWebsite::query()->first();
        $host = $this->publisher->host();
        $words = $website === null ? null : ClinicLook::fromSettings($website->settings ?? [])['words'];
        $suggestion = $website === null ? ($this->freeAddresses($shop)[0] ?? null) : null;

        return [
            'canManage' => $canManage,
            'studioUrl' => route('clinic-website.studio', [], false),
            'template' => ($website?->template->isClinic() ? $website->template : WebsiteTemplate::Clinic)->value,
            // What is online now (a site published before designs existed is the first one); null before the first deploy.
            'publishedTemplate' => $website?->published_at === null ? null : ($website->settings['published_template'] ?? WebsiteTemplate::Clinic->value),
            'templates' => array_map(fn (WebsiteTemplate $template): array => [
                'value' => $template->value,
                'label' => __($template->label()),
                'description' => __($template->description()),
                'previewUrl' => route('clinic-website.preview', ['template' => $template->value], false),
            ], WebsiteTemplate::clinicOptions()),
            'website' => $website === null ? null : [
                'subdomain' => $website->subdomain,
                'url' => $website->url,
                'status' => $website->status,
                'isPublic' => $website->isPublic(),
                'error' => $website->error,
                'publishedAt' => $website->published_at?->locale(app()->getLocale())->translatedFormat('j F, H:i'),
                'tagline' => $words['tagline'] ?? '',
                'about' => $words['about'] ?? '',
            ],
            'suggestion' => $suggestion,
            'bookingUrl' => $shop->booking_page_enabled && $shop->booking_slug !== null ? route('book.show', $shop->booking_slug) : null,
            'host' => [
                'key' => $host->key(),
                // The address with a placeholder for the name, e.g. "https://{name}.netlify.app".
                'pattern' => str_replace('xxname', '{name}', $host->addressFor('xxname')),
            ],
        ];
    }

    /**
     * The address used when a name makes no valid one.
     */
    public static function fallbackName(Shop $shop): string
    {
        return ($shop->isAppointments() ? 'studio-' : 'clinic-').$shop->id;
    }

    /**
     * The clinic's name as an address, then close alternatives, free in this app.
     *
     * @return list<string>
     */
    public function freeAddresses(Shop $shop): array
    {
        $wanted = WebsiteAddresses::fromName($shop->name);

        if (! WebsiteAddresses::isValid($wanted)) {
            $wanted = self::fallbackName($shop);
        }

        return array_values(array_filter(
            [$wanted, ...$this->addresses->alternatives($wanted, $shop->city, 5)],
            fn (string $name): bool => WebsiteAddresses::isValid($name) && ! $this->addresses->isTaken($name),
        ));
    }
}
