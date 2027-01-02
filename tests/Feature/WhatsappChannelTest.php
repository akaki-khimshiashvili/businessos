<?php

use App\Enums\ChannelProvider;
use App\Enums\ChatStatus;
use App\Enums\OrderChannel;
use App\Jobs\AnswerChatAutomatically;
use App\Jobs\ProcessMetaWebhook;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
| WhatsApp Business numbers: connected with Embedded Signup, messages in by webhook, free replies within 24 hours only.
*/

/**
 * A WhatsApp Cloud API webhook as Meta sends it.
 *
 * @param  array<string, mixed>  $message  The message's own fields (type, text, image…)
 * @return array<string, mixed>
 */
function whatsappDelivery(ChannelConnection $connection, string $from, array $message, string $name = 'Nino Beridze'): array
{
    return [
        'object' => 'whatsapp_business_account',
        'entry' => [[
            'id' => $connection->business_account_id,
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'messaging_product' => 'whatsapp',
                    'metadata' => ['display_phone_number' => '995322000000', 'phone_number_id' => $connection->external_id],
                    'contacts' => [['profile' => ['name' => $name], 'wa_id' => $from]],
                    'messages' => [['from' => $from, 'id' => 'wamid.'.fake()->uuid(), 'timestamp' => (string) now()->getTimestamp(), ...$message]],
                ],
            ]],
        ]],
    ];
}

function whatsappShop(): array
{
    [$owner, $shop] = ownerWithShop();
    $connection = ChannelConnection::factory()->whatsapp()->create(['shop_id' => $shop->id]);

    return [$owner, $shop, $connection];
}

beforeEach(function () {
    Notification::fake();
    config([
        'services.meta.app_id' => 'fb-app',
        'services.meta.app_secret' => 'fb-secret',
        'services.meta.whatsapp_config_id' => 'wa-config',
    ]);
});

it('turns a WhatsApp message into a chat with the buyer’s name and phone number', function () {
    [, $shop, $connection] = whatsappShop();
    Http::fake();

    ProcessMetaWebhook::dispatchSync(whatsappDelivery($connection, '995599123456', ['type' => 'text', 'text' => ['body' => 'გამარჯობა, ეს კაბა 38 ზომაში გაქვთ?']]));

    $chat = inShop($shop, fn () => ChatConversation::sole());

    expect($chat)
        ->channel->toBe(OrderChannel::Whatsapp)
        ->status->toBe(ChatStatus::Open)
        ->buyer_name->toBe('Nino Beridze')
        ->external_thread_id->toBe('995599123456')
        ->and($chat->extracted['phone'])->toBe('+995599123456')
        ->and(inShop($shop, fn () => $chat->customer?->phone))->toBe('+995599123456');

    // Nothing is asked of Meta for a text message: the name comes with it.
    Http::assertNothingSent();
});

it('ignores delivery and read receipts', function () {
    [, $shop, $connection] = whatsappShop();
    $payload = whatsappDelivery($connection, '995599123456', ['type' => 'text', 'text' => ['body' => 'x']]);
    $payload['entry'][0]['changes'][0]['value'] = [
        'metadata' => ['phone_number_id' => $connection->external_id],
        'statuses' => [['id' => 'wamid.1', 'status' => 'read', 'recipient_id' => '995599123456']],
    ];

    ProcessMetaWebhook::dispatchSync($payload);

    expect(inShop($shop, fn () => ChatConversation::count()))->toBe(0);
});

it('keeps a photo the buyer sends, downloaded with the account’s token', function () {
    [, $shop, $connection] = whatsappShop();
    Storage::fake();
    Http::fake([
        'graph.facebook.com/*/media-77' => Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=77', 'mime_type' => 'image/jpeg', 'file_size' => 4]),
        'lookaside.fbsbx.com/*' => Http::response('jpeg', 200, ['Content-Type' => 'image/jpeg']),
    ]);

    ProcessMetaWebhook::dispatchSync(whatsappDelivery($connection, '995599123456', ['type' => 'image', 'image' => ['id' => 'media-77', 'mime_type' => 'image/jpeg', 'caption' => 'ეს მინდა']]));

    $message = inShop($shop, fn () => ChatConversation::sole()->messages[0]);

    expect($message['text'])->toBe('ეს მინდა')
        ->and($message['media'][0]['type'])->toBe('image')
        ->and($message['media'][0]['path'])->not->toBeNull();

    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://lookaside.fbsbx.com/') && $request->hasHeader('Authorization', 'Bearer '.$connection->access_token));
});

