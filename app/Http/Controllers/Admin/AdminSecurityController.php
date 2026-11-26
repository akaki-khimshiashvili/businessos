<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AuthEventType;
use App\Http\Controllers\Controller;
use App\Models\AuthEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The security log: sign-ins (shop app and console), failed passwords, locked accounts, password resets, invites.
 */
class AdminSecurityController extends Controller
{
    /** Events that are worth a look when they pile up. */
    private const WORRYING = [AuthEventType::LoginFailed, AuthEventType::AccountLocked, AuthEventType::AdminLoginFailed, AuthEventType::LoginCodeFailed, AuthEventType::LoginThrottled];

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'type' => ['nullable', Rule::enum(AuthEventType::class)],
            'q' => ['nullable', 'string', 'max:200'],
            'problems' => ['nullable', 'boolean'],
        ]);

        $events = AuthEvent::query()
            ->with('user:id,name,email')
            ->when($filters['type'] ?? null, fn (Builder $query, string $type) => $query->where('type', $type))
            ->when($request->boolean('problems'), fn (Builder $query) => $query->whereIn('type', self::WORRYING))
            ->when($filters['q'] ?? null, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                ->where('identifier', 'ilike', '%'.addcslashes($term, '%_\\').'%')
                ->orWhere('ip_address', 'ilike', '%'.addcslashes($term, '%_\\').'%')))
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (AuthEvent $event): array => [
                'id' => $event->id,
                'type' => $event->type->value,
                'worrying' => in_array($event->type, self::WORRYING, true),
                'identifier' => $event->identifier,
                'user' => $event->user === null ? null : ['name' => $event->user->name, 'email' => $event->user->email],
                'shopId' => $event->shop_id,
                'ip' => $event->ip_address,
                'device' => $event->user_agent,
                'meta' => $event->meta,
                'at' => $event->created_at->format('j M, H:i:s'),
            ]);

        return Inertia::render('Admin/Security', [
            'events' => $events,
            'filters' => ['type' => $filters['type'] ?? null, 'q' => $filters['q'] ?? null, 'problems' => $request->boolean('problems')],
            'types' => array_map(fn (AuthEventType $type): string => $type->value, AuthEventType::cases()),
            'last24h' => [
                'signIns' => AuthEvent::query()->whereIn('type', [AuthEventType::LoginSucceeded, AuthEventType::AdminLoginSucceeded])->where('created_at', '>=', now()->subDay())->count(),
                'failed' => AuthEvent::query()->whereIn('type', self::WORRYING)->where('created_at', '>=', now()->subDay())->count(),
                'locked' => AuthEvent::query()->where('type', AuthEventType::AccountLocked)->where('created_at', '>=', now()->subDay())->count(),
            ],
        ]);
    }
}
