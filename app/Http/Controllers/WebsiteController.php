<?php

namespace App\Http\Controllers;

use App\Enums\ChannelProvider;
use App\Enums\WebsiteTemplate;
use App\Http\Requests\Website\ChooseWebsiteAddressRequest;
use App\Http\Requests\Website\SaveWebsiteRequest;
use App\Http\Requests\Website\UploadHeroPhotoRequest;
use App\Http\Requests\Website\UploadLogoRequest;
use App\Jobs\PublishWebsite;
use App\Models\ChannelConnection;
use App\Models\Product;
use App\Models\ShopifyStore;
use App\Models\ShopWebsite;
use App\Services\Catalog\ProductService;
use App\Services\Website\HeroPhotos;
use App\Services\Website\Hosts\SiteHostException;
use App\Services\Website\ShopLogo;
use App\Services\Website\StorefrontBundle;
use App\Services\Website\StorefrontCatalog;
use App\Services\Website\WebsiteAddresses;
use App\Services\Website\WebsitePublisher;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The shop's own website: choosing its address, its look, and putting it online. The products on it come from the
 * catalog by themselves (live), grouped by category.
 */
class WebsiteController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private WebsitePublisher $publisher, private WebsiteAddresses $addresses) {}

    public function index(Request $request): Response|RedirectResponse
    {
        Gate::authorize('view', ShopWebsite::class);

        $store = ShopifyStore::query()->first();

        if ($store !== null) {
            return Inertia::render('Website/Index', [
                'website' => null,
                'canManage' => false,
                'shopify' => ['name' => $store->name, 'url' => $store->publicUrl()],
            ]);
        }

        $website = ShopWebsite::query()->first();
        $canManage = $request->user()?->can('manage', ShopWebsite::class) ?? false;

        if ($website === null) {
            return $canManage ? redirect()->route('website.address') : Inertia::render('Website/Index', ['website' => null, 'canManage' => false]);
        }

        return Inertia::render('Website/Index', $this->pageProps($website, $canManage));
    }

    /**
     * The website editor, opened in its own tab: the website fills the screen, and the owner goes through the choices
     * step by step (template, colors, type, layout, words, order buttons, publish). Owners only.
     */
    public function studio(): Response|RedirectResponse
    {
        Gate::authorize('manage', ShopWebsite::class);

        $website = ShopWebsite::query()->first();

        if ($website === null) {
            return redirect()->route('website.address');
        }

        return Inertia::render('Website/Studio', [
            ...$this->pageProps($website, true),
            // Products with a photo, for "Use a product photo" in the Photos step.
            'heroProducts' => Product::query()->where('is_active', true)->whereNotNull('image_path')->latest()->limit(300)->get(['id', 'name', 'image_path'])
                ->map(fn (Product $product): array => ['id' => $product->id, 'name' => $product->name, 'imageUrl' => ProductService::imageUrl($product), 'thumbUrl' => ProductService::thumbUrl($product)])->all(),
        ]);
    }

    /**
     * What the overview page and the editor show: the website, where it lives, the templates and fonts, the channels
     * the order buttons can lead to, and the shelves.
     *
     * @return array<string, mixed>
     */
    private function pageProps(ShopWebsite $website, bool $canManage): array
    {
        $shop = $this->currentShop->get();
        $connections = ChannelConnection::query()->where('is_demo', false)->get();
        $instagram = $connections->first(fn (ChannelConnection $connection): bool => $connection->provider === ChannelProvider::Instagram && filled($connection->username));
        $facebook = $connections->first(fn (ChannelConnection $connection): bool => $connection->provider === ChannelProvider::Facebook);

        return [
            'website' => [
                'subdomain' => $website->subdomain,
                'url' => $website->url,
                'status' => $website->status,
                'isPublic' => $website->isPublic(),
                'error' => $website->error,
                'publishedAt' => $website->published_at?->locale(app()->getLocale())->translatedFormat('j F, H:i'),
                'template' => $website->template->value,
                'look' => (object) $website->look(),
                'heroPhotos' => $this->heroPhotoProps($website->heroPhotos()),
                'logo' => $this->logoProps($website->logo()),
                'logoUpload' => (bool) config('businessos.website.logo_upload'),
                'tagline' => $website->tagline() ?? '',
                'about' => $website->about() ?? '',
                'showSoldOut' => $website->showsSoldOut(),
                'contacts' => [
                    'instagram' => $website->offersContact('instagram'),
                    'messenger' => $website->offersContact('messenger'),
                    'whatsapp' => $website->offersContact('whatsapp'),
                ],
            ],
            'host' => ['key' => $website->host, 'address' => $this->publisher->host()->addressFor($website->subdomain)],
            'templates' => WebsiteTemplate::values(),
            // Every website font, with its stylesheet, for the Style card's font picker (its samples).
            'fonts' => StorefrontBundle::fontChoices(),
            'recommendedTemplate' => WebsiteTemplate::forShopType($shop->type())->value,
            // Where the "Order on …" buttons can lead (null: nothing to link to yet).
            'channels' => [
                'instagram' => $instagram !== null ? '@'.$instagram->username : null,
                'messenger' => $facebook?->name,
                'whatsapp' => filled($shop?->phone) ? $shop->phone : null,
            ],
            'shelves' => [
                'categories' => Product::query()->where('is_active', true)->whereNotNull('category')
                    ->selectRaw('category, count(*) as products')->groupBy('category')->orderByDesc('products')->get()
                    ->map(fn (Product $row): array => ['name' => (string) $row->category, 'count' => (int) $row->getAttribute('products')])->all(),
                'uncategorized' => Product::query()->where('is_active', true)->whereNull('category')->count(),
                'products' => Product::query()->where('is_active', true)->count(),
            ],
            // Changes the owner made in the editor and left without saving, to pick up where they stopped.
            'draft' => $this->draftProps($website),
            'canManage' => $canManage,
        ];
    }

    /**
     * @return array{template: string, look: object, hero_photos: list<array{id: string, product: int|null, image: string}>, tagline: string, about: string, show_sold_out: bool, contacts: array<string, bool>, savedAt: string}|null
     */
    private function draftProps(ShopWebsite $website): ?array
    {
        $draft = $website->draft();

        if ($draft === null) {
            return null;
        }

        return [
            'template' => $draft['template'],
            'look' => (object) ShopWebsite::cleanLook($draft['look'] ?? []),
            'hero_photos' => $this->heroPhotoProps(app(HeroPhotos::class)->clean($website->shop_id, $draft['hero_photos'] ?? [])),
            // A draft from before logos keeps the website's own.
            'logo' => $this->logoProps(array_key_exists('logo', $draft) ? app(ShopLogo::class)->clean($website->shop_id, $draft['logo']) : $website->logo()),
            'tagline' => (string) ($draft['tagline'] ?? ''),
            'about' => (string) ($draft['about'] ?? ''),
            'show_sold_out' => (bool) ($draft['show_sold_out'] ?? true),
            'contacts' => [
                'instagram' => (bool) ($draft['contacts']['instagram'] ?? true),
                'messenger' => (bool) ($draft['contacts']['messenger'] ?? true),
                'whatsapp' => (bool) ($draft['contacts']['whatsapp'] ?? true),
            ],
            'savedAt' => $draft['saved_at']->locale(app()->getLocale())->translatedFormat('j F, H:i'),
        ];
    }

    /**
     * @return list<string>
     */
    private function draftPhotoIds(ShopWebsite $website): array
    {
        $photos = $website->draft()['hero_photos'] ?? [];

        return array_values(array_filter(array_map(fn (mixed $photo): mixed => is_array($photo) ? ($photo['id'] ?? null) : null, is_array($photos) ? $photos : []), 'is_string'));
    }

    /**
     * @param  array{id: string, tone: string|null}|null  $logo
     * @return array{id: string, tone: string|null, image: string}|null
     */
    private function logoProps(?array $logo): ?array
    {
        return $logo === null ? null : [...$logo, 'image' => route('website.logo.image', ['logo' => $logo['id']])];
    }

    /**
     * The logos the saved website and its draft point to.
     *
     * @return list<string>
     */
    private function logoIds(ShopWebsite $website): array
    {
        return array_values(array_filter([$website->logo()['id'] ?? null, $website->draft()['logo']['id'] ?? null], 'is_string'));
    }

    /**
     * Makes an uploaded picture into a logo. It shows on the website once the owner saves.
     */
    public function uploadLogo(UploadLogoRequest $request, ShopLogo $logos): JsonResponse
    {
        abort_unless((bool) config('businessos.website.logo_upload'), 404);

        try {
            $id = $logos->store((int) $this->currentShop->id(), (string) $request->file('logo')?->get());
        } catch (RuntimeException) {
            return response()->json(['message' => __('This file is not a photo the website can show. Try a JPG or PNG.')], 422);
        }

        return response()->json($this->logoProps($logos->clean((int) $this->currentShop->id(), ['id' => $id])));
    }

    /**
     * A logo for the team's own pages (the editor and the preview).
     */
    public function logoImage(string $logo): StreamedResponse
    {
        Gate::authorize('view', ShopWebsite::class);

        $path = ShopLogo::path((int) $this->currentShop->id(), $logo);
        abort_unless(Storage::disk(config('filesystems.default'))->exists($path), 404);

        return Storage::disk(config('filesystems.default'))->response($path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    /**
     * @param  list<array{id: string, product: int|null}>  $photos
     * @return list<array{id: string, product: int|null, image: string}>
     */
    private function heroPhotoProps(array $photos): array
    {
        return array_map(fn (array $photo): array => [...$photo, 'image' => route('website.hero.image', ['photo' => $photo['id']])], $photos);
    }

    /**
     * Makes a photo for the top of the home page from an upload or a product's photo, cut to the part the owner
     * framed. It shows on the website once the owner saves.
     */
    public function uploadHeroPhoto(UploadHeroPhotoRequest $request, HeroPhotos $photos): JsonResponse
    {
        $product = $request->product();

        try {
            $bytes = $product !== null
                ? (string) Storage::disk(config('filesystems.default'))->get((string) $product->image_path)
                : (string) $request->file('photo')?->get();
            $id = $photos->store((int) $this->currentShop->id(), $bytes, $request->crop());
        } catch (RuntimeException) {
            return response()->json(['message' => __('This file is not a photo the website can show. Try a JPG or PNG.')], 422);
        }

        return response()->json(['id' => $id, 'product' => $product?->id, 'image' => route('website.hero.image', ['photo' => $id])]);
    }

    /**
     * A hero photo for the team's own pages (the editor and the preview), before and after it is saved.
     */
    public function heroImage(string $photo): StreamedResponse
    {
        Gate::authorize('view', ShopWebsite::class);

        $path = HeroPhotos::path((int) $this->currentShop->id(), $photo);
        abort_unless(Storage::disk(config('filesystems.default'))->exists($path), 404);

        return Storage::disk(config('filesystems.default'))->response($path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    /**
     * Keeps the editor's unsaved changes as a draft (sent a moment after each change, and as the tab closes), so
     * leaving by accident loses nothing. The website itself does not change until "Save".
     */
    public function saveDraft(SaveWebsiteRequest $request): JsonResponse
    {
        $website = ShopWebsite::query()->firstOrFail();
        $website->update(['settings' => [
            ...($website->settings ?? []),
            'draft' => [
                'template' => $request->validated('template'),
                ...$request->websiteSettings(),
                'saved_at' => now()->toIso8601String(),
            ],
        ]]);

        return response()->json(['saved' => true]);
    }

    /**
     * Throws the draft away: the editor goes back to the saved website.
     */
    public function discardDraft(): JsonResponse
    {
        Gate::authorize('manage', ShopWebsite::class);

        $website = ShopWebsite::query()->firstOrFail();
        // Photos made only for the draft go with it.
        $unused = array_values(array_diff($this->draftPhotoIds($website), array_column($website->heroPhotos(), 'id')));
        $logos = array_values(array_diff($this->logoIds($website), [$website->logo()['id'] ?? null]));
        $website->forgetDraft();
        app(HeroPhotos::class)->forget($website->shop_id, $unused);
        app(ShopLogo::class)->forget($website->shop_id, $logos);

        return response()->json(['saved' => false]);
    }

    public function update(SaveWebsiteRequest $request): RedirectResponse
    {
        $website = ShopWebsite::query()->firstOrFail();
        // Saved for real: the draft it may have come from is done with, and hero photos taken out are removed.
        $before = [...array_column($website->heroPhotos(), 'id'), ...$this->draftPhotoIds($website)];
        $logos = $this->logoIds($website);
        $website->update([
            'template' => $request->validated('template'),
            'settings' => [...array_diff_key($website->settings ?? [], ['draft' => true]), ...$request->websiteSettings()],
        ]);

        if ($request->has('hero_photos')) {
            app(HeroPhotos::class)->forget($website->shop_id, array_values(array_diff($before, array_column($website->heroPhotos(), 'id'))));
        }

        if ($request->has('logo')) {
            app(ShopLogo::class)->forget($website->shop_id, array_values(array_diff($logos, [$website->logo()['id'] ?? null])));
        }

        // A site on an outside host carries its look in its own pages (so the first paint is already right); without a
        // fresh upload it would draw the old look, then switch to the new one once the live catalog arrives.
        if ($website->wasChanged() && $website->isPublic() && $website->host !== 'local' && $website->status !== ShopWebsite::PUBLISHING) {
            $website->update(['status' => ShopWebsite::PUBLISHING, 'error' => null]);
            PublishWebsite::dispatch($website->id, $request->user()?->id);
            Inertia::flash('success', __('Saved. Publishing… It takes a few seconds.'));

            return back();
        }

        Inertia::flash('success', $website->isPublic() ? __('Saved. The website shows it within a minute.') : __('Saved.'));

        return back();
    }

    public function publish(Request $request): RedirectResponse
    {
        Gate::authorize('manage', ShopWebsite::class);

        $website = ShopWebsite::query()->firstOrFail();

        if ($website->status === ShopWebsite::PUBLISHING) {
            return back();
        }

        $website->update(['status' => ShopWebsite::PUBLISHING, 'error' => null]);
        PublishWebsite::dispatch($website->id, $request->user()?->id);
        Inertia::flash('success', __('Publishing… It takes a few seconds.'));

        return back();
    }

    /**
     * Takes the website offline: buyers see a "closed for now" page until it is published again.
     */
    public function takeOffline(): RedirectResponse
    {
        Gate::authorize('manage', ShopWebsite::class);

        ShopWebsite::query()->firstOrFail()->update(['status' => ShopWebsite::OFFLINE]);
        Inertia::flash('success', __('The website is offline. Publish it again any time.'));

        return back();
    }

    public function address(): Response
    {
        Gate::authorize('manage', ShopWebsite::class);

        $website = ShopWebsite::query()->first();
        $shop = $this->currentShop->get();
        $fromName = WebsiteAddresses::fromName((string) $shop?->name);
        $nameIsFree = WebsiteAddresses::isValid($fromName) && ! $this->addresses->isTaken($fromName);

        return Inertia::render('Website/Address', [
            'current' => $website?->subdomain,
            'isPublic' => $website?->isPublic() ?? false,
            // The shop's name as an address, or (taken) the closest free one.
            'suggestion' => $nameIsFree ? $fromName : ($this->addresses->alternatives($fromName, $shop?->city, 1)[0] ?? null),
            'shopName' => $shop?->name,
            'followName' => $website?->followsShopName() ?? true,
            'host' => [
                'key' => $this->publisher->host()->key(),
                // The address with a placeholder for the name, e.g. "https://{name}.netlify.app".
                'pattern' => str_replace('xxname', '{name}', $this->publisher->host()->addressFor('xxname')),
            ],
        ]);
    }

    public function saveAddress(ChooseWebsiteAddressRequest $request): RedirectResponse
    {
        $shop = $this->currentShop->get();
        $existing = ShopWebsite::query()->first();
        $isNew = $existing === null;
        $previous = $existing?->subdomain;

        try {
            $website = $this->publisher->chooseAddress($shop, $request->validated('subdomain'), $existing, fn (): array => [
                'template' => WebsiteTemplate::forShopType($shop->type()),
                'settings' => ['tagline' => null, 'about' => null, 'show_sold_out' => true],
                'status' => ShopWebsite::DRAFT,
            ]);

            if ($request->has('follow_name')) {
                $website->update(['settings' => [...($website->settings ?? []), 'follow_name' => $request->boolean('follow_name')]]);
            }
        } catch (SiteHostException $exception) {
            return back()->withErrors(['subdomain' => $exception->getMessage()]);
        }

        if ($website->status === ShopWebsite::PUBLISHING) {
            PublishWebsite::dispatch($website->id, $request->user()?->id);
        }

        Inertia::flash('success', match (true) {
            $isNew => __('Address saved. Now check how it looks and publish it.'),
            $previous === $website->subdomain => __('Saved.'),
            default => __('Address changed.'),
        });

        return redirect()->route('website.index');
    }

    /**
     * Whether a name is free, while the owner types it.
     */
    public function checkAddress(Request $request): JsonResponse
    {
        Gate::authorize('manage', ShopWebsite::class);

        $name = WebsiteAddresses::normalize((string) $request->query('name'));
        $available = $name !== '' && ! $this->addresses->isTaken($name);

        return response()->json([
            'name' => $name,
            'available' => $available,
            // Taken: free names close to it, to take in one tap.
            'alternatives' => ! $available && WebsiteAddresses::isValid($name) ? $this->addresses->alternatives($name, $this->currentShop->get()?->city) : [],
        ]);
    }

    /**
     * The website as buyers will see it, inside the Website page (the page sends unsaved changes to it as they are made).
     */
    public function preview(StorefrontCatalog $catalog): HttpResponse
    {
        Gate::authorize('view', ShopWebsite::class);

        $website = ShopWebsite::query()->firstOrFail();
        $data = $catalog->build($website, $this->currentShop->get(), preview: true);

        return response()->view('storefront', [
            'catalog' => $data,
            'config' => StorefrontBundle::config($website, route('website.preview', [], false).'/', preview: true),
            'meta' => StorefrontBundle::shopMeta($data, null),
        ])->header('Cache-Control', 'no-store');
    }
}