it('sends a reply within 24 hours as a free WhatsApp text message', function () {
    [$owner, $shop, $connection] = whatsappShop();
    Http::fake(['graph.facebook.com/*/messages' => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.reply-1']]])]);

    ProcessMetaWebhook::dispatchSync(whatsappDelivery($connection, '995599123456', ['type' => 'text', 'text' => ['body' => 'ფასი?']]));
    $chat = inShop($shop, fn () => ChatConversation::sole());

    $this->actingAs($owner)->post(route('inbox.reply', $chat), ['text' => '89 ლარი'])->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $request) => $request->url() === "https://graph.facebook.com/v23.0/{$connection->external_id}/messages"
        && $request['messaging_product'] === 'whatsapp'
        && $request['to'] === '995599123456'
        && $request['type'] === 'text'
        && $request['text']['body'] === '89 ლარი'
        && ! isset($request['template']));

    expect(inShop($shop, fn () => collect(ChatConversation::sole()->messages)->last()['mid']))->toBe('wamid.reply-1');
});

it('never sends after 24 hours, when WhatsApp would charge for a template message', function () {
    [$owner, $shop, $connection] = whatsappShop();
    Http::fake();

    $chat = inShop($shop, fn () => ChatConversation::factory()->create([
        'shop_id' => $shop->id,
        'channel_connection_id' => $connection->id,
        'channel' => OrderChannel::Whatsapp,
        'external_thread_id' => '995599123456',
        'last_buyer_message_at' => now()->subHours(25),
        'ad_started_at' => now()->subHours(25),
    ]));

    // Messenger and Instagram allow a person 7 days; WhatsApp does not, even from an ad.
    expect(inShop($shop, fn () => $chat->canReplyInApp(byPerson: true)))->toBeFalse();

    $this->actingAs($owner)->post(route('inbox.reply', $chat), ['text' => 'გამარჯობა'])->assertSessionHasErrors('text');
    Http::assertNothingSent();
});

it('sends the owner to Meta’s WhatsApp Embedded Signup', function () {
    [$owner] = ownerWithShop();

    $location = $this->actingAs($owner)->post('/settings/channels/whatsapp/connect', [], ['X-Inertia' => 'true'])->headers->get('X-Inertia-Location');

    expect($location)->toStartWith('https://www.facebook.com/')->toContain('config_id=wa-config')->not->toContain('scope=')
        // A number in the WhatsApp Business app may be connected and stays on the phone.
        ->and(urldecode($location))->toContain('"featureType":"whatsapp_business_app_onboarding"');
});

it('connects the shared WhatsApp number: subscribes its business account and registers it for the Cloud API', function () {
    [$owner, $shop] = ownerWithShop();
    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'business-token']),
        'graph.facebook.com/*/debug_token*' => Http::response(['data' => ['granular_scopes' => [
            ['scope' => 'whatsapp_business_management', 'target_ids' => ['2001']],
            ['scope' => 'whatsapp_business_messaging', 'target_ids' => ['2001']],
        ]]]),
        'graph.facebook.com/*/me?*' => Http::response(['id' => '9001']),
        'graph.facebook.com/*/2001/subscribed_apps' => Http::response(['success' => true]),
        'graph.facebook.com/*/2001/phone_numbers*' => Http::response(['data' => [
            ['id' => '1001', 'display_phone_number' => '+995 32 200 00 00', 'verified_name' => 'ნინოს ბუტიკი', 'platform_type' => 'NOT_APPLICABLE'],
        ]]),
        'graph.facebook.com/*/1001/register' => Http::response(['success' => true]),
    ]);

    $this->actingAs($owner)->withSession(['channels.oauth_state' => ['state' => 'abc', 'provider' => 'whatsapp', 'shop' => $shop->id]])
        ->get('/settings/channels/whatsapp/callback?code=the-code&state=abc')
        ->assertRedirect('/settings/channels');

    $connection = inShop($shop, fn () => ChannelConnection::sole());

    expect($connection)
        ->provider->toBe(ChannelProvider::Whatsapp)
        ->external_id->toBe('1001')
        ->business_account_id->toBe('2001')
        ->name->toBe('ნინოს ბუტიკი')
        ->username->toBe('+995 32 200 00 00')
        ->access_token->toBe('business-token')
        ->registration_pin->toMatch('/^\d{6}$/');

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/1001/register') && $request['pin'] === $connection->registration_pin);
});

