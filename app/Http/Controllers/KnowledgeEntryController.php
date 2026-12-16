<?php

namespace App\Http\Controllers;

use App\Http\Requests\Knowledge\SaveKnowledgeEntryRequest;
use App\Models\AssistantQuestionTopic;
use App\Models\KnowledgeEntry;
use App\Models\ProfileDraft;
use App\Models\Service;
use App\Models\Shop;
use App\Services\Auth\PhoneNormalizer;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "AI knowledge": what a clinic wants its assistant to know, in its own words.
 */
class KnowledgeEntryController extends Controller
{
    public function index(Request $request, CurrentShop $currentShop): Response
    {
        $shop = $currentShop->get();

        Gate::authorize('viewAny', KnowledgeEntry::class);

        return Inertia::render('Knowledge/Index', [
            'entries' => KnowledgeEntry::query()->orderBy('id')->get()->map(fn (KnowledgeEntry $entry): array => [
                'id' => $entry->id,
                'title' => $entry->title,
                'body' => $entry->body,
                'isActive' => $entry->is_active,
            ]),
            'limits' => [
                'entries' => KnowledgeEntry::MAX_ENTRIES,
                'characters' => KnowledgeEntry::MAX_ACTIVE_CHARS,
                'title' => KnowledgeEntry::MAX_TITLE_CHARS,
                'body' => KnowledgeEntry::MAX_BODY_CHARS,
            ],
            'usedCharacters' => KnowledgeEntry::activeCharacters(),
            'canManage' => $request->user()?->can('create', KnowledgeEntry::class) ?? false,
            'profileDraft' => ProfileDraft::bannerFor($request->user()),
            'unansweredTopics' => AssistantQuestionTopic::query()->has('questions')->count(),
            'overview' => $shop->isResponder() ? $this->overview($request, $shop) : null,
        ]);
    }

    /**
     * Everything besides the notes that an AI responder answers from, so the owner sees it on one page.
     *
     * @return array{name: string, phone: string|null, city: string|null, address: string|null, websiteUrl: string|null, aiIntro: string|null, services: list<array{id: int, name: string, description: string|null}>, canEdit: bool}
     */
    private function overview(Request $request, Shop $shop): array
    {
        return [
            'name' => $shop->name,
            'phone' => PhoneNormalizer::format($shop->phone),
            'city' => $shop->city,
            'address' => $shop->address,
            'websiteUrl' => $shop->websiteUrl(),
            'aiIntro' => $shop->assistantIntro(),
            'services' => Service::query()->where('is_active', true)->orderBy('name')->get()
                ->map(fn (Service $service): array => ['id' => $service->id, 'name' => $service->name, 'description' => $service->description])
                ->values()->all(),
            'canEdit' => $request->user()?->can('update', $shop) ?? false,
        ];
    }

    public function store(SaveKnowledgeEntryRequest $request): RedirectResponse
    {
        KnowledgeEntry::create($request->entryAttributes());
        Inertia::flash('success', __('Saved. The assistant uses it from its next reply.'));

        return back();
    }

    public function update(SaveKnowledgeEntryRequest $request, KnowledgeEntry $entry): RedirectResponse
    {
        $entry->update($request->entryAttributes());
        Inertia::flash('success', __('Saved. The assistant uses it from its next reply.'));

        return back();
    }

    public function toggle(Request $request, KnowledgeEntry $entry): RedirectResponse
    {
        Gate::authorize('update', $entry);

        $active = (bool) $request->validate(['is_active' => ['required', 'boolean']])['is_active'];

        if ($active && KnowledgeEntry::activeCharacters($entry->id) + mb_strlen($entry->body) > KnowledgeEntry::MAX_ACTIVE_CHARS) {
            throw ValidationException::withMessages(['is_active' => __('All active entries together can be up to :count characters. Shorten or switch off some.', ['count' => KnowledgeEntry::MAX_ACTIVE_CHARS])]);
        }

        $entry->update(['is_active' => $active]);

        return back();
    }

    public function destroy(KnowledgeEntry $entry): RedirectResponse
    {
        Gate::authorize('delete', $entry);

        $entry->delete();
        Inertia::flash('success', __('Deleted.'));

        return back();
    }
}
