<?php

namespace App\Services\Website;

use App\Enums\WebsiteTemplate;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Services\Booking\BookingLink;
use App\Services\Booking\PublicBooking;
use App\Support\BookingRules;
use App\Support\Duration;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Facades\App;

/**
 * A clinic's website for an outside host: one static page with its services and doctors, and Book buttons that open
 * the booking form on it (booking-js); the clinic's page in this app is the way out when the form cannot load. The page loads the live services and doctors
 * (catalogHtml, also served at /storefront/{name}/clinic.html) when it opens, so prices need no new publish.
 */
class ClinicSiteBundle
{
    /** @var array<int, bool> Per shop: whether its booking address is a saved one (not the preview's stand-in). */
    private array $realSlugs = [];

    public function __construct(private CurrentShop $currentShop, private PublicBooking $booking) {}

    /**
     * Every file of the site: path => contents.
     *
     * @return array<string, string>
     */
    public function files(ShopWebsite $website): array
    {
        return [
            'index.html' => $this->page($website),
            'robots.txt' => "User-agent: *\nAllow: /\n",
            '_redirects' => "/*  /index.html  200\n",
        ];
    }

    /**
     * The whole page. With $live the page refreshes its services and doctors from the app when it opens. $state is the
     * look, words and sections to draw (the site's saved ones by default; a preview passes the editor's draft) and
     * $preview adds what the editor needs: hidden sections are kept (switched off) and the page listens for changes.
     * $nonce marks the page's scripts for the content policy when this app serves it.
     *
     * @param  array{look?: array<string, string>, words?: array<string, string|null>, sections?: array<string, bool>}|null  $state
     */
    public function page(ShopWebsite $website, bool $live = true, ?WebsiteTemplate $template = null, ?array $state = null, bool $preview = false, ?string $nonce = null): string
    {
        return $this->inClinic($website, function (Shop $shop) use ($website, $live, $template, $state, $preview, $nonce): string {
            $state ??= ClinicLook::saved($website);
            $words = $state['words'] ?? [];
            $look = $state['look'] ?? [];
            $sections = ClinicLook::clean([], [], $state['sections'] ?? [])['sections'];
            $design = ClinicLook::design($template ?? $website->template);
            $clinic = $this->clinic($shop, $words);
            $description = $clinic['tagline'] ?? $clinic['defaultTagline'] ?? $clinic['about'];
            $catalogHtml = $this->catalogMarkup($shop, $sections, $preview);
            $site = SiteWords::forShop($shop);
            preg_match_all('/data-count-(services|doctors|languages)="(\d+)"/', $catalogHtml, $found);

            return view('clinic-site', [
                'clinic' => $clinic,
                'site' => $site,
                'meta' => [
                    'title' => $shop->name,
                    'description' => $description !== null ? mb_substr($description, 0, 200) : null,
                    'image' => null,
                    'url' => $website->url,
                ],
                'accent' => $look['accent'] ?? ClinicLook::defaults($design)['accent'],
                'lookCss' => ClinicLook::css($look, $design),
                'fontHref' => ClinicLook::fontHref($look, $design),
                'themeColors' => ClinicLook::pageColors($look, $design),
                'lookTheme' => $look['theme'] ?? 'auto',
                'sections' => $sections,
                'preview' => $preview,
                'nonce' => $nonce,
                'lookSpec' => $preview ? ClinicLook::spec($design) : null,
                'catalogHtml' => $catalogHtml,
                'stats' => array_map('intval', array_combine($found[1], $found[2]) ?: []),
                'bookingApi' => route('storefront.booking.config', ['subdomain' => $website->subdomain]),
                'liveUrl' => $live ? route('storefront.clinic', ['subdomain' => $website->subdomain]) : null,
                'locale' => $shop->buyerLanguage(),
                'template' => $design->value,
            ])->render();
        });
    }

    /**
     * The services and doctors as HTML, for the page and for the live refresh.
     */
    public function catalogHtml(ShopWebsite $website): string
    {
        return $this->inClinic($website, fn (Shop $shop): string => $this->catalogMarkup($shop, ClinicLook::saved($website)['sections']));
    }

    /**
     * @param  callable(Shop): string  $callback
     */
    private function inClinic(ShopWebsite $website, callable $callback): string
    {
        $shop = Shop::query()->findOrFail($website->shop_id);
        // A preview before the booking page exists still needs a link to point at (never saved).
        $savedSlug = $shop->booking_slug;
        $shop->booking_slug ??= $shop->isAppointments() ? 'your-business' : 'your-clinic';
        $this->realSlugs[$shop->id] = $savedSlug !== null;

        $previous = App::getLocale();
        App::setLocale($shop->buyerLanguage());

        try {
            return $this->currentShop->runAs($shop, fn (): string => $callback($shop));
        } finally {
            App::setLocale($previous);
        }
    }

