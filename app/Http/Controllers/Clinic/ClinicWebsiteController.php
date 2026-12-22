<?php

namespace App\Http\Controllers\Clinic;

use App\Enums\WebsiteTemplate;
use App\Http\Controllers\Controller;
use App\Http\Requests\Clinic\PublishClinicWebsiteRequest;
use App\Http\Requests\Clinic\SaveClinicStudioRequest;
use App\Http\Requests\Clinic\SaveClinicTemplateRequest;
use App\Http\Requests\Clinic\SaveClinicWebsiteRequest;
use App\Jobs\PublishWebsite;
use App\Models\ShopWebsite;
use App\Services\Website\ClinicLook;
use App\Services\Website\ClinicSiteBundle;
use App\Services\Website\ClinicWebsitePanel;
use App\Services\Website\Hosts\SiteHostException;
use App\Services\Website\WebsiteAddresses;
use App\Services\Website\WebsitePublisher;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A clinic's or appointments business's own website (name.netlify.app): its services and doctors (team) with Book buttons that lead to the booking page.
 * One click makes it: Publish picks the address from the clinic's name, switches the booking page on and puts the site
 * online. Services and doctors on the site follow the clinic's data by themselves.
 */
class ClinicWebsiteController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private WebsitePublisher $publisher, private WebsiteAddresses $addresses, private ClinicWebsitePanel $panel) {}

    public function index(Request $request): Response
    {
        Gate::authorize('view', ShopWebsite::class);

        return Inertia::render('Website/Clinic', $this->panel->props($this->currentShop->get(), $request->user()?->can('manage', ShopWebsite::class) ?? false));
    }

    /**
     * The one press on "Deploy website": saves the address the owner typed (making the website on first use, moving it
     * when the name changed) and puts it online. The job also switches the booking page on.
     */
    public function publish(PublishClinicWebsiteRequest $request): RedirectResponse
    {
        $shop = $this->currentShop->get();
        $website = ShopWebsite::query()->first();
        $subdomain = $request->validated('subdomain');
        // The design chosen before the first deploy; an existing site keeps the one saved on it.
        $template = WebsiteTemplate::tryFrom((string) $request->validated('template')) ?? WebsiteTemplate::Clinic;
        // What the owner shaped in the Studio before there was a site to save it on.
        $studio = ClinicLook::toSettings($request->studio());

        if ($website?->status === ShopWebsite::PUBLISHING) {
            return back();
        }

        if ($website === null || $website->subdomain !== $subdomain) {
            try {
                $website = $this->publisher->chooseAddress($shop, $subdomain, $website, fn (): array => ['template' => $template, 'settings' => [...$studio, 'tagline' => null, 'about' => null], 'status' => ShopWebsite::DRAFT]);
            } catch (SiteHostException $exception) {
                return back()->withErrors(['subdomain' => $exception->getMessage()]);
            }
        }

        $website->update([
            'template' => $website->template->isClinic() ? $website->template : $template,
            // An existing site takes the Studio's values only when they came with the request.
            ...($request->hasStudio() && $website->wasRecentlyCreated === false ? ['settings' => [...array_diff_key($website->settings ?? [], ['draft' => true]), ...$studio, 'tagline' => null, 'about' => null]] : []),
            'status' => ShopWebsite::PUBLISHING,
            'error' => null,
        ]);
        PublishWebsite::dispatch($website->id, $request->user()?->id);
        Inertia::flash('success', __('Publishing… It takes a few seconds.'));

        return back();
    }

    /**
     * Saves the design of a site that already exists (nothing goes online until the owner publishes).
     */
    public function saveTemplate(SaveClinicTemplateRequest $request): RedirectResponse
    {
        $website = ShopWebsite::query()->firstOrFail();
        $website->update(['template' => WebsiteTemplate::from($request->validated('template'))]);
        Inertia::flash('success', __('Design saved. Publish to put it on your website.'));

        return back();
    }

    /**
     * The site as one of the designs would look with the clinic's own data. Nothing is saved or published. It shows the
     * draft when there is one (?saved=1: what is saved), or, with ?state=<base64url json>, a look that exists only in the
     * editor (before the first deploy there is no site to hold a draft).
     */
    public function preview(Request $request, ClinicSiteBundle $site, ?string $template = null): HttpResponse
    {
        Gate::authorize('view', ShopWebsite::class);

        $design = WebsiteTemplate::tryFrom((string) $template);
        abort_if($template !== null && ($design === null || ! $design->isClinic()), 404);

        $shop = $this->currentShop->get();
        $website = ShopWebsite::query()->first() ?? new ShopWebsite([
            'shop_id' => $shop->id,
            'subdomain' => $this->panel->freeAddresses($shop)[0] ?? ClinicWebsitePanel::fallbackName($shop),
            'template' => WebsiteTemplate::Clinic,
            'settings' => ['tagline' => null, 'about' => null],
        ]);

        $sent = $this->previewState($request);
        $state = $sent ?? ($website->exists && ! $request->boolean('saved') ? ClinicLook::current($website) : ClinicLook::saved($website));

        return response($site->page($website, live: false, template: $design ?? ClinicLook::design($sent['template'] ?? $state['template']), state: $state, preview: true))
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Cache-Control', 'no-store');
    }

    /**
     * The look sent in the address by the editor (cleaned like anything saved); null when none came.
     *
     * @return array{template: string, look: array<string, string>, words: array<string, string|null>, sections: array<string, bool>}|null
     */
    private function previewState(Request $request): ?array
    {
        $sent = $request->query('state');

        if (! is_string($sent) || $sent === '') {
            return null;
        }

        $json = strlen($sent) > 6000 ? false : base64_decode(strtr($sent, '-_', '+/'), true);
        abort_if($json === false || strlen($json) > 4096, 422);

        $data = json_decode($json, true);
        abort_unless(is_array($data), 422);

        return ['template' => ClinicLook::design(is_string($data['template'] ?? null) ? $data['template'] : null)->value, ...ClinicLook::clean($data['look'] ?? [], $data['words'] ?? [], $data['sections'] ?? [])];
    }

    /**
     * The Studio: the design, look, words and sections as they are in the draft (or saved), what is saved, and the
     * options. It also works before the first deploy: the editor then keeps the state itself.
     */
    public function studio(Request $request): Response
    {
        Gate::authorize('view', ShopWebsite::class);

        $shop = $this->currentShop->get();
        $website = ShopWebsite::query()->first();
        $saved = $website === null ? ['template' => WebsiteTemplate::Clinic->value, ...ClinicLook::clean([])] : ClinicLook::saved($website);
        $current = $website === null ? $saved : ClinicLook::current($website);
        $draft = $website?->draft();
        $address = Arr::only($this->panel->props($shop, false), ['host', 'suggestion']);

        return Inertia::render('Website/ClinicStudio', [
            'website' => [
                'exists' => $website !== null,
                'status' => $website?->status,
                'url' => $website?->url,
                'subdomain' => $website?->subdomain,
                'publishedTemplate' => $website?->published_at === null ? null : ($website->settings['published_template'] ?? WebsiteTemplate::Clinic->value),
                'isPublic' => $website?->isPublic() ?? false,
                'draftSavedAt' => $draft === null ? null : $draft['saved_at']->toIso8601String(),
            ],
            'values' => $this->studioValues($current),
            'saved' => $this->studioValues($saved),
            'designs' => array_map(fn (WebsiteTemplate $design): array => [
                'value' => $design->value,
                'label' => __($design->label()),
                'description' => __($design->description()),
                'previewUrl' => route('clinic-website.preview', ['template' => $design->value], false),
                'defaults' => ClinicLook::defaults($design),
            ], WebsiteTemplate::clinicOptions()),
            'options' => ClinicLook::options(),
            'limits' => ClinicLook::LIMITS,
            'canManage' => $request->user()?->can('manage', ShopWebsite::class) ?? false,
            'previewUrl' => route('clinic-website.preview', [], false),
            // An appointments business also gets the line its kind gives the hero until the owner writes one.
            'clinic' => [
                'name' => $shop->name,
                'defaultTagline' => $shop->isAppointments() ? __($shop->appointmentKind()->tagline(), [], $shop->buyerLanguage()) : null,
            ],
            // For the first deploy: where the site will live and a free name to start from.
            'host' => $address['host'],
            'suggestion' => $address['suggestion'],
        ]);
    }

    /**
     * Keeps what the editor changed so far, without touching the live site (a draft is only for the editor and its preview).
     */
    public function saveDraft(SaveClinicStudioRequest $request): HttpResponse
    {
        $website = ShopWebsite::query()->firstOrFail();
        $website->update(['settings' => [
            ...($website->settings ?? []),
            'draft' => [...$request->studio(), 'saved_at' => now()->toIso8601String()],
        ]]);

        return response()->noContent();
    }

    /**
     * Throws the draft away: the Studio goes back to what is saved.
     */
    public function discardDraft(): HttpResponse
    {
        Gate::authorize('manage', ShopWebsite::class);

        ShopWebsite::query()->firstOrFail()->forgetDraft();

        return response()->noContent();
    }

    /**
     * Saves the Studio for real: the design, look, words and sections go on the site and the draft is done with (a site
     * on an outside host carries them in its page, so it is published again).
     */
    public function saveStudio(SaveClinicStudioRequest $request): RedirectResponse
    {
        $website = ShopWebsite::query()->firstOrFail();
        $studio = $request->studio();
        $website->update([
            'template' => $studio['template'],
            'settings' => [...array_diff_key($website->settings ?? [], ['draft' => true]), ...ClinicLook::toSettings($studio), 'tagline' => null, 'about' => null],
        ]);

        if ($website->wasChanged() && $website->isPublic() && $website->host !== 'local' && $website->status !== ShopWebsite::PUBLISHING) {
            $website->update(['status' => ShopWebsite::PUBLISHING, 'error' => null]);
            PublishWebsite::dispatch($website->id, $request->user()?->id);
            Inertia::flash('success', __('Saved. Publishing… It takes a few seconds.'));

            return back();
        }

        Inertia::flash('success', __('Saved.'));

        return back();
    }

    /**
     * @param  array{template: string, look: array<string, string>, words: array<string, string|null>, sections: array<string, bool>}  $state
     * @return array{template: string, look: array<string, string|null>, words: array<string, string>, sections: array<string, bool>}
     */
    private function studioValues(array $state): array
    {
        return [
            'template' => $state['template'],
            'look' => [...array_fill_keys(ClinicLook::KEYS, null), ...$state['look']],
            'words' => array_map(fn (?string $value): string => $value ?? '', $state['words']),
            'sections' => $state['sections'],
        ];
    }

    /**
     * Saves the words on the site (a site on an outside host carries them in its page, so it is published again).
     */
    public function update(SaveClinicWebsiteRequest $request): RedirectResponse
    {
        $website = ShopWebsite::query()->firstOrFail();
        // The same place the Studio writes: the words (the line and text written before it are folded in and cleared).
        $words = ClinicLook::fromSettings($website->settings ?? [])['words'];
        $website->update(['settings' => [...($website->settings ?? []), 'words' => [...$words, ...$request->words()], 'tagline' => null, 'about' => null]]);

        if ($website->wasChanged() && $website->isPublic() && $website->host !== 'local' && $website->status !== ShopWebsite::PUBLISHING) {
            $website->update(['status' => ShopWebsite::PUBLISHING, 'error' => null]);
            PublishWebsite::dispatch($website->id, $request->user()?->id);
            Inertia::flash('success', __('Saved. Publishing… It takes a few seconds.'));

            return back();
        }

        Inertia::flash('success', __('Saved.'));

        return back();
    }

    /**
     * Takes the website offline: visitors see nothing until it is published again.
     */
    public function takeOffline(): RedirectResponse
    {
        Gate::authorize('manage', ShopWebsite::class);

        ShopWebsite::query()->firstOrFail()->update(['status' => ShopWebsite::OFFLINE]);
        Inertia::flash('success', __('The website is offline. Publish it again any time.'));

        return back();
    }

    /**
     * Whether a name is free, while the owner types it.
     */
    public function checkAddress(Request $request): JsonResponse
    {
        Gate::authorize('manage', ShopWebsite::class);

        $name = WebsiteAddresses::normalize((string) $request->query('name'));
        $available = $name !== '' && ! $this->addresses->isTaken($name);

        return response()->json([
            'name' => $name,
            'available' => $available,
            'alternatives' => ! $available && WebsiteAddresses::isValid($name) ? $this->addresses->alternatives($name, $this->currentShop->get()?->city) : [],
        ]);
    }
}
