<?php

use App\Enums\ChannelProvider;
use App\Enums\ChatStatus;
use App\Jobs\ProcessMetaWebhook;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Connecting accounts with Meta's login, and answering imported chats from the app.
*/

beforeEach(function () {
    Notification::fake();
    config([
        'services.meta.app_id' => 'fb-app',
        'services.meta.app_secret' => 'fb-secret',
        'services.meta.instagram_config_id' => 'ig-config',
    ]);
});

it('sends the owner to Meta’s login with the Instagram login configuration', function () {
    [$owner] = ownerWithShop();

    $response = $this->actingAs($owner)->post('/settings/channels/instagram/connect', [], ['X-Inertia' => 'true']);

    $response->assertStatus(409);
    expect($response->headers->get('X-Inertia-Location'))
        ->toStartWith('https://www.facebook.com/')
        ->toContain('/dialog/oauth?')
        ->toContain('client_id=fb-app')
        ->toContain('config_id=ig-config')
        ->not->toContain('scope=');
});

it('connects the shared Instagram account when the owner comes back from Meta, and keeps the token encrypted', function () {
    [$owner, $shop] = ownerWithShop();
    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'system-user-token', 'token_type' => 'bearer']),
        'graph.facebook.com/*/me/assigned_instagram_accounts*' => Http::response(['data' => [['id' => '17841400000001', 'username' => 'ninos.boutique']]]),
        'graph.facebook.com/*/17841400000001/subscribed_apps' => Http::response(['success' => true]),
        // Who connected it: Meta's deauthorize and data deletion callbacks name this id.
        'graph.facebook.com/*/me?*' => Http::response(['id' => '9001']),
    ]);

    $this->actingAs($owner)->withSession(['channels.oauth_state' => ['state' => 'abc', 'provider' => 'instagram', 'shop' => $shop->id]])
        ->get('/settings/channels/instagram/callback?code=the-code&state=abc')
        ->assertRedirect('/settings/channels');

    $connection = inShop($shop, fn () => ChannelConnection::sole());

    expect($connection)
        ->provider->toBe(ChannelProvider::Instagram)
        ->external_id->toBe('17841400000001')
        ->username->toBe('ninos.boutique')
        ->access_token->toBe('system-user-token')
        ->token_expires_at->toBeNull()
        ->meta_user_id->toBe('9001')
        ->and(DB::table('channel_connections')->value('access_token'))->not->toBe('system-user-token');

    Http::assertSent(fn ($request) => str_contains($request->url(), 'oauth/access_token') && $request['client_secret'] === 'fb-secret');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/17841400000001/subscribed_apps') && $request['subscribed_fields'] === 'messages,comments');
});

it('connects one Facebook Page per shop: several shared at once, or a second one, are refused', function () {
    [$owner, $shop] = ownerWithShop();
    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'user-token']),
        'graph.facebook.com/*/me?fields=id*' => Http::response(['id' => '9001']),
        'graph.facebook.com/*/me/accounts*' => Http::sequence()
            ->push(['data' => [
                ['id' => '1001', 'name' => 'ნინოს ბუტიკი', 'access_token' => 'page-token-1'],
                ['id' => '1002', 'name' => 'ნინოს აუთლეტი', 'access_token' => 'page-token-2'],
            ]])
            ->push(['data' => [['id' => '1002', 'name' => 'ნინოს აუთლეტი', 'access_token' => 'page-token-2']]]),
        'graph.facebook.com/*/subscribed_apps' => Http::response(['success' => true]),
    ]);

    $this->actingAs($owner)->withSession(['channels.oauth_state' => ['state' => 'abc', 'provider' => 'facebook', 'shop' => $shop->id]])
        ->get('/settings/channels/facebook/callback?code=c&state=abc')
        ->assertRedirect('/settings/channels');

    expect(inShop($shop, fn () => ChannelConnection::query()->count()))->toBe(0);

    // One Page connects; another Page later needs the first one disconnected.
    inShop($shop, fn () => ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id, 'external_id' => '1001']));

    $this->actingAs($owner)->withSession(['channels.oauth_state' => ['state' => 'abc', 'provider' => 'facebook', 'shop' => $shop->id]])
        ->get('/settings/channels/facebook/callback?code=c&state=abc');

    expect(inShop($shop, fn () => ChannelConnection::query()->pluck('external_id')->all()))->toBe(['1001']);
});