    /**
     * @param  array<string, bool>  $sections
     */
    private function catalogMarkup(Shop $shop, array $sections, bool $preview = false): string
    {
        $catalog = $this->booking->catalog($shop);
        $doctorNames = collect($catalog['doctors'])->pluck('name', 'id');
        $currency = $shop->currency();

        $services = collect($catalog['services'])->map(function (array $service) use ($currency, $doctorNames): array {
            $offers = collect($service['offers']);
            $prices = $offers->pluck('price')->filter(fn (mixed $price): bool => $price !== null);
            $minutes = $offers->pluck('durationMinutes')->filter()->min() ?? $service['durationMinutes'];
            $price = $prices->isEmpty() ? null : (int) $prices->min();
            $from = $price !== null && ($service['priceFrom'] || $prices->unique()->count() > 1 || $offers->contains(fn (array $offer): bool => $offer['priceFrom']));

            // Struck through next to the price: the regular price behind the cheapest sale price shown.
            $was = $offers->filter(fn (array $offer): bool => $offer['price'] === $price)->pluck('wasPrice')->filter()->min();

            return [
                'id' => $service['id'],
                'was' => $was === null ? null : Money::price((int) $was, null, $currency),
                'category' => (string) ($service['category'] ?? ''),
                'name' => $service['name'],
                'description' => $service['description'],
                'includes' => $service['includes'] === [] ? null : __('Includes: :services', ['services' => implode(', ', $service['includes'])]),
                'price' => $price === null ? null : ($from && $price !== 0 ? __('from :amount', ['amount' => Money::price($price, null, $currency)]) : Money::price($price, null, $currency)),
                'duration' => $minutes ? Duration::format((int) $minutes) : null,
                'doctorIds' => $offers->pluck('doctorId')->unique()->values()->all(),
                'doctors' => $offers->pluck('doctorId')->unique()->map(fn (int $id): ?string => $doctorNames->get($id))->filter()->implode(' | '),
            ];
        })->groupBy('category')->all();

        $doctors = array_map(fn (array $doctor): array => [
            ...$doctor,
            'experience' => $doctor['experienceYears'] ? __(':count years of experience', ['count' => $doctor['experienceYears']]) : null,
            'languages' => $doctor['languages'] === [] ? null : implode(' · ', array_map(fn (string $code): string => mb_strtoupper($code), $doctor['languages'])),
        ], $catalog['doctors']);

        return view('clinic-site.catalog', [
            'bookUrl' => route('book.show', [$shop->booking_slug, BookingLink::STAY => 1]),
            'canBook' => $this->canBook($shop),
            'services' => $services,
            'doctors' => $doctors,
            'locale' => $shop->buyerLanguage(),
            'sections' => $sections,
            'preview' => $preview,
            'site' => SiteWords::forShop($shop),
        ])->render();
    }

    /**
     * Whether the page may offer its Book buttons. An appointments business hides them while its booking page is switched
     * off, has no address of its own yet or has nothing to book (the buttons would lead to a dead page); a clinic always shows them.
     */
    private function canBook(Shop $shop): bool
    {
        if (! $shop->isAppointments()) {
            return true;
        }

        return $shop->booking_page_enabled
            && ($this->realSlugs[$shop->id] ?? true)
            && $this->booking->catalog($shop)['services'] !== [];
    }

    /**
     * What the page says about the clinic itself: only what exists.
     *
     * @param  array<string, string|null>  $words
     * @return array{name: string, label: string, headline: string, bookUrl: string, ctaLabel: string|null, tagline: string|null, defaultTagline: string|null, about: string|null, address: string|null, phone: string|null, timezone: string, hours: list<array{weekday: int, day: string, time: string, ranges: list<array{string, string}>}>, canBook: bool}
     */
    private function clinic(Shop $shop, array $words): array
    {
        $address = trim(implode(', ', array_filter([$shop->address, $shop->city])));

        return [
            'name' => $shop->name,
            // The small line over the headline when there is no address: what the place is.
            'label' => $shop->isAppointments() ? __($shop->appointmentKind()->label()) : __('Clinic'),
            'headline' => $words['headline'] ?? $shop->name,
            'bookUrl' => route('book.show', [$shop->booking_slug, BookingLink::STAY => 1]),
            'canBook' => $this->canBook($shop),
            'ctaLabel' => $words['ctaLabel'] ?? null,
            'tagline' => $words['tagline'] ?? null,
            // What the owner has not written yet: an appointments business says what its kind promises (a clinic says nothing).
            'defaultTagline' => $shop->isAppointments() ? __($shop->appointmentKind()->tagline()) : null,
            'about' => $words['about'] ?? null,
            'address' => $address !== '' ? $address : null,
            'phone' => $shop->phone,
            'timezone' => $shop->timezone(),
            'hours' => $this->hours(BookingRules::for($shop)->hours, $shop->buyerLanguage(), $shop->isAppointments()),
        ];
    }

    /**
     * The opening hours by weekday (Monday first); a day without hours is left out.
     *
     * @param  list<array{weekday: int, start: string, end: string}>  $rows
     * @return list<array{weekday: int, day: string, time: string, ranges: list<array{string, string}>}>
     */
    private function hours(array $rows, string $locale, bool $showClosedDays = false): array
    {
        $days = [];

        foreach ($rows as $row) {
            $days[$row['weekday']][] = [$row['start'], $row['end']];
        }

        if ($showClosedDays && $days !== []) {
            foreach (range(1, 7) as $weekday) {
                $days[$weekday] ??= [];
            }
        }

        ksort($days);

        return array_values(array_map(
            fn (int $weekday): array => [
                'weekday' => $weekday,
                'ranges' => $days[$weekday],
                'day' => now()->startOfWeek()->addDays($weekday - 1)->locale($locale)->isoFormat('dddd'),
                'time' => $days[$weekday] === [] ? __('Closed') : implode(', ', array_map(fn (array $range): string => $range[0].'–'.$range[1], $days[$weekday])),
            ],
            array_keys($days),
        ));
    }
}
