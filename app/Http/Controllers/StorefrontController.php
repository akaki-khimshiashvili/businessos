<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductPhoto;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Services\Catalog\CategoryPhotos;
use App\Services\Website\ClinicSiteBundle;
use App\Services\Website\HeroPhotos;
use App\Services\Website\ProductPhotos;
use App\Services\Website\ShopLogo;
use App\Services\Website\StorefrontBundle;
use App\Services\Website\StorefrontCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What shop websites read from this app, without signing in: the catalog (from any address: the sites live on other
 * domains), product photos, and the site itself when this app is its host (/s/{name}).
 */
class StorefrontController extends Controller
{
    /**
     * Browsers ask before sending the header that skips ngrok's warning page (local tunnels only; harmless elsewhere).
     */
    private const CORS = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
        'Access-Control-Allow-Headers' => 'Accept, ngrok-skip-browser-warning',
        'Access-Control-Max-Age' => '86400',
    ];

    public function catalog(string $subdomain, StorefrontCatalog $catalog): JsonResponse
    {
        $website = ShopWebsite::findPublic($subdomain);

        if ($website === null) {
            return response()->json(['closed' => true], 404, self::CORS);
        }

        if (! $website->isPublic()) {
            return response()->json(['closed' => true], 410, self::CORS);
        }

        // A minute of caching in browsers and on the way: prices and stock still feel live, and a busy day stays cheap.
        return response()->json($catalog->build($website), 200, [...self::CORS, 'Cache-Control' => 'public, max-age=60'], JSON_UNESCAPED_UNICODE);
    }

    /**
     * A clinic website's services and doctors as HTML: the page swaps it in when it opens, so price changes show without
     * publishing again.
     */
    public function clinic(string $subdomain, ClinicSiteBundle $site): Response
    {
        $website = ShopWebsite::findPublic($subdomain);

        if ($website === null || ! $website->template->isClinic()) {
            return response('', 404, self::CORS);
        }

        if (! $website->isPublic()) {
            return response('', 410, self::CORS);
        }

        return response($site->catalogHtml($website), 200, [...self::CORS, 'Cache-Control' => 'public, max-age=60', 'Content-Type' => 'text/html; charset=utf-8']);
    }

    /**
     * A buyer opened a product page on the website: counted per product per day for the owner's insights. Sites send
     * it with navigator.sendBeacon as plain text (no preflight), once per product per visit.
     */
    public function view(Request $request, string $subdomain): Response
    {
        $website = ShopWebsite::findPublic($subdomain);
        $data = json_decode($request->getContent(), true);
        $productId = is_array($data) ? filter_var($data['product'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

        if ($website !== null && $website->isPublic() && is_int($productId) && Product::withoutGlobalScope(ShopScope::class)
            ->where('shop_id', $website->shop_id)->where('is_active', true)->whereKey($productId)->exists()) {
            DB::table('product_views')->upsert(
                [['shop_id' => $website->shop_id, 'product_id' => $productId, 'viewed_on' => now()->toDateString(), 'views' => 1]],
                ['product_id', 'viewed_on'],
                ['views' => DB::raw('product_views.views + 1')],
            );
        }

        return response()->noContent(204, self::CORS);
    }

    public function preflight(): Response
    {
        return response()->noContent(204, self::CORS);
    }

    /**
     * A product photo, at one of the widths pages ask for (?w=400|800|1200, as WebP) or as uploaded.
     */
    public function image(Request $request, string $subdomain, int $product, ProductPhotos $photos): StreamedResponse
    {
        $website = ShopWebsite::findPublic($subdomain);
        abort_if($website === null || ! $website->isPublic(), 404);

        $item = Product::withoutGlobalScope(ShopScope::class)
            ->where('shop_id', $website->shop_id)->where('is_active', true)->whereNotNull('image_path')->find($product);
        abort_if($item === null, 404);

        $width = $request->integer('w');
        // A photo GD cannot read (an unusual format) is sent as it was uploaded.
        $path = in_array($width, ProductPhotos::WIDTHS, true) ? ($photos->resized((string) $item->image_path, $width) ?? $item->image_path) : $item->image_path;

        // The link carries a version of the photo, so it can be cached for long; a new photo gets a new link.
        return Storage::disk(config('filesystems.default'))->response((string) $path, null, [
            'Cache-Control' => 'public, max-age=604800, immutable',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    /**
     * One of a product's photos after the main one, at the width asked for.
     */
    public function photo(Request $request, string $subdomain, int $product, int $photo, ProductPhotos $photos): StreamedResponse
    {
        $website = ShopWebsite::findPublic($subdomain);
        abort_if($website === null || ! $website->isPublic(), 404);

        $item = ProductPhoto::withoutGlobalScope(ShopScope::class)
            ->where('shop_id', $website->shop_id)->where('product_id', $product)
            ->whereHas('product', fn ($query) => $query->withoutGlobalScope(ShopScope::class)->where('is_active', true))
            ->find($photo);
        abort_if($item === null, 404);

        $width = $request->integer('w');
        $path = in_array($width, ProductPhotos::WIDTHS, true) ? ($photos->resized($item->path, $width) ?? $item->path) : $item->path;

        return Storage::disk(config('filesystems.default'))->response($path, null, [
            'Cache-Control' => 'public, max-age=604800, immutable',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    /**
     * A photo the owner chose for the top of the home page, at the width asked for (only one the website uses).
     */
    public function heroImage(Request $request, string $subdomain, string $photo, ProductPhotos $photos): StreamedResponse
    {
        $website = ShopWebsite::findPublic($subdomain);
        abort_if($website === null || ! $website->isPublic(), 404);
        abort_unless(in_array($photo, array_column($website->heroPhotos(), 'id'), true), 404);

        $path = HeroPhotos::path($website->shop_id, $photo);
        abort_unless(Storage::disk(config('filesystems.default'))->exists($path), 404);
        $width = $request->integer('w');
        $path = in_array($width, ProductPhotos::WIDTHS, true) ? ($photos->resized($path, $width) ?? $path) : $path;

        // Each photo has its own id and never changes, so it can be cached for long.
        return Storage::disk(config('filesystems.default'))->response($path, null, [
            'Cache-Control' => 'public, max-age=604800, immutable',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    /**
     * A photo the owner uploaded for a category, at the width asked for (only one a category still shows).
     */
    public function categoryImage(Request $request, string $subdomain, string $photo, ProductPhotos $photos, CategoryPhotos $categoryPhotos): StreamedResponse
    {
        $website = ShopWebsite::findPublic($subdomain);
        abort_if($website === null || ! $website->isPublic(), 404);
        $chosen = $categoryPhotos->chosen(Shop::query()->findOrFail($website->shop_id));
        abort_unless(in_array($photo, array_column($chosen, 'file'), true), 404);

        $path = CategoryPhotos::path($website->shop_id, $photo);
        abort_unless(Storage::disk(config('filesystems.default'))->exists($path), 404);
        $width = $request->integer('w');
        $path = in_array($width, ProductPhotos::WIDTHS, true) ? ($photos->resized($path, $width) ?? $path) : $path;

        // Each upload has its own id and never changes, so it can be cached for long.
        return Storage::disk(config('filesystems.default'))->response($path, null, [
            'Cache-Control' => 'public, max-age=604800, immutable',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    /**
     * The shop's logo (only the one the website uses).
     */
    public function logo(string $subdomain, string $logo): StreamedResponse
    {
        $website = ShopWebsite::findPublic($subdomain);
        abort_if($website === null || ! $website->isPublic() || ($website->logo()['id'] ?? null) !== $logo, 404);

        $path = ShopLogo::path($website->shop_id, $logo);
        abort_unless(Storage::disk(config('filesystems.default'))->exists($path), 404);

        return Storage::disk(config('filesystems.default'))->response($path, null, [
            'Cache-Control' => 'public, max-age=604800, immutable',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    /**
     * The website served by this app (when no outside host is set up).
     */
    public function local(string $subdomain, StorefrontCatalog $catalog, ClinicSiteBundle $clinicSite): Response
    {
        $website = ShopWebsite::findPublic($subdomain);
        abort_if($website === null || $website->host !== 'local' || $website->published_at === null, 404);

        if ($website->template->isClinic()) {
            abort_unless($website->isPublic(), 404);

            return response($clinicSite->page($website, nonce: Vite::cspNonce()));
        }

        $data = $catalog->build($website);

        return response()->view('storefront', [
            'catalog' => $data,
            'config' => StorefrontBundle::config($website, '/s/'.$website->subdomain.'/', closed: ! $website->isPublic()),
            'meta' => StorefrontBundle::shopMeta($data, $website->url),
        ]);
    }
}