it('connects the Page ticked in Facebook Login for Business when Meta leaves it out of the Page list', function () {
    [$owner, $shop] = ownerWithShop();
    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'user-token']),
        'graph.facebook.com/*/me?fields=id*' => Http::response(['id' => '9001']),
        'graph.facebook.com/*/me/accounts*' => Http::response(['data' => []]),
        'graph.facebook.com/*/debug_token*' => Http::response(['data' => ['type' => 'USER', 'granular_scopes' => [
            ['scope' => 'pages_show_list', 'target_ids' => ['1003']],
            ['scope' => 'pages_messaging', 'target_ids' => ['1003']],
            ['scope' => 'public_profile'],
        ]]]),
        'graph.facebook.com/*/1003?*' => Http::response(['id' => '1003', 'name' => 'Nino Boutique', 'access_token' => 'page-token-3']),
        'graph.facebook.com/*/1003/subscribed_apps' => Http::response(['success' => true]),
    ]);

    $this->actingAs($owner)->withSession(['channels.oauth_state' => ['state' => 'abc', 'provider' => 'facebook', 'shop' => $shop->id]])
        ->get('/settings/channels/facebook/callback?code=c&state=abc')
        ->assertRedirect('/settings/channels')
        ->assertInertiaFlash('success');

    expect(inShop($shop, fn () => ChannelConnection::sole()))
        ->external_id->toBe('1003')
        ->name->toBe('Nino Boutique')
        ->access_token->toBe('page-token-3');
});

it('refuses a login it did not start', function () {
    [$owner, $shop] = ownerWithShop();
    Http::fake();

    $this->actingAs($owner)->withSession(['channels.oauth_state' => ['state' => 'abc', 'provider' => 'instagram', 'shop' => $shop->id]])
        ->get('/settings/channels/instagram/callback?code=c&state=forged')
        ->assertRedirect('/settings/channels');

    Http::assertNothingSent();
    expect(inShop($shop, fn () => ChannelConnection::count()))->toBe(0);
});

it('keeps connecting accounts to the owner', function () {
    [, $shop] = ownerWithShop();

    $this->actingAs(staffOf($shop))->get('/settings/channels')->assertForbidden();
    $this->actingAs(staffOf($shop))->post('/settings/channels/instagram/connect')->assertForbidden();
});

it('shows each account with its state', function () {
    [$owner, $shop] = ownerWithShop();
    ChannelConnection::factory()->create(['shop_id' => $shop->id, 'status' => ChannelConnection::STATUS_ERROR, 'last_error' => 'Token expired']);

    $this->actingAs($owner)->get('/settings/channels')->assertInertia(fn (Assert $page) => $page
        ->component('Settings/Channels')
        ->where('configured.instagram', true)
        ->where('connections.0.status', 'error')
        ->where('connections.0.lastError', 'Token expired')
        ->missing('connections.0.accessToken'));
});

/*
| Answering from the app.
*/

function importedChat(array $connection = [], array $chat = []): array
{
    [$owner, $shop] = ownerWithShop();
    $account = ChannelConnection::factory()->create(['shop_id' => $shop->id, ...$connection]);
    $conversation = inShop($shop, fn () => ChatConversation::factory()->create([
        'shop_id' => $shop->id,
        'channel_connection_id' => $account->id,
        'external_thread_id' => 'igsid-1',
        'last_buyer_message_at' => now()->subHour(),
        ...$chat,
    ]));

    return [$owner, $shop, $account, $conversation];
}

