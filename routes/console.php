<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/* Payment reminders: hourly, so a payment added for today is announced the same day. Each payment is announced once. */
Schedule::command('expenses:notify-due')->hourly()->withoutOverlapping();
