<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Gives a user access to the admin panel (/admin), or takes it away.
 */
#[Signature('admin:grant {email : The user\'s email} {--revoke : Take admin access away}')]
#[Description('Give a user access to the admin panel')]
class GrantAdmin extends Command
{
    public function handle(): int
    {
        $user = User::query()->where('email', mb_strtolower((string) $this->argument('email')))->first();

        if ($user === null) {
            $this->components->error('No user with that email.');

            return self::FAILURE;
        }

        $user->forceFill(['is_admin' => ! $this->option('revoke')])->save();

        $this->components->info($this->option('revoke') ? "{$user->email} is no longer an admin." : "{$user->email} can open /admin now.");

        return self::SUCCESS;
    }
}