it('sends the reply into the buyer’s Instagram thread and does not add Meta’s echo of it twice', function () {
    [$owner, $shop, $account, $chat] = importedChat();
    Http::fake(['graph.facebook.com/*/messages' => Http::response(['recipient_id' => 'igsid-1', 'message_id' => 'm_sent'])]);

    $this->actingAs($owner)->post("/inbox/{$chat->id}/reply", ['text' => 'კი, გვაქვს!'])->assertSessionHasNoErrors();

    Http::assertSent(fn ($request) => $request['recipient'] === ['id' => 'igsid-1'] && $request['message'] === ['text' => 'კი, გვაქვს!']
        && $request->hasHeader('Authorization', 'Bearer '.$account->access_token));

    // Meta echoes the sent message back through the webhook.
    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $account->external_id, 'messaging' => [[
            'sender' => ['id' => $account->external_id], 'recipient' => ['id' => 'igsid-1'], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => 'm_sent', 'text' => 'კი, გვაქვს!', 'is_echo' => true],
        ]]]],
    ]);

    $messages = inShop($shop, fn () => $chat->fresh()->messages);
    expect($messages)->toHaveCount(2)
        ->and($messages[1])->toMatchArray(['fromShop' => true, 'text' => 'კი, გვაქვს!', 'mid' => 'm_sent', 'sentBy' => $owner->name]);
});

it('sends a person’s reply as a human agent message after the 24-hour window, for 7 days', function () {
    [$owner, , , $chat] = importedChat(chat: ['last_buyer_message_at' => now()->subHours(25)]);
    Http::fake(['graph.facebook.com/*/messages' => Http::response(['recipient_id' => 'igsid-1', 'message_id' => 'm_late'])]);

    $this->actingAs($owner)->get("/inbox/{$chat->id}")->assertInertia(fn (Assert $page) => $page
        ->where('conversation.reach.canSend', true)
        ->where('conversation.reach.humanAgent', true));

    $this->actingAs($owner)->post("/inbox/{$chat->id}/reply", ['text' => 'ბოდიში დაგვიანებისთვის'])->assertSessionHasNoErrors();

    Http::assertSent(fn ($request) => $request['messaging_type'] === 'MESSAGE_TAG' && $request['tag'] === 'HUMAN_AGENT');
});

it('does not send once Meta’s 7-day human agent window has closed', function () {
    [$owner, , , $chat] = importedChat(chat: ['last_buyer_message_at' => now()->subDays(8)]);
    Http::fake();

    $this->actingAs($owner)->get("/inbox/{$chat->id}")->assertInertia(fn (Assert $page) => $page
        ->where('conversation.reach.canSend', false)
        ->where('conversation.reach.windowClosed', true));

    $this->actingAs($owner)->post("/inbox/{$chat->id}/reply", ['text' => 'გამარჯობა'])->assertSessionHasErrors('text');

    Http::assertNothingSent();
});

it('asks the owner to log in again when Meta says the login expired', function () {
    [$owner, $shop, $account, $chat] = importedChat();
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Error validating access token', 'code' => 190]], 400)]);

    $this->actingAs($owner)->post("/inbox/{$chat->id}/reply", ['text' => 'გამარჯობა'])->assertSessionHasErrors('text');

    expect(inShop($shop, fn () => $account->fresh()->status))->toBe(ChannelConnection::STATUS_ERROR);
});

it('answers demo chats without calling Meta', function () {
    [$owner, $shop, , $chat] = importedChat(['access_token' => null, 'is_demo' => true]);
    Http::preventStrayRequests();

    $this->actingAs($owner)->post("/inbox/{$chat->id}/reply", ['text' => 'გამარჯობა'])->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => $chat->fresh()->messages))->toHaveCount(2);
});

it('keeps imported chats when the account is disconnected', function () {
    [$owner, $shop, $account, $chat] = importedChat();

    $this->actingAs($owner)->delete("/settings/channels/{$account->id}")->assertRedirect();

    expect(inShop($shop, fn () => $chat->fresh()))
        ->not->toBeNull()
        ->channel_connection_id->toBeNull()
        ->status->toBe(ChatStatus::Open);
});

/**
 * Meta's answers when the owner comes back, one login after another, with these Instagram accounts shared.
 *
 * @param  list<array{id: string, username: string}>  ...$logins
 */
