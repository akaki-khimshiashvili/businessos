<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ErrorEvent;
use App\Services\Booking\AssistantBookingReport;
use App\Services\Health\Alerter;
use App\Services\Health\HealthMonitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Website health: the checks, web traffic for the last day, the queue's failed jobs and the app's errors, each with
 * what to do about it.
 */
class AdminHealthController extends Controller
{
    public function index(Request $request, HealthMonitor $health, AssistantBookingReport $assistantBookings): Response
    {
        $showResolved = $request->boolean('resolved');
        $checks = $health->checks();

        return Inertia::render('Admin/Health', [
            'overall' => HealthMonitor::overall($checks),
            'checks' => $checks,
            'traffic' => $health->traffic(24),
            'assistantBookings' => $assistantBookings->acrossShops(),
            'showResolved' => $showResolved,
            'errors' => ErrorEvent::query()
                ->when(! $showResolved, fn ($query) => $query->whereNull('resolved_at'))
                ->orderByDesc('last_seen_at')
                ->limit(100)
                ->get()
                ->map(fn (ErrorEvent $error): array => [
                    'id' => $error->id,
                    'exception' => class_basename($error->exception),
                    'exceptionClass' => $error->exception,
                    'message' => $error->message,
                    'place' => $error->file !== null ? "{$error->file}:{$error->line}" : null,
                    'url' => $error->url,
                    'method' => $error->method,
                    'occurrences' => $error->occurrences,
                    'firstSeen' => $error->first_seen_at->diffForHumans(),
                    'lastSeen' => $error->last_seen_at->diffForHumans(),
                    'resolved' => $error->resolved_at !== null,
                ])->all(),
            'failedJobs' => DB::table('failed_jobs')->orderByDesc('failed_at')->limit(20)->get(['uuid', 'queue', 'payload', 'exception', 'failed_at'])
                ->map(fn (object $job): array => [
                    'uuid' => $job->uuid,
                    'queue' => $job->queue,
                    'job' => class_basename((string) (json_decode((string) $job->payload, true)['displayName'] ?? 'Job')),
                    'error' => strtok((string) $job->exception, "\n") ?: '',
                    'failedAt' => Carbon::parse($job->failed_at)->diffForHumans(),
                ])->all(),
        ]);
    }

    public function showError(ErrorEvent $error): Response
    {
        return Inertia::render('Admin/ErrorShow', [
            'error' => [
                'id' => $error->id,
                'exception' => $error->exception,
                'message' => $error->message,
                'place' => $error->file !== null ? "{$error->file}:{$error->line}" : null,
                'url' => $error->url,
                'method' => $error->method,
                'userId' => $error->user_id,
                'shopId' => $error->shop_id,
                'occurrences' => $error->occurrences,
                'firstSeen' => $error->first_seen_at->format('j M Y, H:i:s'),
                'lastSeen' => $error->last_seen_at->format('j M Y, H:i:s'),
                'resolved' => $error->resolved_at !== null,
                'trace' => $error->trace,
                'requestId' => $error->request_id,
            ],
        ]);
    }

    /**
     * Marks an error fixed (it reopens by itself if it happens again), or reopens it.
     */
    public function resolve(Request $request, ErrorEvent $error, Alerter $alerter): RedirectResponse
    {
        $resolved = $request->boolean('resolved', true);
        $error->update(['resolved_at' => $resolved ? now() : null]);

        if ($resolved) {
            $alerter->resolve("error.{$error->fingerprint}", (string) Auth::guard('admin')->user()?->email);
        }

        Inertia::flash('success', $resolved ? 'Marked as resolved. It reopens if it happens again.' : 'Reopened.');

        return back();
    }
}
