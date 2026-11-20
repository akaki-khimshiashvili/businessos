<?php

namespace App\Services\Auth;

use App\Enums\AuthEventType;
use App\Enums\LoginOutcome;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * Checks credentials. Request throttling happens in the controller; this class owns
 * per-account lockout, timing safety and audit logging.
 */
class LoginService
{
    public function __construct(private AuthEventLogger $events) {}

    public function findUser(string $identifier): ?User
    {
        if (PhoneNormalizer::looksLikeEmail($identifier)) {
            return User::query()->where('email', mb_strtolower(trim($identifier)))->first();
        }

        $phone = PhoneNormalizer::normalizeMobile($identifier);

        return $phone === null ? null : User::query()->where('phone', $phone)->first();
    }

    /**
     * @return array{0: LoginOutcome, 1: User|null}
     */
    public function attempt(string $identifier, string $password): array
    {
        $user = $this->findUser($identifier);

        if ($user === null) {
            // Spend the same time as a real check so response timing does not reveal which accounts exist.
            Hash::check($password, $this->dummyHash());
            $this->events->log(AuthEventType::LoginFailed, null, $identifier, ['reason' => 'unknown_identifier']);

            return [LoginOutcome::InvalidCredentials, null];
        }

        if ($user->isLocked()) {
            Hash::check($password, $this->dummyHash());
            $this->events->log(AuthEventType::LoginFailed, $user, $identifier, ['reason' => 'locked']);

            return [LoginOutcome::Locked, $user];
        }

        if (! Hash::check($password, $user->password)) {
            $this->registerFailure($user, $identifier);

            return [$user->isLocked() ? LoginOutcome::Locked : LoginOutcome::InvalidCredentials, $user];
        }

        $user->forceFill(['failed_login_attempts' => 0, 'locked_until' => null]);

        if (Hash::needsRehash($user->password)) {
            $user->password = $password;
        }

        $user->save();

        return [LoginOutcome::Success, $user];
    }

    private function registerFailure(User $user, string $identifier): void
    {
        $attempts = $user->failed_login_attempts + 1;
        $threshold = (int) config('businessos.auth.lockout_threshold');

        if ($attempts >= $threshold) {
            $user->forceFill([
                'failed_login_attempts' => 0,
                'locked_until' => now()->addMinutes(config('businessos.auth.lockout_minutes')),
            ])->save();

            $this->events->log(AuthEventType::AccountLocked, $user, $identifier, ['minutes' => config('businessos.auth.lockout_minutes')]);

            return;
        }

        $user->forceFill(['failed_login_attempts' => $attempts])->save();
        $this->events->log(AuthEventType::LoginFailed, $user, $identifier, ['reason' => 'wrong_password', 'attempt' => $attempts]);
    }

    private function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make('businessos-timing-equalizer');
    }
}
