<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AppLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Monolog\Level;

/**
 * The app's log lines: filter by level (that level and worse), time, channel, a request id or text in the message.
 */
class AdminLogController extends Controller
{
    /** @var array<string, int> */
    private const PERIODS = ['1h' => 1, '24h' => 24, '7d' => 168, '14d' => 336];

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'level' => ['nullable', Rule::in(['debug', 'info', 'notice', 'warning', 'error', 'critical'])],
            'period' => ['nullable', Rule::in(array_keys(self::PERIODS))],
            'channel' => ['nullable', 'string', 'max:32'],
            'request' => ['nullable', 'string', 'max:36'],
            'q' => ['nullable', 'string', 'max:200'],
        ]);

        $level = $filters['level'] ?? 'info';
        $period = $filters['period'] ?? '24h';
        // Looking up one request shows all of it, however old.
        $since = isset($filters['request']) ? null : now()->subHours(self::PERIODS[$period]);

        $logs = AppLog::query()
            ->where('level', '>=', Level::fromName($level)->value)
            ->when($since !== null, fn (Builder $query) => $query->where('created_at', '>=', $since))
            ->when($filters['channel'] ?? null, fn (Builder $query, string $channel) => $query->where('channel', $channel))
            ->when($filters['request'] ?? null, fn (Builder $query, string $id) => $query->where('request_id', $id))
            ->when($filters['q'] ?? null, fn (Builder $query, string $term) => $query->where('message', 'ilike', '%'.addcslashes($term, '%_\\').'%'))
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (AppLog $log): array => [
                'id' => $log->id,
                'level' => $log->level_name,
                'channel' => $log->channel,
                'message' => $log->message,
                'context' => $log->context,
                'requestId' => $log->request_id,
                'userId' => $log->user_id,
                'shopId' => $log->shop_id,
                'request' => $log->url !== null ? trim(($log->method ?? '').' '.$log->url) : null,
                'at' => $log->created_at->format('j M, H:i:s'),
                'ago' => $log->created_at->diffForHumans(),
            ]);

        return Inertia::render('Admin/Logs', [
            'logs' => $logs,
            'filters' => ['level' => $level, 'period' => $period, 'channel' => $filters['channel'] ?? null, 'request' => $filters['request'] ?? null, 'q' => $filters['q'] ?? null],
            // Lines per level in the last 24 hours, for the tiles above the list.
            'counts' => AppLog::query()->where('created_at', '>=', now()->subDay())
                ->select('level_name', DB::raw('count(*) as total'))->groupBy('level_name')->pluck('total', 'level_name'),
            'channels' => AppLog::query()->where('created_at', '>=', now()->subDays(14))->distinct()->orderBy('channel')->pluck('channel'),
        ]);
    }
}