it('keeps WhatsApp out of posting and of importing old chats, which it does not have', function () {
    [$owner, , $connection] = whatsappShop();
    Http::fake();

    $this->actingAs($owner)->getJson(route('inbox.import.index'))->assertOk()->assertJsonPath('chats', [])->assertJsonPath('hasConnections', false);
    $this->actingAs($owner)->post(route('inbox.import.store'), ['connection_id' => $connection->id, 'conversation_id' => 'x'])->assertNotFound();

    Http::assertNothingSent();
});

it('connects a number that stays in the WhatsApp Business app, without registering it again', function (int $syncStatus) {
    [$owner, $shop] = ownerWithShop();
    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'business-token']),
        'graph.facebook.com/*/debug_token*' => Http::response(['data' => ['granular_scopes' => [['scope' => 'whatsapp_business_management', 'target_ids' => ['2001']]]]]),
        'graph.facebook.com/*/me?*' => Http::response(['id' => '9001']),
        'graph.facebook.com/*/2001/subscribed_apps' => Http::response(['success' => true]),
        'graph.facebook.com/*/2001/phone_numbers*' => Http::response(['data' => [
            ['id' => '1001', 'display_phone_number' => '+995 599 00 00 00', 'verified_name' => 'Nino', 'platform_type' => 'NOT_APPLICABLE', 'is_on_biz_app' => true],
        ]]),
        'graph.facebook.com/*/1001/smb_app_data' => Http::response(['messaging_product' => 'whatsapp'], $syncStatus),
    ]);

    $this->actingAs($owner)->withSession(['channels.oauth_state' => ['state' => 'abc', 'provider' => 'whatsapp', 'shop' => $shop->id]])
        ->get('/settings/channels/whatsapp/callback?code=the-code&state=abc')
        ->assertRedirect('/settings/channels');

    expect(inShop($shop, fn () => ChannelConnection::sole()))->external_id->toBe('1001')->status->toBe('active')->registration_pin->toBeNull();
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/register'));

    foreach (['smb_app_state_sync', 'history'] as $type) {
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/1001/smb_app_data') && $request['sync_type'] === $type);
    }
})->with(['accepted' => 200, 'asked before' => 400]);

it('shows what the owner writes on the phone, and leaves that chat to them', function () {
    [, $shop, $connection] = whatsappShop();
    $shop->update(['settings' => [...($shop->settings ?? []), 'ai_replies' => true]]);
    Http::fake();
    Queue::fake([AnswerChatAutomatically::class]);
    ProcessMetaWebhook::dispatchSync(whatsappDelivery($connection, '995599123456', ['type' => 'text', 'text' => ['body' => 'ფასი?']]));

    ProcessMetaWebhook::dispatchSync(['object' => 'whatsapp_business_account', 'entry' => [['id' => $connection->business_account_id, 'changes' => [['field' => 'smb_message_echoes', 'value' => [
        'metadata' => ['phone_number_id' => $connection->external_id],
        'message_echoes' => [['from' => '995599000000', 'to' => '995599123456', 'id' => 'wamid.phone', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => '89 ლარი']]],
    ]]]]]]);

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect(collect($chat->messages)->last())->toMatchArray(['text' => '89 ლარი', 'fromShop' => true])
        ->and($chat->handler)->toBe(ChatConversation::HANDLER_PERSON);
});

it('tells the owner when WhatsApp was disconnected on the phone', function () {
    [, , $connection] = whatsappShop();
    $connection->update(['business_account_id' => '2001']);
    [, , $other] = whatsappShop();
    $other->update(['business_account_id' => '3001']);
    $update = fn (string $event): array => ['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'account_update', 'value' => [
        'event' => $event, 'waba_info' => ['waba_id' => '2001'], 'disconnection_info' => ['reason' => 'PRIMARY_INACTIVITY', 'initiated_by' => 'SYSTEM'],
    ]]]]]];

    ProcessMetaWebhook::dispatchSync($update('PARTNER_ADDED'));
    expect($connection->fresh()->status)->toBe('active');

    ProcessMetaWebhook::dispatchSync($update('PARTNER_REMOVED'));
    expect($connection->fresh())->status->toBe('error')->last_error->toBe(ChannelConnection::DISCONNECTED_ON_PHONE)
        ->and($other->fresh()->status)->toBe('active');
});
