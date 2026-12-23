<?php

namespace App\Http\Controllers;

use App\Enums\ChannelProvider;
use App\Http\Requests\ProfileImport\ApplyProfileDraftRequest;
use App\Http\Requests\ProfileImport\SaveWebsiteRequest;
use App\Models\ChannelConnection;
use App\Models\KnowledgeEntry;
use App\Models\ProfileDraft;
use App\Models\Service;
use App\Models\Shop;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Profile\BusinessProfileDrafter;
use App\Services\Profile\FetchAllowance;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Fill my business from my accounts": the AI's draft of a clinic's or AI responder's details, read from its Instagram,
 * Facebook and website. The owner reviews and edits it; nothing is saved until they apply it.
 */
class ProfileImportController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private FetchAllowance $allowance) {}

    public function show(): Response
    {
        $shop = $this->shop();
        $draft = ProfileDraft::current();
        $open = $draft !== null && $draft->isOpen();

        return Inertia::render('Profile/Import', [
            'connections' => ChannelConnection::query()
                ->whereIn('provider', [ChannelProvider::Instagram, ChannelProvider::Facebook])
                ->oldest('id')->get()
                ->map(fn (ChannelConnection $connection): array => ['provider' => $connection->provider->value, 'name' => $connection->name, 'isDemo' => $connection->is_demo])->all(),
            'draft' => $open ? $this->draftProps($draft, $shop) : null,
            'websiteUrl' => $shop->websiteUrl(),
            'fetches' => $this->allowance->props($shop),
            'current' => [
                'city' => $shop->city,
                'address' => $shop->address,
                'phone' => $shop->phone,
                'aiIntro' => $shop->assistantIntro(),
            ],
            'currency' => $shop->currency()->symbol(),
            'canManage' => Gate::allows('update', $shop),
        ]);
    }

    /**
     * The state of the draft, for the page to poll while it is being read.
     */
    public function status(): JsonResponse
    {
        $draft = ProfileDraft::current();

        return response()->json(['status' => $draft?->status]);
    }

    public function start(): RedirectResponse
    {
        $shop = $this->shop();
        Gate::authorize('update', $shop);

        $hasAccount = ChannelConnection::query()->whereIn('provider', [ChannelProvider::Instagram, ChannelProvider::Facebook])
            ->where('status', ChannelConnection::STATUS_ACTIVE)->exists();

        if (! $hasAccount && $shop->websiteUrl() === null) {
            Inertia::flash('error', __('Connect Instagram or Facebook, or enter your website, first.'));

            return back();
        }

        $refusal = $this->allowance->start($shop);

        if ($refusal !== null) {
            Inertia::flash('error', $refusal);

            return back();
        }

        Inertia::flash('success', __('Reading your accounts. This takes a minute.'));

        return redirect()->route('profile-import.show');
    }

    /**
     * Saves (or removes) the website address; with "read" the accounts and website are read again right away.
     */
    public function website(SaveWebsiteRequest $request): RedirectResponse
    {
        $shop = $this->shop();
        Gate::authorize('update', $shop);

        $url = $request->websiteAddress();
        $settings = $shop->settings ?? [];

        if ($url === null) {
            unset($settings['website_url']);
        } else {
            $settings['website_url'] = $url;
        }

        $shop->update(['settings' => $settings]);

        if ($request->boolean('read') && $url !== null) {
            $refusal = $this->allowance->start($shop);
            Inertia::flash($refusal === null ? 'success' : 'error', $refusal ?? __('Reading your accounts. This takes a minute.'));
        } else {
            Inertia::flash('success', __('Saved.'));
        }

        return back();
    }

    /**
     * Saves what the owner left ticked. Existing services, knowledge and questions with the same name are left alone, and
     * so are contact details that are already filled in.
     */
    public function apply(ApplyProfileDraftRequest $request): RedirectResponse
    {
        $shop = $this->shop();
        Gate::authorize('update', $shop);
        $draft = ProfileDraft::current();

        abort_unless($draft !== null && $draft->status === ProfileDraft::READY, 404);

        $skipped = 0;
        $counts = DB::transaction(function () use ($request, $shop, &$skipped): array {
            return [
                'services' => $shop->isResponder() ? 0 : $this->saveServices((array) $request->validated('services', [])),
                'knowledge' => $this->saveKnowledge($request, $skipped),
                'faq' => $this->saveFaq($shop, (array) $request->validated('faq', [])),
            ];
        });

        $this->saveShopDetails($shop, $request);
        $draft->update(['status' => ProfileDraft::APPLIED]);

        Inertia::flash('success', match (true) {
            ! $shop->isResponder() => __('Saved: :services services, :knowledge knowledge entries, :faq common questions.', $counts),
            $skipped > 0 => __('Saved: :knowledge entries. :skipped did not fit: switch off or shorten some of what your AI knows.', ['knowledge' => $counts['knowledge'], 'skipped' => $skipped]),
            default => __('Saved: :knowledge entries of what your AI knows.', ['knowledge' => $counts['knowledge']]),
        });

        return redirect()->route('knowledge.index');
    }

    public function dismiss(): RedirectResponse
    {
        Gate::authorize('update', $this->shop());

        ProfileDraft::current()?->update(['status' => ProfileDraft::DISMISSED]);

        return redirect()->route('settings.channels');
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function saveServices(array $items): int
    {
        $existing = Service::query()->pluck('name')->map(fn (string $name): string => mb_strtolower(trim($name)))->all();
        $saved = 0;

        foreach ($items as $item) {
            $name = trim((string) $item['name']);

            if (in_array(mb_strtolower($name), $existing, true)) {
                continue;
            }

            $price = $item['price'] ?? null;
            $blank = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;

            Service::create([
                'name' => $name,
                'category' => $blank($item['category'] ?? null),
                'description' => $blank($item['description'] ?? null),
                'price' => $price !== null ? (int) $price : null,
                'price_from' => $price !== null && filter_var($item['price_from'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ]);
            $existing[] = mb_strtolower($name);
            $saved++;
        }

        return $saved;
    }

    /**
     * @param  int  $skipped  Counts the entries that did not fit into the business's knowledge limits
     */
    private function saveKnowledge(ApplyProfileDraftRequest $request, int &$skipped): int
    {
        $items = (array) $request->validated('knowledge', []);
        $summary = trim((string) $request->validated('summary', ''));

        if ($request->boolean('summary_include') && $summary !== '') {
            array_unshift($items, ['title' => __('About the business'), 'body' => $summary]);
        }

        $titles = KnowledgeEntry::query()->pluck('title')->map(fn (string $title): string => mb_strtolower(trim($title)))->all();
        $count = KnowledgeEntry::query()->count();
        $characters = KnowledgeEntry::activeCharacters();
        $saved = 0;

        foreach ($items as $item) {
            $title = trim((string) $item['title']);
            $body = trim((string) $item['body']);

            if (in_array(mb_strtolower($title), $titles, true)) {
                continue;
            }

            if ($count >= KnowledgeEntry::MAX_ENTRIES || $characters + mb_strlen($body) > KnowledgeEntry::MAX_ACTIVE_CHARS) {
                $skipped++;

                continue;
            }

            KnowledgeEntry::create(['title' => $title, 'body' => $body]);
            $titles[] = mb_strtolower($title);
            $count++;
            $characters += mb_strlen($body);
            $saved++;
        }

        return $saved;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function saveFaq(Shop $shop, array $items): int
    {
        if ($shop->isResponder()) {
            return 0;
        }

        $faq = $shop->faqItems();
        $known = array_map(fn (array $item): string => mb_strtolower(trim($item['question'])), $faq);
        $saved = 0;

        foreach ($items as $item) {
            $question = trim((string) $item['question']);
            $next = [...$faq, ['question' => $question, 'answer' => trim((string) $item['answer'])]];

            if (in_array(mb_strtolower($question), $known, true) || count($next) > $shop->faqMaxItems() || Shop::faqLength($next) > $shop->faqMaxChars()) {
                continue;
            }

            $faq = $next;
            $known[] = mb_strtolower($question);
            $saved++;
        }

        if ($saved > 0) {
            $shop->update(['settings' => [...($shop->settings ?? []), 'faq' => $faq]]);
        }

        return $saved;
    }

    /**
     * City, address and phone only where the shop has none yet; the assistant's first message only when ticked and empty.
     */
    private function saveShopDetails(Shop $shop, ApplyProfileDraftRequest $request): void
    {
        $blank = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;
        $details = [];

        if ($request->boolean('contact_include')) {
            foreach (['city', 'address'] as $field) {
                if (blank($shop->{$field}) && $blank($request->validated($field)) !== null) {
                    $details[$field] = $blank($request->validated($field));
                }
            }

            $phone = PhoneNormalizer::normalizeMobile($blank($request->validated('phone')), $shop->country);

            if (blank($shop->phone) && $phone !== null) {
                $details['phone'] = $phone;
            }
        }

        $intro = $blank($request->validated('ai_intro'));
        $settings = $shop->settings ?? [];

        if (! $shop->isClinic() && $request->boolean('ai_intro_include') && $intro !== null && $shop->assistantIntro() === null && ! $shop->assistantIntroIsOff()) {
            $settings['ai_intro'] = $intro;
        }

        if ($details !== [] || $settings !== ($shop->settings ?? [])) {
            $shop->update([...$details, 'settings' => $settings]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function draftProps(ProfileDraft $draft, Shop $shop): array
    {
        $data = $draft->data ?? [];

        // An AI responder has no services: what was found about each is one more thing its AI should know.
        if ($shop->isResponder()) {
            $data['knowledge'] = BusinessProfileDrafter::withServicesAsKnowledge($data['services'] ?? [], $data['knowledge'] ?? []);
            $data['services'] = [];
        }

        return [
            'status' => $draft->status,
            'error' => $draft->error,
            'sources' => $draft->sources ?? [],
            'updatedAt' => $draft->updated_at->toIso8601String(),
            'summary' => $data['summary'] ?? null,
            'city' => $data['city'] ?? null,
            'address' => $data['address'] ?? null,
            'phone' => $data['phone'] ?? null,
            'aiIntro' => $data['ai_intro'] ?? null,
            'services' => array_map(fn (array $service): array => [
                ...$service,
                'price' => $service['price'] === null ? '' : rtrim(rtrim(number_format((float) $service['price'], 2, '.', ''), '0'), '.'),
            ], $data['services'] ?? []),
            'knowledge' => $data['knowledge'] ?? [],
            'faq' => $data['faq'] ?? [],
        ];
    }

    private function shop(): Shop
    {
        return $this->currentShop->get();
    }
}
