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
use App\Services\Website\Transliterator;
use App\Services\Website\WebsitePublisher;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The shop's own website: choosing its address, its look, and putting it online. The products on it come from the
 * catalog by themselves (live), grouped by category.
 */
class WebsiteController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private WebsitePublisher $publisher) {}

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
            'settings' => $request->websiteSettings(),
        ]);

        // The site reads its look with the products, so a live site changes within a minute; nothing to upload.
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
        $suggestion = ChooseWebsiteAddressRequest::normalize(Str::slug(Transliterator::latin((string) $this->currentShop->get()?->name)));

        return Inertia::render('Website/Address', [
            'current' => $website?->subdomain,
            'isPublic' => $website?->isPublic() ?? false,
            'suggestion' => $suggestion !== '' && ! ChooseWebsiteAddressRequest::isTaken($suggestion) ? $suggestion : null,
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

        try {
            $website = $this->publisher->chooseAddress($shop, $request->validated('subdomain'), $existing, fn (): array => [
                'template' => WebsiteTemplate::forShopType($shop->type()),
                'settings' => ['tagline' => null, 'about' => null, 'show_sold_out' => true],
                'status' => ShopWebsite::DRAFT,
            ]);
        } catch (SiteHostException $exception) {
            return back()->withErrors(['subdomain' => $exception->getMessage()]);
        }

        if ($website->status === ShopWebsite::PUBLISHING) {
            PublishWebsite::dispatch($website->id, $request->user()?->id);
        }

        Inertia::flash('success', $isNew ? __('Address saved. Now check how it looks and publish it.') : __('Address changed.'));

        return redirect()->route('website.index');
    }

    /**
     * Whether a name is free, while the owner types it.
     */
    public function checkAddress(Request $request): JsonResponse
    {
        Gate::authorize('manage', ShopWebsite::class);

        $name = ChooseWebsiteAddressRequest::normalize((string) $request->query('name'));

        return response()->json(['name' => $name, 'available' => $name !== '' && ! ChooseWebsiteAddressRequest::isTaken($name)]);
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
