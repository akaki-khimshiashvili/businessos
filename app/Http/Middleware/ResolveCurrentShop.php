<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\CurrentShop;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Picks the shop for this request from the session, but only among shops the user is a member of.
 * A forged or stale session value falls back to the user's first membership.
 */
class ResolveCurrentShop
{
    public function __construct(private CurrentShop $currentShop) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->currentShop->clear();
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        $memberships = $user->memberships()->with('shop')->orderBy('id')->get();
        $sessionShopId = $request->session()->get('current_shop_id');
        $membership = $memberships->firstWhere('shop_id', $sessionShopId) ?? $memberships->first();

        if ($membership !== null) {
            $this->currentShop->set($membership->shop, $membership);
            $request->session()->put('current_shop_id', $membership->shop_id);
        } else {
            $request->session()->forget('current_shop_id');
        }

        return $next($request);
    }
}
