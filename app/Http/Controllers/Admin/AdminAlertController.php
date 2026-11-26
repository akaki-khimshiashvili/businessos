<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ErrorEvent;
use App\Models\OpsAlert;
use App\Services\Health\Alerter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The alerts the operators were sent: what is still open, what was resolved, and where alerts are delivered.
 */
class AdminAlertController extends Controller
{
    public function index(Request $request, Alerter $alerter): Response
    {
        $showResolved = $request->boolean('resolved');

        return Inertia::render('Admin/Alerts', [
            'showResolved' => $showResolved,
            'alerts' => OpsAlert::query()
                ->when(! $showResolved, fn ($query) => $query->whereNull('resolved_at'))
                ->orderByRaw('resolved_at is not null')
                ->orderByRaw("case level when 'critical' then 0 when 'error' then 1 else 2 end")
                ->orderByDesc('last_seen_at')
                ->limit(200)
                ->get()
                ->map(fn (OpsAlert $alert): array => [
                    'id' => $alert->id,
                    'key' => $alert->key,
                    'level' => $alert->level,
                    'title' => $alert->title,
                    'body' => $alert->body,
                    'context' => $alert->context,
                    'shopId' => $alert->shop_id,
                    'occurrences' => $alert->occurrences,
                    'firstSeen' => $alert->first_seen_at->diffForHumans(),
                    'lastSeen' => $alert->last_seen_at->diffForHumans(),
                    'notified' => $alert->notified_at !== null,
                    'resolved' => $alert->resolved_at !== null,
                    'resolvedBy' => $alert->resolved_by,
                    // Errors open their own page with the stack trace.
                    'errorId' => str_starts_with($alert->key, 'error.') ? ErrorEvent::query()->where('fingerprint', Str::after($alert->key, 'error.'))->value('id') : null,
                ])->all(),
            'delivery' => [
                'emails' => $alerter->recipients(),
                'telegram' => $alerter->telegramConfigured(),
                'statusUrl' => filled(config('businessos.health.status_token')),
            ],
        ]);
    }

    /**
     * Marks an alert handled. If the problem happens again, a new alert is sent.
     */
    public function resolve(OpsAlert $alert, Alerter $alerter): RedirectResponse
    {
        $admin = Auth::guard('admin')->user();
        $alerter->resolve($alert->key, (string) $admin?->email);

        // An error alert and its error group are the same problem.
        if (str_starts_with($alert->key, 'error.')) {
            ErrorEvent::query()->where('fingerprint', Str::after($alert->key, 'error.'))->whereNull('resolved_at')->update(['resolved_at' => now()]);
        }

        Inertia::flash('success', 'Resolved. A new alert comes if it happens again.');

        return back();
    }

    public function test(Alerter $alerter): RedirectResponse
    {
        $channels = $alerter->test();
        Log::info('Test alert sent from the console', ['admin' => Auth::guard('admin')->user()?->email, 'channels' => $channels]);

        Inertia::flash($channels === [] ? 'error' : 'success', $channels === []
            ? 'The test alert could not be sent anywhere. Check the mail settings (and Telegram, if used), then Logs.'
            : 'Test alert sent by '.implode(' and ', $channels).'.');

        return back();
    }
}
