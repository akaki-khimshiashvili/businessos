<?php

namespace App\Services\Auth;

use App\Models\TrustedDevice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Remembers devices that already passed the email login code.
 * The cookie holds a random token; only its SHA-256 hash is stored.
 */
class TrustedDeviceService
{
    public function isTrusted(User $user, Request $request): bool
    {
        $token = $request->cookie($this->cookieName());

        if (! is_string($token) || $token === '') {
            return false;
        }

        $device = TrustedDevice::query()
            ->where('user_id', $user->id)
            ->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now())
            ->first();

        if ($device === null) {
            return false;
        }

        $device->forceFill(['last_used_at' => now()])->save();

        return true;
    }

    public function trust(User $user, Request $request): void
    {
        $token = Str::random(64);
        $days = (int) config('businessos.auth.trusted_device_days');

        TrustedDevice::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            'ip_address' => $request->ip(),
            'last_used_at' => now(),
            'expires_at' => now()->addDays($days),
        ]);

        Cookie::queue(Cookie::make(
            name: $this->cookieName(),
            value: $token,
            minutes: $days * 24 * 60,
            secure: config('session.secure'),
            httpOnly: true,
            sameSite: 'lax',
        ));
    }

    public function forgetAll(User $user): void
    {
        $user->trustedDevices()->delete();
        Cookie::queue(Cookie::forget($this->cookieName()));
    }

    private function cookieName(): string
    {
        return (string) config('businessos.auth.trusted_device_cookie');
    }
}
