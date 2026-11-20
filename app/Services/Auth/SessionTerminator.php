<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Signs a user out everywhere: database sessions, "remember me" cookies and trusted devices.
 */
class SessionTerminator
{
    public function __construct(private TrustedDeviceService $trustedDevices) {}

    public function terminateAll(User $user): void
    {
        DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)->delete();

        $user->setRememberToken(Str::random(60));
        $user->save();

        $this->trustedDevices->forgetAll($user);
    }
}
