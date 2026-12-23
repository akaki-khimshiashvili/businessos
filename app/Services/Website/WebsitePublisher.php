<?php

namespace App\Services\Website;

use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Models\User;
use App\Services\Booking\BookingPagePublisher;
use App\Services\Website\Hosts\SiteHost;
use App\Services\Website\Hosts\SiteHostException;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Chooses a website's address and puts the site online.
 */
class WebsitePublisher
{
    public function __construct(
        private SiteHost $host,
        private StorefrontBundle $bundle,
        private CurrentShop $currentShop,
        private ProductPhotos $photos,
        private ClinicSiteBundle $clinicSite,
        private BookingPagePublisher $bookingPages,
    ) {}

    public function host(): SiteHost
    {
        return $this->host;
    }

    /**
     * Saves a new address for the shop's website (claiming it on the host first, so a taken name is refused right away).
     *
     * @throws SiteHostException
     */
    public function chooseAddress(Shop $shop, string $subdomain, ?ShopWebsite $website, callable $defaults): ShopWebsite
    {
        $website ??= new ShopWebsite(['shop_id' => $shop->id, ...$defaults()]);
        $renamed = $website->exists && $website->subdomain !== $subdomain;
        $siteId = $this->host->reserve($website, $subdomain);

        $website->fill([
            'subdomain' => $subdomain,
            'host' => $this->host->key(),
            'host_site_id' => $siteId ?? ($website->host === $this->host->key() ? $website->host_site_id : null),
            'url' => $website->published_at !== null || $website->url !== null ? $this->host->addressFor($subdomain) : null,
        ]);
        $oldUrl = $website->getOriginal('url');
        $website->save();

        // The owner saved this same website as the business's address: it moves along, or customers get a dead link.
        $saved = trim((string) ($shop->settings['website_url'] ?? ''));

        if ($renamed && filled($oldUrl) && rtrim($saved, '/') === rtrim((string) $oldUrl, '/')) {
            $shop->update(['settings' => [...($shop->settings ?? []), 'website_url' => $website->url]]);
        }

        // A renamed site on an outside host keeps its files: only the links inside the pages change, so publish again.
        if ($renamed && $website->isPublic() && $this->host->needsFiles()) {
            $website->update(['status' => ShopWebsite::PUBLISHING]);
        }

        return $website;
    }

    /**
     * Puts the current look online (runs in a queued job: an outside host takes a few seconds).
     */
    public function publish(ShopWebsite $website, ?int $userId = null): void
    {
        $shop = Shop::query()->findOrFail($website->shop_id);

        try {
            $this->currentShop->runAs($shop, function () use ($website, $userId, $shop): void {
                // A site moving from one host to another (a token was added) needs the name on the new host first.
                if ($website->host !== $this->host->key()) {
                    $website->host_site_id = $this->host->reserve($website, $website->subdomain);
                    $website->host = $this->host->key();
                }

                $isClinic = $website->template->isClinic();

                if ($isClinic) {
                    // The site's Book buttons lead to the booking page, so it has to be on.
                    $this->bookingPages->publish($shop, $userId !== null ? User::query()->find($userId) : null);
                } else {
                    // Every photo in the sizes pages ask for, ready before buyers arrive.
                    Product::query()->where('is_active', true)->whereNotNull('image_path')->pluck('image_path')
                        ->each(fn (string $path) => $this->photos->prepare($path));
                }

                $website->url = $this->host->addressFor($website->subdomain);
                $files = match (true) {
                    ! $this->host->needsFiles() => [],
                    $isClinic => $this->clinicSite->files($website),
                    default => $this->bundle->files($website),
                };

                $website->fill([
                    'settings' => $isClinic ? [...($website->settings ?? []), 'published_template' => $website->template->value, 'opens_booking' => true] : $website->settings,
                    'url' => $this->host->deploy($website, $files),
                    'status' => ShopWebsite::LIVE,
                    'error' => null,
                    'published_at' => now(),
                    'published_by' => $userId ?? $website->published_by,
                ])->save();
            });
        } catch (Throwable $exception) {
            Log::warning('Website publish failed', ['website' => $website->id, 'error' => $exception->getMessage(), 'detail' => $exception->getPrevious()?->getMessage()]);

            $website->update([
                'status' => ShopWebsite::FAILED,
                'error' => mb_substr($exception instanceof SiteHostException ? $exception->getMessage() : __('Publishing failed. Try again in a few minutes.'), 0, 500),
            ]);
        }
    }
}
