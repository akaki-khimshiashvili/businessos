<?php

use App\Jobs\ProcessMetaWebhook;
use Illuminate\Support\Facades\Queue;

/*
| Meta's webhook endpoint: the setup handshake, and only signed deliveries are accepted.
*/

beforeEach(function () {
    config([
        'services.meta.webhook_verify_token' => 'verify-me',
        'services.meta.app_secret' => 'fb-secret',
        'services.meta.instagram_app_secret' => 'ig-secret',
    ]);
});

it('answers Meta’s setup handshake only with the right verify token', function () {
    $this->get('/webhooks/meta?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=1158201444')
        ->assertOk()
        ->assertSeeText('1158201444');

    $this->get('/webhooks/meta?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1158201444')->assertForbidden();
});

it('queues signed deliveries and answers at once', function (string $object, string $secret) {
    Queue::fake();
    $body = json_encode(['object' => $object, 'entry' => []]);

    $this->call('POST', '/webhooks/meta', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
    ], content: $body)->assertOk();

    Queue::assertPushed(ProcessMetaWebhook::class);
})->with([
    'instagram (signed with the Instagram app secret)' => ['instagram', 'ig-secret'],
    'messenger (signed with the Meta app secret)' => ['page', 'fb-secret'],
]);

it('rejects deliveries that are not signed by Meta', function (?string $signature) {
    Queue::fake();
    $body = json_encode(['object' => 'instagram', 'entry' => []]);

    $this->call('POST', '/webhooks/meta', server: array_filter([
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $signature,
    ]), content: $body)->assertForbidden();

    Queue::assertNothingPushed();
})->with([
    'no signature' => [null],
    'wrong secret' => ['sha256='.hash_hmac('sha256', '{"object":"instagram","entry":[]}', 'someone-else')],
    'Messenger secret on an Instagram delivery' => ['sha256='.hash_hmac('sha256', '{"object":"instagram","entry":[]}', 'fb-secret')],
]);

it('acknowledges webhooks it does not use without queueing them', function () {
    Queue::fake();

    $this->postJson('/webhooks/meta', ['object' => 'whatsapp_business_account', 'entry' => []])->assertOk();

    Queue::assertNothingPushed();
});
