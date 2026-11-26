<?php

namespace App\Http\Controllers;

use App\Enums\ShopRole;
use App\Enums\Support\SupportCategory;
use App\Enums\Support\SupportStatus;
use App\Models\SupportRequest;
use App\Services\Health\Alerter;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Help and ideas": anyone in a shop can ask for help, report a problem or suggest a feature, and see the answers.
 * Owners see every request of their shop; staff see their own.
 */
class SupportRequestController extends Controller
{
    public function __construct(private CurrentShop $currentShop) {}

    public function index(Request $request): Response
    {
        $requests = SupportRequest::query()
            ->when(! $this->currentShop->isOwner(), fn (Builder $query) => $query->where('user_id', $request->user()?->id))
            ->with('user:id,name')
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn (SupportRequest $support): array => [
                'id' => $support->id,
                'category' => $support->category->value,
                'subject' => $support->subject,
                'message' => $support->message,
                'status' => $support->status->value,
                'statusLabel' => __($support->status->label()),
                'reply' => $support->reply,
                'repliedOn' => $support->replied_at?->locale(app()->getLocale())->translatedFormat('j F, H:i'),
                'author' => $support->user?->name,
                'createdOn' => $support->created_at->locale(app()->getLocale())->translatedFormat('j F Y'),
            ]);

        return Inertia::render('Support/Index', [
            'categories' => array_map(fn (SupportCategory $category): array => ['id' => $category->value, 'label' => __($category->label())], SupportCategory::cases()),
            'requests' => $requests,
        ]);
    }

    public function store(Request $request, Alerter $alerter): RedirectResponse
    {
        $data = $request->validate([
            'category' => ['required', Rule::enum(SupportCategory::class)],
            'subject' => ['required', 'string', 'max:160'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
            'page_url' => ['nullable', 'string', 'max:2048'],
        ]);

        $shop = $this->currentShop->get();
        $user = $request->user();

        $support = SupportRequest::query()->create([
            'user_id' => $user?->id,
            'category' => $data['category'],
            'subject' => trim($data['subject']),
            'message' => trim($data['message']),
            'status' => SupportStatus::New,
            'page_url' => $data['page_url'] ?? null,
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
        ]);

        Log::info('Shop sent a request', ['request_id' => $support->id, 'category' => $support->category->value, 'shop_id' => $shop?->id]);

        $alerter->announce(
            sprintf('%s from %s: %s', SupportCategory::from($data['category'])->label(), (string) $shop?->name, $support->subject),
            Str::limit($support->message, 600)."\n\n— ".($user !== null ? "{$user->name} ({$user->email}), ".($this->currentShop->role() === ShopRole::Owner ? 'owner' : 'staff') : 'unknown'),
            rtrim((string) config('app.url'), '/').route('admin.requests.show', $support->id, false),
        );

        Inertia::flash('success', __('Thank you! We got your message and will answer here.'));

        return back();
    }
}
