<?php

namespace App\Http\Controllers;

use App\Enums\ChannelProvider;
use App\Enums\WebsiteTemplate;
use App\Http\Requests\Website\ChooseWebsiteAddressRequest;
use App\Http\Requests\Website\SaveWebsiteRequest;
use App\Jobs\PublishWebsite;
use App\Models\ChannelConnection;
use App\Models\Product;
use App\Models\ShopWebsite;
use App\Services\Website\Hosts\SiteHostException;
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
use Inertia\Inertia;
use Inertia\Response;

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

        $website = ShopWebsite::query()->first();
        $canManage = $request->user()?->can('manage', ShopWebsite::class) ?? false;

        if ($website === null) {
            return $canManage ? redirect()->route('website.address') : Inertia::render('Website/Index', ['website' => null, 'canManage' => false]);
        }

        $shop = $this->currentShop->get();
        $connections = ChannelConnection::query()->where('is_demo', false)->get();
        $instagram = $connections->first(fn (ChannelConnection $connection): bool => $connection->provider === ChannelProvider::Instagram && filled($connection->username));
        $facebook = $connections->first(fn (ChannelConnection $connection): bool => $connection->provider === ChannelProvider::Facebook);

        return Inertia::render('Website/Index', [
            'website' => [
                'subdomain' => $website->subdomain,
                'url' => $website->url,
                'status' => $website->status,
                'isPublic' => $website->isPublic(),
                'error' => $website->error,
                'publishedAt' => $website->published_at?->locale(app()->getLocale())->translatedFormat('j F, H:i'),
                'template' => $website->template->value,
                'look' => (object) $website->look(),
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
            'canManage' => $canManage,
        ]);
    }

    public function update(SaveWebsiteRequest $request): RedirectResponse
    {
        $website = ShopWebsite::query()->firstOrFail();
        $website->update([
            'template' => $request->validated('template'),
            'settings' => [...($website->settings ?? []), ...$request->websiteSettings()],
        ]);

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
