<?php

namespace App\Http\Middleware;

use App\Enums\BusinessType;
use App\Support\Tenancy\CurrentShop;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pages of one kind of business only ("business:shop", "business:clinic"): for the other kind they do not exist (404).
 */
class EnsureBusinessType
{
    public function __construct(private CurrentShop $currentShop) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $type): Response
    {
        abort_unless($this->currentShop->get()?->business_type === BusinessType::from($type), 404);

        return $next($request);
    }
}
