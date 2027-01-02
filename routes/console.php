<?php

use App\Jobs\RecordQueueHeartbeat;
use App\Services\Health\HealthMonitor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

/* Payment reminders: hourly, so a payment added for today is announced the same day. Each payment is announced once. */
Schedule::command('expenses:notify-due')->hourly()->withoutOverlapping();

/*
 * Clean-up on the retention periods in config('businessos.legal.retention'), which the Privacy Policy states.
 * Models that expire (login codes, the security log, old chats with their files, abandoned imports, Meta deletion
 * records) say what they delete in their prunable() method.
 */
Schedule::command('model:prune')->dailyAt('03:10')->withoutOverlapping();

/* The words and photos of quiet chats go much sooner than the empty record of the chat. */
Schedule::command('chats:erase-old')->hourly()->withoutOverlapping();

Schedule::call(function (): void {
    DB::table('notifications')->where('created_at', '<', now()->subDays((int) config('businessos.legal.retention.notification_days')))->delete();
})->name('prune-notifications')->dailyAt('03:20')->withoutOverlapping();

Schedule::command('queue:prune-failed', ['--hours' => (int) config('businessos.legal.retention.failed_job_days') * 24])->dailyAt('03:30');

/*
 * Instagram / Messenger messages whose webhook Meta did not deliver (or delivered late): every connected account is
 * checked now and then (WebhookHealth says how often), so a buyer's message reaches the inbox either way. This runs every
 * few seconds only to pick up the accounts that are due.
 */
// The lock lasts a minute, not the default day: a check stopped half-way (the app shut down) must not block the rest.
Schedule::command('channels:poll')->everyFiveSeconds()->withoutOverlapping(1);

/* Shopify stores: product and stock changes (and removed products) that webhooks did not deliver. */
Schedule::command('shopify:poll')->everyMinute()->withoutOverlapping();

/* Buyers who started an order with the AI assistant and went quiet get one friendly reminder. */
Schedule::command('chats:nudge')->everyFiveMinutes()->withoutOverlapping();

/* Buyers of online shops who stay silent cool down (hot, warm, cold). */
Schedule::command('leads:refresh')->hourly()->withoutOverlapping();

/* Sizes that came back in stock at night (or whose round did not run): their waiting buyers are told in the daytime. */
Schedule::command('stock:tell-waiting')->everyFifteenMinutes()->withoutOverlapping();

/* Yesterday's ad numbers from Meta (Meta finishes a day's figures overnight), and fresh advice before the owner starts. */
// Ads is switched off for now; it will be worked on later.
// Schedule::command('ads:sync')->dailyAt('07:00')->withoutOverlapping();

/* Each owner's day at a glance, before the shop gets busy: hourly, each shop is reached in the hour its owner picked. */
Schedule::command('shops:morning-summary')->hourly()->withoutOverlapping();

/* Scheduled Instagram / Facebook posts go out on time. */
Schedule::command('posts:publish-due')->everyMinute()->withoutOverlapping();

/* The shop's own posts and the product each shows, so buyers answering, sharing or linking a post get its price. */
Schedule::command('posts:sync-catalog')->hourly()->withoutOverlapping();

/* Free trials: a reminder a few days before the end, and a note when one ended without a plan. Hourly, so "ended" comes on time. */
Schedule::command('trials:remind')->hourly()->withoutOverlapping();

/* Plans whose paid period ended: charge the saved card (failed ones are retried daily). */
Schedule::command('billing:renew')->hourly()->withoutOverlapping();

/* Alerts the operators when a check fails or the site gets slow or error-prone, and when it recovers. */
Schedule::command('health:watch')->everyFiveMinutes()->withoutOverlapping();

/* Heartbeats for the admin health page: the scheduler runs, and a queue worker picks up jobs. */
Schedule::call(fn () => Cache::forever(HealthMonitor::SCHEDULER_HEARTBEAT, now()->getTimestamp()))->name('health-scheduler-heartbeat')->everyMinute();
Schedule::job(new RecordQueueHeartbeat)->name('health-queue-heartbeat')->everyFiveMinutes();

Schedule::call(function (): void {
    DB::table('request_metrics')->where('bucket', '<', now()->subDays((int) config('businessos.health.metrics_days')))->delete();
})->name('prune-request-metrics')->dailyAt('03:40')->withoutOverlapping();

/* Text messages: the provider's delivery reports, and the balance check. */
Schedule::command('sms:sync-reports')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('sms:check-balance')->hourly()->withoutOverlapping();

/* Website bookings not verified by their text message code in time are cancelled and their time is free again. */
Schedule::command('bookings:expire-unverified')->everyMinute()->withoutOverlapping();

/* Visits left unmarked are marked as done after midnight, on each business's own clock (every quarter hour, for all time zones). */
Schedule::command('visits:finish-days')->everyFifteenMinutes()->withoutOverlapping(10);

/* Visits are deleted a month after they took place; the numbers of each day stay. */
Schedule::command('visits:delete-old')->dailyAt('03:50')->withoutOverlapping();
