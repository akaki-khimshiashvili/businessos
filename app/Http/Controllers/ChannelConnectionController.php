<?php

namespace App\Http\Controllers;

use App\Enums\ChannelProvider;
use App\Models\AccountPost;
use App\Models\ChannelConnection;
use App\Models\Product;
use App\Models\ProfileDraft;
use App\Models\Scopes\ShopScope;
use App\Models\ShopifyStore;
use App\Services\Channels\MetaApiException;
use App\Services\Channels\MetaClient;
use App\Services\Health\Alerter;
use App\Services\Shopify\ShopifyClient;
use App\Support\ShopTime;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * "Connected accounts": the owner logs in with Meta once and the shop's Facebook Page / Instagram / WhatsApp messages
 * are imported from then on.
 */
class ChannelConnectionController extends Controller
{
    private const STATE_KEY = 'channels.oauth_state';

    /** Pages the owner may be brought back to after Meta's login, by the "return" value they connect with. */
    private const RETURN_ROUTES = ['shop' => 'settings.shop'];

    /** The part of the page that sent them to Meta. */
    private const RETURN_FRAGMENTS = ['settings.shop' => '#autofill'];

    public function __construct(private CurrentShop $currentShop, private MetaClient $meta, private ShopifyClient $shopify) {}

    public function index(): Response
    {
        Gate::authorize('update', $this->currentShop->get());
        $shop = $this->currentShop->get();

        return Inertia::render('Settings/Channels', [
            'connections' => ChannelConnection::query()->oldest('id')->get()->map(fn (ChannelConnection $connection): array => [
                'id' => $connection->id,
                'provider' => $connection->provider->value,
                'name' => $connection->name,
                'username' => $connection->username,
                'status' => $connection->status,
                'lastError' => $connection->last_error,
                'isDemo' => $connection->is_demo,
                'connectedAt' => $connection->created_at->locale(app()->getLocale())->translatedFormat('j F Y'),
                'chatsCount' => $connection->conversations()->count(),
            ])->all(),
            'aiReplies' => $this->currentShop->get()?->aiRepliesEnabled() ?? false,
            // Clinics and AI responders: the draft of their details read from the connected accounts.
            'profileDraft' => $shop === null || $shop->isShop() || ! ($draft = ProfileDraft::current())?->isOpen() ? null : ['status' => $draft->status],
            'configured' => [
                'facebook' => $this->meta->isConfigured(ChannelProvider::Facebook),
                'instagram' => $this->meta->isConfigured(ChannelProvider::Instagram),
                'whatsapp' => $this->meta->isConfigured(ChannelProvider::Whatsapp),
            ],
            'shopify' => $this->shopifyProps(),
        ]);
    }

    /**
     * Off to Meta's login. Inertia follows it as a full page visit (it is another site).
     */
    public function connect(Request $request, ChannelProvider $provider): HttpResponse
    {
        Gate::authorize('update', $this->currentShop->get());

        if (! $this->meta->isConfigured($provider)) {
            Inertia::flash('error', __('Connecting is not set up on this server yet.'));

            return back();
        }

        $state = Str::random(40);
        $return = $request->input('return');
        $request->session()->put(self::STATE_KEY, [
            'state' => $state,
            'provider' => $provider->value,
            'shop' => $this->currentShop->id(),
            ...(is_string($return) && isset(self::RETURN_ROUTES[$return]) ? ['return' => $return] : []),
        ]);

        return Inertia::location($this->meta->authorizeUrl($provider, $this->redirectUri($provider), $state));
    }

    /**
     * Meta sends the owner back here with a one-time code (or an error when they cancelled).
     */
    public function callback(Request $request, ChannelProvider $provider): RedirectResponse
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        $expected = $request->session()->pull(self::STATE_KEY);
        $state = (string) $request->query('state');
        $returnRoute = self::RETURN_ROUTES[is_array($expected) ? (string) ($expected['return'] ?? '') : ''] ?? 'settings.channels';
        $returnUrl = route($returnRoute).(self::RETURN_FRAGMENTS[$returnRoute] ?? '');

        // The state proves this login was started here, by this person, for this shop.
        if (! is_array($expected) || $expected['provider'] !== $provider->value || $expected['shop'] !== $shop?->id || ! hash_equals((string) $expected['state'], $state)) {
            Inertia::flash('error', __('The login could not be confirmed. Please try again.'));

            return redirect()->to($returnUrl);
        }

        if (! is_string($request->query('code')) || $request->query('code') === '') {
            Inertia::flash('error', __('Connecting was cancelled.'));

            return redirect()->to($returnUrl);
        }

        try {
            $accounts = $this->meta->connect($provider, $request->query('code'), $this->redirectUri($provider));
        } catch (MetaApiException $exception) {
            Log::warning('Meta connect failed', ['provider' => $provider->value, 'shop' => $shop?->id, 'error' => $exception->getMessage()]);
            Inertia::flash('error', __('Meta did not allow the connection: :reason', ['reason' => $exception->getMessage()]));

            return redirect()->to($returnUrl);
        }