function metaSharesInstagram(array ...$logins): void
{
    $shared = Http::sequence();

    foreach ($logins as $accounts) {
        $shared->push(['data' => $accounts]);
    }

    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'system-user-token', 'token_type' => 'bearer']),
        'graph.facebook.com/*/me/assigned_instagram_accounts*' => $shared,
        'graph.facebook.com/*/subscribed_apps' => Http::response(['success' => true]),
        'graph.facebook.com/*/me?*' => Http::response(['id' => '9001']),
    ]);
}

it('connects one Instagram account per shop: a second one waits until the first is disconnected', function () {
    [$owner, $shop] = ownerWithShop();
    $back = fn () => $this->actingAs($owner)->withSession(['channels.oauth_state' => ['state' => 'abc', 'provider' => 'instagram', 'shop' => $shop->id]])
        ->get('/settings/channels/instagram/callback?code=c&state=abc');

    metaSharesInstagram(
        [['id' => '17841400000001', 'username' => 'ninos.boutique']],
        [['id' => '17841400000002', 'username' => 'other.shop']],
        [['id' => '17841400000001', 'username' => 'ninos.boutique']],
    );

    $back()->assertRedirect('/settings/channels');

    // Another account is refused while the first is connected.
    $back()->assertRedirect('/settings/channels')->assertInertiaFlash('error');
    expect(inShop($shop, fn () => ChannelConnection::query()->pluck('username')->all()))->toBe(['ninos.boutique']);

    // Logging in again with the same account renews it.
    $back()->assertRedirect('/settings/channels')->assertInertiaFlash('success');
    expect(inShop($shop, fn () => ChannelConnection::query()->count()))->toBe(1);
});

it('refuses several Instagram accounts shared at once', function () {
    [$owner, $shop] = ownerWithShop();
    metaSharesInstagram([['id' => '17841400000001', 'username' => 'ninos.boutique'], ['id' => '17841400000002', 'username' => 'other.shop']]);

    $this->actingAs($owner)->withSession(['channels.oauth_state' => ['state' => 'abc', 'provider' => 'instagram', 'shop' => $shop->id]])
        ->get('/settings/channels/instagram/callback?code=c&state=abc')
        ->assertRedirect('/settings/channels')
        ->assertInertiaFlash('error');

    expect(inShop($shop, fn () => ChannelConnection::query()->count()))->toBe(0);
});

it('sends the owner to Meta’s login for Pages with the permissions, or with the login configuration when there is one', function () {
    [$owner] = ownerWithShop();
    $location = fn () => $this->actingAs($owner)->post('/settings/channels/facebook/connect', [], ['X-Inertia' => 'true'])->headers->get('X-Inertia-Location');

    config(['services.meta.facebook_config_id' => null]);
    expect($location())->toContain('scope=pages_show_list')->not->toContain('config_id=');

    config(['services.meta.facebook_config_id' => 'fb-config']);

    expect($location())->toContain('config_id=fb-config')->not->toContain('scope=');
});

it('still connects a Page for messages when Meta refuses the comments subscription', function () {
    [$owner, $shop] = ownerWithShop();
    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'user-token', 'token_type' => 'bearer']),
        'graph.facebook.com/*/me/accounts*' => Http::response(['data' => [['id' => '555', 'name' => 'Nino Boutique', 'access_token' => 'page-token']]]),
        'graph.facebook.com/*/me?*' => Http::response(['id' => '9001']),
        'graph.facebook.com/*/555/subscribed_apps' => Http::sequence()
            ->push(['error' => ['message' => '(#200) Requires pages_read_engagement']], 403)
            ->push(['success' => true]),
    ]);

    $this->actingAs($owner)->withSession(['channels.oauth_state' => ['state' => 'abc', 'provider' => 'facebook', 'shop' => $shop->id]])
        ->get('/settings/channels/facebook/callback?code=c&state=abc')
        ->assertRedirect('/settings/channels')
        ->assertInertiaFlash('success');

    expect(inShop($shop, fn () => ChannelConnection::sole()->name))->toBe('Nino Boutique');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/555/subscribed_apps') && $request['subscribed_fields'] === 'messages,message_echoes');
});
