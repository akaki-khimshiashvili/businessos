<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/* Payment reminders: hourly, so a payment added for today is announced the same day. Each payment is announced once. */
Schedule::command('expenses:notify-due')->hourly()->withoutOverlapping();

/*
 * Clean-up on the retention periods in config('businessos.legal.retention'), which the Privacy Policy states.
 * Models that expire (login codes, the security log, old chats with their files, abandoned imports, Meta deletion
 * records) say what they delete in their prunable() method.
 */
Schedule::command('model:prune')->dailyAt('03:10')->withoutOverlapping();

Schedule::call(function (): void {
    DB::table('notifications')->where('created_at', '<', now()->subDays((int) config('businessos.legal.retention.notification_days')))->delete();
})->name('prune-notifications')->dailyAt('03:20')->withoutOverlapping();

Schedule::command('queue:prune-failed', ['--hours' => (int) config('businessos.legal.retention.failed_job_days') * 24])->dailyAt('03:30');
