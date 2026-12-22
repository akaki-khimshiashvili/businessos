<?php

namespace App\Services\Auth;

use App\Enums\AuthEventType;
use App\Enums\LoginOutcome;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Checks credentials. Request throttling happens in the controller; this class owns
 * lockout, timing safety and audit logging.
 *
 * Wrong passwords lock the account only for the address they came from (account + IP), so a stranger who knows
 * someone's email cannot lock that person out of their own connection. Two wider guards remain: one address trying many
 * accounts is stopped, and an account guessed at from everywhere (hundreds of wrong passwords in an hour) is locked.
 */
class LoginService
{
    public function __construct(private AuthEventLogger $events) {}

    public function findUser(string $identifier): ?User
    {
        if (! PhoneNormalizer::looksLikeEmail($identifier)) {
            return null;
        }

        return User::query()->where('email', mb_strtolower(trim($identifier)))->first();
    }

    /**
     * @return array{0: LoginOutcome, 1: User|null}
     */
    public function attempt(string $identifier, string $password, ?string $ip = null): array
    {
        $ip ??= (string) request()->ip();
        $user = $this->findUser($identifier);
        $name = mb_strtolower(trim($identifier));
        $pairKey = 'login-pair-failures:'.sha1($name.'|'.$ip);
        $lockKey = 'login-lock:'.sha1($name.'|'.$ip);
        $ipKey = 'login-ip-failures:'.$ip;

        if (Cache::has($lockKey) || RateLimiter::tooManyAttempts($ipKey, (int) config('throttle.login.ip_failures_per_15_minutes'))) {
            Hash::check($password, $this->dummyHash());
            $this->events->log(AuthEventType::LoginFailed, $user, $identifier, ['reason' => 'locked']);

            return [LoginOutcome::Locked, $user];
        }

        if ($user === null) {
            // Spend the same time as a real check so response timing does not reveal which accounts exist.
            Hash::check($password, $this->dummyHash());
            $this->events->log(AuthEventType::LoginFailed, null, $identifier, ['reason' => 'unknown_identifier']);
            $this->registerFailure(null, $identifier, $pairKey, $lockKey, $ipKey);

            return [LoginOutcome::InvalidCredentials, null];
        }

        if ($user->isLocked()) {
            Hash::check($password, $this->dummyHash());
            $this->events->log(AuthEventType::LoginFailed, $user, $identifier, ['reason' => 'locked']);

            return [LoginOutcome::Locked, $user];
        }

        if (! Hash::check($password, $user->password)) {
            $this->registerFailure($user, $identifier, $pairKey, $lockKey, $ipKey);

            return [Cache::has($lockKey) || $user->isLocked() ? LoginOutcome::Locked : LoginOutcome::InvalidCredentials, $user];
        }

        RateLimiter::clear($pairKey);
        $user->forceFill(['failed_login_attempts' => 0, 'locked_until' => null]);

        if (Hash::needsRehash($user->password)) {
            $user->password = $password;
        }

        $user->save();

        return [LoginOutcome::Success, $user];
    }

    private function registerFailure(?User $user, string $identifier, string $pairKey, string $lockKey, string $ipKey): void
    {
        $minutes = (int) config('businessos.auth.lockout_minutes');
        RateLimiter::hit($ipKey, 15 * 60);

        // Counts for the pair are kept for the whole lock time; reaching the limit locks this address for this account.
        RateLimiter::hit($pairKey, max($minutes, 1) * 60);

        if (RateLimiter::attempts($pairKey) >= (int) config('throttle.login.pair_failures')) {
            Cache::put($lockKey, true, now()->addMinutes($minutes));
            RateLimiter::clear($pairKey);
            $this->events->log(AuthEventType::AccountLocked, $user, $identifier, ['minutes' => $minutes, 'scope' => 'ip']);
        }

        if ($user === null) {
            return;
        }

        $accountKey = 'login-account-failures:'.$user->id;
        RateLimiter::hit($accountKey, 3600);

        if (RateLimiter::attempts($accountKey) >= (int) config('throttle.login.account_failures_per_hour')) {
            $user->forceFill(['locked_until' => now()->addMinutes($minutes)])->save();
            RateLimiter::clear($accountKey);
            $this->events->log(AuthEventType::AccountLocked, $user, $identifier, ['minutes' => $minutes, 'scope' => 'account']);

            return;
        }

        $user->forceFill(['failed_login_attempts' => $user->failed_login_attempts + 1])->save();
        $this->events->log(AuthEventType::LoginFailed, $user, $identifier, ['reason' => 'wrong_password']);
    }

    private function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make('businessos-timing-equalizer');
    }
}
