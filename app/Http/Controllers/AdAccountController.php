<?php

namespace App\Http\Controllers;

use App\Jobs\RefreshShopAdvice;
use App\Jobs\SyncAdAccount;
use App\Models\AdAccount;
use App\Services\Ads\AdSync;
use App\Services\Ads\DemoAds;
use App\Services\Ads\MetaAdsClient;
use App\Services\Ads\ShopAdvisor;
use App\Services\Channels\MetaApiException;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The shop's Meta ad account: connecting it (read-only: the app never changes ads or spends money), trying the Ads page
 * with demo numbers, syncing now, disconnecting, and asking for new advice. Owners only: it is all money.
 */
class AdAccountController extends Controller
{
    private const STATE_KEY = 'ads.oauth_state';

    /** Ad accounts found at login, kept until the owner picks one (a person can manage several). */
    private const PENDING_KEY = 'ads.pending';

    public function __construct(private CurrentShop $currentShop, private MetaAdsClient $meta) {}

    /**
     * Off to Meta's login. Inertia follows it as a full page visit (it is another site).
     */
    public function connect(Request $request): HttpResponse
    {
        $this->authorizeOwner();

        if (! $this->meta->isConfigured()) {
            Inertia::flash('error', __('Connecting is not set up on this server yet.'));

            return back();
        }

        $state = Str::random(40);
        $request->session()->put(self::STATE_KEY, ['state' => $state, 'shop' => $this->currentShop->id()]);

        return Inertia::location($this->meta->authorizeUrl($this->redirectUri(), $state));
    }

    /**
     * Meta sends the owner back here with a one-time code (or an error when they cancelled).
     */
    public function callback(Request $request): RedirectResponse
    {
        $this->authorizeOwner();

        $expected = $request->session()->pull(self::STATE_KEY);
        $state = (string) $request->query('state');

        // The state proves this login was started here, by this person, for this shop.
        if (! is_array($expected) || $expected['shop'] !== $this->currentShop->id() || ! hash_equals((string) $expected['state'], $state)) {
            Inertia::flash('error', __('The login could not be confirmed. Please try again.'));

            return redirect()->route('marketing.ads');
        }

        if (! is_string($request->query('code')) || $request->query('code') === '') {
            Inertia::flash('error', __('Connecting was cancelled.'));

            return redirect()->route('marketing.ads');
        }

        try {
            $login = $this->meta->connect($request->query('code'), $this->redirectUri());
        } catch (MetaApiException $exception) {
            Log::warning('Meta ads connect failed', ['shop' => $this->currentShop->id(), 'error' => $exception->getMessage()]);
            Inertia::flash('error', $exception->getCode() === MetaAdsClient::DECLINED
                ? __('Reading ads was switched off in the Facebook login. Connect again and leave every permission on.')
                : __('Meta did not allow the connection: :reason', ['reason' => $exception->getMessage()]));

            return redirect()->route('marketing.ads');
        }

        if ($login['accounts'] === []) {
            Inertia::flash('error', __('This Facebook profile has no ad account. Log in with the profile that runs the shop’s ads.'));

            return redirect()->route('marketing.ads');
        }

        if (count($login['accounts']) === 1) {
            $this->keep($request, $login['accounts'][0], $login['access_token'], $login['token_expires_at'], $login['permissions']);

            return redirect()->route('marketing.ads');
        }

        $request->session()->put(self::PENDING_KEY, [
            'shop' => $this->currentShop->id(),
            'token' => encrypt($login['access_token']),
            'expires' => $login['token_expires_at']?->getTimestamp(),
            'permissions' => $login['permissions'],
            'accounts' => $login['accounts'],
        ]);

        return redirect()->route('marketing.ads');
    }

    /**
     * The owner picked which of their ad accounts is the shop's.
     */
    public function choose(Request $request): RedirectResponse
    {
        $this->authorizeOwner();

        $pending = $request->session()->pull(self::PENDING_KEY);
        $accounts = is_array($pending) && $pending['shop'] === $this->currentShop->id() && is_array($pending['accounts'] ?? null) ? $pending['accounts'] : [];
        $chosen = null;

        foreach ($accounts as $account) {
            if (is_array($account) && ($account['external_id'] ?? null) === $request->string('account')->toString()) {
                $chosen = $account;
            }
        }

        if ($chosen === null) {
            Inertia::flash('error', __('The login could not be confirmed. Please try again.'));

            return redirect()->route('marketing.ads');
        }

        $this->keep($request, $chosen, decrypt($pending['token']), $pending['expires'] !== null ? CarbonImmutable::createFromTimestamp($pending['expires']) : null, $pending['permissions'] ?? null);

        return redirect()->route('marketing.ads');
    }

