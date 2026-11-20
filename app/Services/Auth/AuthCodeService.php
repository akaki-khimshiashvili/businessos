<?php

namespace App\Services\Auth;

use App\Enums\AuthCodePurpose;
use App\Enums\CodeVerification;
use App\Mail\AuthCodeMail;
use App\Models\AuthCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Issues and checks 6-digit one-time codes sent by email.
 *
 * Codes are stored as an HMAC (never in plain text), expire after a few minutes,
 * and die after a fixed number of wrong guesses. Sending is rate limited per user.
 */
class AuthCodeService
{
    /**
     * Send a fresh code. Returns the number of seconds to wait when sending is not allowed yet, or 0 when sent.
     */
    public function send(User $user, AuthCodePurpose $purpose): int
    {
        $wait = $this->secondsUntilNextSend($user, $purpose);

        if ($wait > 0) {
            return $wait;
        }

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($user, $purpose, $code): void {
            AuthCode::query()
                ->where('user_id', $user->id)
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->update(['expires_at' => now()]);

            AuthCode::create([
                'user_id' => $user->id,
                'purpose' => $purpose,
                'code_hash' => $this->hash($user, $purpose, $code),
                'expires_at' => now()->addMinutes(config('businessos.auth.code_ttl_minutes')),
            ]);
        });

        Mail::to($user)->locale($user->locale)->queue(new AuthCodeMail($code, $purpose));

        return 0;
    }

    public function hasActiveCode(User $user, AuthCodePurpose $purpose): bool
    {
        return AuthCode::query()
            ->where('user_id', $user->id)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->where('attempts', '<', config('businessos.auth.code_max_attempts'))
            ->exists();
    }

    public function secondsUntilNextSend(User $user, AuthCodePurpose $purpose): int
    {
        $recent = AuthCode::query()
            ->where('user_id', $user->id)
            ->where('purpose', $purpose)
            ->where('created_at', '>', now()->subHour())
            ->orderByDesc('created_at')
            ->get(['created_at']);

        if ($recent->isEmpty()) {
            return 0;
        }

        if ($recent->count() >= config('businessos.auth.code_max_per_hour')) {
            $oldest = $recent->last()->created_at;

            return max(1, (int) ceil(now()->diffInSeconds($oldest->copy()->addHour(), false)));
        }

        $cooldownEndsAt = $recent->first()->created_at->copy()->addSeconds(config('businessos.auth.code_resend_cooldown_seconds'));

        return $cooldownEndsAt->isFuture() ? max(1, (int) ceil(now()->diffInSeconds($cooldownEndsAt, false))) : 0;
    }

    public function verify(User $user, AuthCodePurpose $purpose, string $code): CodeVerification
    {
        return DB::transaction(function () use ($user, $purpose, $code): CodeVerification {
            $authCode = AuthCode::query()
                ->where('user_id', $user->id)
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($authCode === null) {
                return CodeVerification::Missing;
            }

            $maxAttempts = (int) config('businessos.auth.code_max_attempts');

            if ($authCode->attempts >= $maxAttempts) {
                return CodeVerification::TooManyAttempts;
            }

            if ($authCode->expires_at->isPast()) {
                return CodeVerification::Expired;
            }

            $normalized = preg_replace('/\D+/', '', $code) ?? '';

            if (hash_equals($authCode->code_hash, $this->hash($user, $purpose, $normalized))) {
                $authCode->forceFill(['consumed_at' => now()])->save();

                return CodeVerification::Valid;
            }

            $authCode->increment('attempts');

            return $authCode->attempts >= $maxAttempts ? CodeVerification::TooManyAttempts : CodeVerification::Invalid;
        });
    }

    private function hash(User $user, AuthCodePurpose $purpose, string $code): string
    {
        return hash_hmac('sha256', "{$user->id}|{$purpose->value}|{$code}", (string) config('app.key'));
    }
}
