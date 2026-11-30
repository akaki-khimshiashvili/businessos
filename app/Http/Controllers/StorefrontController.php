<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Scopes\ShopScope;
use App\Models\ShopWebsite;
use App\Services\Website\StorefrontBundle;
use App\Services\Website\StorefrontCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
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
        'Access-Control-Allow-Methods' => 'GET, OPTIONS',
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

    public function preflight(): Response
    {
        return response()->noContent(204, self::CORS);
    }

    public function image(string $subdomain, int $product): StreamedResponse
    {
        $website = ShopWebsite::findPublic($subdomain);
        abort_if($website === null || ! $website->isPublic(), 404);

        $item = Product::withoutGlobalScope(ShopScope::class)
            ->where('shop_id', $website->shop_id)->where('is_active', true)->whereNotNull('image_path')->find($product);
        abort_if($item === null, 404);

        // The link carries a version of the photo, so it can be cached for long; a new photo gets a new link.
        return Storage::disk(config('filesystems.default'))->response((string) $item->image_path, null, [
            'Cache-Control' => 'public, max-age=604800, immutable',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    /**
     * The website served by this app (when no outside host is set up).
     */
    public function local(string $subdomain, StorefrontCatalog $catalog): Response
    {
        $website = ShopWebsite::findPublic($subdomain);
        abort_if($website === null || $website->host !== 'local' || $website->published_at === null, 404);

        $data = $catalog->build($website);

        return response()->view('storefront', [
            'catalog' => $data,
            'config' => StorefrontBundle::config($website, '/s/'.$website->subdomain.'/', closed: ! $website->isPublic()),
            'meta' => StorefrontBundle::shopMeta($data, $website->url),
        ]);
    }
}