    /**
     * The Ads page with made-up ads for the shop's own products, to see what it does before connecting.
     */
    public function demo(Request $request, AdSync $sync): RedirectResponse
    {
        $this->authorizeOwner();

        if (AdAccount::query()->exists()) {
            return redirect()->route('marketing.ads');
        }

        $account = AdAccount::query()->create([
            'shop_id' => $this->currentShop->id(),
            'connected_by' => $request->user()?->id,
            'external_id' => 'demo',
            'name' => __('Demo ads'),
            'currency' => 'GEL',
            'status' => AdAccount::STATUS_ACTIVE,
            'is_demo' => true,
        ]);

        // Demo numbers are made here, instantly; the advice is written in the background.
        $sync->sync($account);
        RefreshShopAdvice::dispatch($this->currentShop->id(), app()->getLocale());

        Inertia::flash('success', __('Demo ads added. Connect your real ad account any time.'));

        return redirect()->route('marketing.ads');
    }

    public function sync(): RedirectResponse
    {
        $this->authorizeOwner();

        $account = AdAccount::query()->firstOrFail();
        SyncAdAccount::dispatch($account->id);

        Inertia::flash('success', __('Getting the latest numbers from Meta. This takes a minute.'));

        return back();
    }

    public function destroy(DemoAds $demo): RedirectResponse
    {
        $this->authorizeOwner();

        $account = AdAccount::query()->firstOrFail();

        if ($account->is_demo) {
            $demo->forget($account);
        }

        $account->delete();
        Inertia::flash('success', __(':name disconnected.', ['name' => $account->name]));

        return redirect()->route('marketing.ads');
    }

    /**
     * New "what to do next" advice, written in the background. Only a few times a month: each one is an AI call.
     */
    public function advice(Request $request, ShopAdvisor $advisor): RedirectResponse
    {
        $this->authorizeOwner();
        // Written from profit and margins: money access too.
        Gate::authorize('viewFinancials', $this->currentShop->get());

        if (! $advisor->canRefresh($advisor->latest(), CarbonImmutable::now())) {
            Inertia::flash('error', __('This month’s :count AI advice are used up. New ones on the 1st.', ['count' => $advisor->aiLimit()]));

            return back();
        }

        RefreshShopAdvice::dispatch($this->currentShop->id(), app()->getLocale());
        Inertia::flash('success', __('Writing new advice. It appears here in a moment.'));

        return back();
    }

    /**
     * Keeps the chosen account (replacing demo ads or another account) and fetches its ads in the background.
     *
     * @param  array{external_id: string, name: string, currency: string}  $chosen
     * @param  list<string>|null  $permissions  What the login granted
     */
    private function keep(Request $request, array $chosen, string $token, ?\DateTimeInterface $expiresAt, ?array $permissions): void
    {
        $current = AdAccount::query()->first();

        if ($current !== null && $current->external_id !== $chosen['external_id']) {
            if ($current->is_demo) {
                app(DemoAds::class)->forget($current);
            }

            $current->delete();
        }

        $account = AdAccount::query()->updateOrCreate(
            ['shop_id' => $this->currentShop->id()],
            [
                'connected_by' => $request->user()?->id,
                'external_id' => $chosen['external_id'],
                'name' => mb_substr($chosen['name'], 0, 160),
                'currency' => $chosen['currency'],
                'access_token' => $token,
                'token_expires_at' => $expiresAt,
                'permissions' => $permissions,
                'status' => AdAccount::STATUS_ACTIVE,
                'last_error' => null,
                'is_demo' => false,
            ],
        );

        SyncAdAccount::dispatch($account->id);
        Inertia::flash('success', __(':name connected. Your ads appear here in a minute.', ['name' => $account->name]));
    }

    private function authorizeOwner(): void
    {
        Gate::authorize('manageAds', $this->currentShop->get());
    }

    private function redirectUri(): string
    {
        return route('marketing.ads.callback');
    }
}
