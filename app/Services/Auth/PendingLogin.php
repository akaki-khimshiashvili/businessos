<?php

namespace App\Services\Auth;

use App\Enums\AuthEventType;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Bridges "password was correct" and "session is signed in".
 *
 * When a login code is needed, the user id waits in the session (not signed in) until the
 * emailed code is confirmed. Everything that signs someone in goes through complete().
 */
class PendingLogin
{
    private const KEY = 'auth.pending';

    public function __construct(
        private TrustedDeviceService $trustedDevices,
        private AuthEventLogger $events,
    ) {}

    public function needsCode(User $user, Request $request): bool
    {
        if (! $user->hasVerifiedEmail()) {
            return true;
        }

        if ($this->isReviewer($user)) {
            return false;
        }

        return config('businessos.auth.login_code') && ! $this->trustedDevices->isTrusted($user, $request);
    }

    /**
     * The test account named in the settings for Meta's app reviewers, who cannot read the emailed code.
     */
    private function isReviewer(User $user): bool
    {
        $email = mb_strtolower(trim((string) config('businessos.auth.reviewer_email')));

        return $email !== '' && mb_strtolower((string) $user->email) === $email;
    }

    public function start(User $user, bool $remember, Request $request): void
    {
        $request->session()->put(self::KEY, [
            'user_id' => $user->id,
            'remember' => $remember,
            'expires_at' => now()->addMinutes(config('businessos.auth.pending_login_ttl_minutes'))->getTimestamp(),
        ]);
    }

    /**
     * @return array{user: User, remember: bool}|null
     */
    public function current(Request $request): ?array
    {
        $pending = $request->session()->get(self::KEY);

        if (! is_array($pending) || ($pending['expires_at'] ?? 0) < now()->getTimestamp()) {
            $this->clear($request);

            return null;
        }

        $user = User::find($pending['user_id'] ?? null);

        return $user === null ? null : ['user' => $user, 'remember' => (bool) $pending['remember']];
    }

    public function clear(Request $request): void
    {
        $request->session()->forget(self::KEY);
    }

    public function complete(User $user, bool $remember, Request $request): void
    {
        $this->clear($request);

        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();

        $this->events->log(AuthEventType::LoginSucceeded, $user, null, ['remember' => $remember]);
    }
}
