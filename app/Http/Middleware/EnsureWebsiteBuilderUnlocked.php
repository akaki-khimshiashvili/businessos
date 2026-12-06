<?php

namespace App\Http\Middleware;

use App\Models\ShopifyStore;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * A shop with a connected Shopify store sells through that store: its website builder is locked until Shopify is
 * disconnected. The Website page itself still opens (it shows the locked state); anything that would change the
 * website is turned away here, in one place.
 */
class EnsureWebsiteBuilderUnlocked
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! ShopifyStore::query()->exists()) {
            return $next($request);
        }

        $message = __('Your website is your Shopify store. Disconnect Shopify to use the website builder.');

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 423);
        }

        if (! $request->isMethodSafe()) {
            Inertia::flash('error', $message);
        }

        return $request->isMethodSafe() ? redirect()->route('website.index') : back();
    }
}
