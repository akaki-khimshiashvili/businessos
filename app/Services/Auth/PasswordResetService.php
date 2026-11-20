<?php

namespace App\Services\Auth;

use App\Enums\AuthEventType;
use App\Mail\PasswordResetMail;
use App\Models\PasswordResetToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class PasswordResetService
{
    public function __construct(
        private AuthEventLogger $events,
        private SessionTerminator $sessions,
    ) {}

    /**
     * Emails a reset link when the account exists. Callers must answer the same way either way.
     */
    public function request(?User $user, string $identifier, ?string $ip): void
    {
        if ($user === null) {
            $this->events->log(AuthEventType::PasswordResetRequested, null, $identifier, ['sent' => false]);

            return;
        }

        $recentlySent = PasswordResetToken::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>', now()->subMinute())
            ->exists();

        if ($recentlySent) {
            return;
        }

        $token = Str::random(64);

        PasswordResetToken::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(config('businessos.auth.password_reset_ttl_minutes')),
            'ip_address' => $ip,
        ]);

        Mail::to($user)->locale($user->locale)->queue(new PasswordResetMail(route('password.reset', $token)));

        $this->events->log(AuthEventType::PasswordResetRequested, $user, $identifier, ['sent' => true]);
    }

    public function findUsable(string $token): ?PasswordResetToken
    {
        $reset = PasswordResetToken::query()->where('token_hash', hash('sha256', $token))->first();

        return $reset?->isUsable() ? $reset : null;
    }

    /**
     * Sets the new password, burns every reset token and signs the user out everywhere.
     */
    public function reset(string $token, string $password): ?User
    {
        $user = DB::transaction(function () use ($token, $password): ?User {
            $reset = PasswordResetToken::query()
                ->where('token_hash', hash('sha256', $token))
                ->lockForUpdate()
                ->first();

            if ($reset === null || ! $reset->isUsable()) {
                return null;
            }

            $user = $reset->user;
            $user->forceFill([
                'password' => $password,
                'failed_login_attempts' => 0,
                'locked_until' => null,
            ])->save();

            PasswordResetToken::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            return $user;
        });

        if ($user !== null) {
            $this->sessions->terminateAll($user);
            $this->events->log(AuthEventType::PasswordResetCompleted, $user);
        }

        return $user;
    }
}
