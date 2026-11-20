<?php

namespace App\Services\Auth;

use App\Enums\AuthEventType;
use App\Models\AuthEvent;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AuthEventLogger
{
    public function __construct(private Request $request, private CurrentShop $currentShop) {}

    /**
     * @param  array<string, mixed>  $meta
     */
    public function log(
        AuthEventType $type,
        ?User $user = null,
        ?string $identifier = null,
        array $meta = [],
        ?int $shopId = null,
    ): AuthEvent {
        return AuthEvent::create([
            'type' => $type,
            'user_id' => $user?->id,
            'shop_id' => $shopId ?? $this->currentShop->id(),
            'identifier' => $identifier !== null ? Str::limit($identifier, 250, '') : null,
            'ip_address' => $this->request->ip(),
            'user_agent' => Str::limit((string) $this->request->userAgent(), 250, ''),
            'meta' => $meta === [] ? null : $meta,
        ]);
    }
}
