<?php

namespace App\Http\Controllers;

use App\Enums\Support\SupportCategory;
use App\Enums\Support\SupportStatus;
use App\Models\SupportMessage;
use App\Models\SupportRequest;
use App\Rules\NoMarkup;
use App\Services\Health\Alerter;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Help and ideas": anyone in a shop can ask for help, report a problem or suggest a feature, and talk it through in a chat.
 * Owners see every request of their shop; staff see their own.
 */
class SupportRequestController extends Controller
{
    public function __construct(private CurrentShop $currentShop) {}

    public function index(Request $request): Response
    {
        return $this->page($request, null);
    }

    public function show(Request $request, int $support): Response
    {
        return $this->page($request, $this->visible($request)->with(['user:id,name', 'messages.user:id,name'])->findOrFail($support));
    }

    /**
     * The shop writes back. Writing in a closed request opens it again.
     */
    public function reply(Request $request, int $support, Alerter $alerter): RedirectResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);
        $record = $this->visible($request)->findOrFail($support);
        // One announcement when it becomes our turn, not one per line they send.
        $ourTurn = ! $record->awaiting_reply || ! $record->status->isOpen();

        $record->messages()->create(['user_id' => $request->user()?->id, 'body' => trim($data['body'])]);
        $record->update([
            'status' => $record->status->isOpen() ? $record->status : ($record->replied_at !== null ? SupportStatus::InProgress : SupportStatus::New),
            'awaiting_reply' => true,
        ]);
        $record->touch();

        if ($ourTurn) {
            $alerter->announce(
                sprintf('%s wrote again: %s', (string) $this->currentShop->get()?->name, $record->subject),
                Str::limit(trim($data['body']), 600),
                rtrim((string) config('app.url'), '/').route('admin.requests.show', $record->id, false),
            );
        }

        return back();
    }

    public function close(Request $request, int $support): RedirectResponse
    {
        $record = $this->visible($request)->findOrFail($support);
        $record->update(['status' => SupportStatus::Done, 'awaiting_reply' => false]);

        Log::info('Shop closed a request', ['request_id' => $record->id, 'shop_id' => $record->shop_id]);
        Inertia::flash('success', __('The request is closed.'));

        return back();
    }

    public function store(Request $request, Alerter $alerter): RedirectResponse
    {
        $data = $request->validate([
            'category' => ['required', Rule::enum(SupportCategory::class)->only(SupportCategory::choices())],
            'subject' => ['required', 'string', new NoMarkup, 'max:160'],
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
            Str::limit($support->message, 600)."\n\n— ".($user !== null ? "{$user->name} ({$user->email}), ".$this->currentShop->role()?->value : 'unknown'),
            rtrim((string) config('app.url'), '/').route('admin.requests.show', $support->id, false),
        );

        Inertia::flash('success', __('Thank you! We got your message and will answer here.'));

        return redirect()->route('support.show', $support->id);
    }

    /**
     * Owners see every request of their shop, staff their own (the shop scope keeps other shops out).
     *
     * @return Builder<SupportRequest>
     */
    private function visible(Request $request): Builder
    {
        return SupportRequest::query()->when(! $this->currentShop->isOwner(), fn (Builder $query) => $query->where('user_id', $request->user()?->id));
    }

    /**
     * The list of requests, with one of them open as a chat or the form for a new one.
     */
    private function page(Request $request, ?SupportRequest $open): Response
    {
        $requests = $this->visible($request)
            ->with(['user:id,name', 'messages'])
            ->latest('updated_at')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (SupportRequest $support): array => $this->item($support));

        return Inertia::render('Support/Index', [
            'categories' => array_map(fn (SupportCategory $category): array => ['id' => $category->value, 'label' => __($category->label())], SupportCategory::choices()),
            'requests' => $requests,
            'ticket' => $open === null ? null : [
                ...$this->item($open),
                'messages' => [
                    $this->message(0, false, $open->user?->name, $open->message, $open->created_at),
                    ...$open->messages->map(fn (SupportMessage $message): array => $this->message($message->id, $message->from_admin, $message->user?->name, $message->body, $message->created_at))->all(),
                ],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function item(SupportRequest $support): array
    {
        $last = $support->messages->last();

        return [
            'id' => $support->id,
            'category' => $support->category->value,
            'subject' => $support->subject,
            'preview' => mb_strimwidth($last === null ? $support->message : $last->body, 0, 160, '…'),
            'status' => $support->status->value,
            'statusLabel' => $support->category === SupportCategory::FirstMessage && $support->status === SupportStatus::Declined ? __('Not approved') : __($support->status->label()),
            'open' => $support->status->isOpen(),
            'answered' => $last !== null && $last->from_admin,
            'author' => $support->user?->name,
            'createdOn' => $support->created_at->locale(app()->getLocale())->translatedFormat('j F Y'),
        ];
    }

    /**
     * @return array{id: int, fromAdmin: bool, author: string|null, body: string, at: string}
     */
    private function message(int $id, bool $fromAdmin, ?string $author, string $body, Carbon $at): array
    {
        return ['id' => $id, 'fromAdmin' => $fromAdmin, 'author' => $fromAdmin ? null : $author, 'body' => $body, 'at' => $at->locale(app()->getLocale())->translatedFormat('j F, H:i')];
    }
}
