<?php

namespace App\Console\Commands;

use App\Services\Booking\PhoneVerification;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('bookings:expire-unverified')]
#[Description('Cancel website bookings whose phone number was not verified in time, and free their time')]
class ExpireUnverifiedBookings extends Command
{
    public function handle(PhoneVerification $verification): int
    {
        $this->components->info('Cancelled '.$verification->expireStale().' unverified booking(s).');

        return self::SUCCESS;
    }
}