        if ($accounts === []) {
            Inertia::flash('error', $provider === ChannelProvider::Whatsapp
                ? __('No WhatsApp number was shared. Connect again and finish every step in Meta’s window.')
                : __('No Facebook Page was shared. Connect again and tick your shop’s Page.'));

            return redirect()->to($returnUrl);
        }

        // A shop has one Instagram account and one Facebook Page: its chats, its AI replies and its buyers all belong to
        // that one profile.
        if ($provider !== ChannelProvider::Whatsapp) {
            $isInstagram = $provider === ChannelProvider::Instagram;

            if (count($accounts) > 1) {
                Inertia::flash('error', $isInstagram
                    ? __('Choose only one Instagram account: a shop connects one. Connect again and pick just the shop’s account.')
                    : __('Choose only one Facebook Page: a shop connects one. Connect again and tick just the shop’s Page.'));

                return redirect()->to($returnUrl);
            }

            $current = ChannelConnection::query()->where('provider', $provider)->where('is_demo', false)->first();

            // Logging in again with the same account renews it; a different one needs the current one disconnected first.
            if ($current !== null && $current->external_id !== $accounts[0]['external_id']) {
                Inertia::flash('error', $isInstagram
                    ? __(':name is already connected. Disconnect it first to connect another Instagram account.', ['name' => $current->name])
                    : __(':name is already connected. Disconnect it first to connect another Facebook Page.', ['name' => $current->name]));

                return redirect()->to($returnUrl);
            }
        }

        foreach ($accounts as $account) {
            app(Alerter::class)->resolve("channel.{$account['external_id']}");

            // An account belongs to one shop: whoever proves access to it in Meta takes it over.
            $connection = ChannelConnection::withoutGlobalScope(ShopScope::class)->updateOrCreate(
                ['provider' => $provider, 'external_id' => $account['external_id']],
                [
                    'shop_id' => $shop->id,
                    'connected_by' => $request->user()?->id,
                    'meta_user_id' => $account['meta_user_id'] ?? null,
                    'name' => mb_substr($account['name'], 0, 160),
                    'username' => $account['username'],
                    'access_token' => $account['access_token'],
                    'token_expires_at' => $account['token_expires_at'],
                    'status' => ChannelConnection::STATUS_ACTIVE,
                    'last_error' => null,
                    'is_demo' => false,
                    // WhatsApp: the business account, and the PIN when the number was registered just now.
                    ...array_intersect_key($account, array_flip(['business_account_id', 'registration_pin'])),
                ],
            );

            // The posts kept while another shop had the account belong to that shop: this one reads them afresh.
            AccountPost::withoutGlobalScope(ShopScope::class)->where('channel_connection_id', $connection->id)->where('shop_id', '!=', $shop->id)->delete();
        }

        // Nothing is read from the account here: the owner connects what they want first, then presses the fetch button.
        Inertia::flash('success', trans_choice('{1} Connected. New messages will appear in Chats.|[2,*] :count accounts connected. New messages will appear in Chats.', count($accounts), ['count' => count($accounts)]));

        return redirect()->to($returnUrl);
    }

    /**
     * Stops importing. Chats already imported stay; they just can no longer be answered from here.
     */
    public function destroy(ChannelConnection $connection): RedirectResponse
    {
        Gate::authorize('update', $this->currentShop->get());

        $connection->delete();
        Inertia::flash('success', __(':name disconnected.', ['name' => $connection->name]));

        return back();
    }

    /**
     * The Shopify store card: whether connecting is set up, and the connected store with its last import.
     *
     * @return array{configured: bool, store: array<string, mixed>|null}
     */
    private function shopifyProps(): array
    {
        $store = ShopifyStore::query()->first();

        return [
            'configured' => $this->shopify->isConfigured(),
            'store' => $store === null ? null : [
                'name' => $store->name,
                'domain' => $store->domain,
                'status' => $store->status,
                'lastError' => $store->last_error,
                'needsReconnectForOrders' => ! $store->canReadOrders() || ! $store->canWriteOrders(),
                'currencyMismatch' => $store->currencyMismatch() ? ['shopify' => strtoupper((string) $store->currency), 'shop' => $this->currentShop->get()->currency()->value] : null,
                'importedAt' => $store->imported_at === null ? null : ShopTime::local($store->imported_at)->locale(app()->getLocale())->translatedFormat('j F Y, H:i'),
                'summary' => $store->import_summary,
                'progress' => ['done' => $store->import_done, 'total' => $store->import_total],
                'productsCount' => Product::query()->whereNotNull('shopify_id')->count(),
                'checkedAt' => $store->polled_at?->locale(app()->getLocale())->diffForHumans(),
                'unsyncedCount' => Product::query()->whereNull('shopify_id')->where('is_active', true)->count(),
            ],
        ];
    }

    private function redirectUri(ChannelProvider $provider): string
    {
        return route('settings.channels.callback', $provider);
    }
}
