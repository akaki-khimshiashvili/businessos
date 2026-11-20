<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\CurrentShop;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureShopMember
{
    public function __construct(private CurrentShop $currentShop) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->currentShop->check()) {
            return redirect()->route('no-shop');
        }

        return $next($request);
    }
}
