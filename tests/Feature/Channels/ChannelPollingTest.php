<?php

use App\Enums\ChatStatus;
use App\Jobs\AnswerChatAutomatically;
use App\Jobs\PollChannelMessages;
use App\Jobs\ProcessMetaWebhook;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Services\Channels\MetaInboxPoller;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/*
| The check that catches messages Meta did not deliver by webhook: it reads the account's newest conversations.
*/

/**
 * An Instagram message id as the conversations API writes it ("new_ig_dm_item:…", base64 with Meta's Z/= escapes).
 */
function apiMessageId(string $number, bool $new = true): string
{
    $raw = ($new ? 'new_' : '').'ig_dm_item:1:IGMessageID:17841400000000000:'.$number;

    return str_replace(['Z', '='], ['ZA', 'ZD'], base64_encode($raw));
}

/**
 * @return array<string, mixed>
 */
function apiMessage(ChannelConnection $connection, string $id, string $text, string $at, bool $fromShop = false): array
{
    $shop = ['id' => $connection->external_id, 'username' => $connection->username];
    $buyer = ['id' => 'igsid-7', 'username' => 'kk.buyer'];

    return [
        'id' => $id,
        'created_time' => $at,
        'from' => $fromShop ? $shop : $buyer,
        'to' => ['data' => [$fromShop ? $buyer : $shop]],
        'message' => $text,
    ];
}

/**
 * Meta's answer to GET /{account}/conversations: one conversation with these messages (newest first, as Meta lists them).
 *
 * @param  list<array<string, mixed>>  $messages
 */
function fakeConversations(array $messages): void
{
    Http::fake(['graph.facebook.com/*/conversations*' => Http::response(['data' => [[
        'id' => 'conversation-1',
        'updated_time' => $messages[0]['created_time'] ?? now()->toIso8601String(),
        'messages' => ['data' => $messages],
    ]]])]);
}

function pollingShop(): array
{
    [$owner, $shop] = ownerWithShop();
    $connection = ChannelConnection::factory()->create(['shop_id' => $shop->id, 'created_at' => now()->subHour()]);

    return [$shop, $connection];
}

beforeEach(function () {
    Notification::fake();
});

it('imports a buyer message that Meta never delivered by webhook', function () {
    [$shop, $connection] = pollingShop();
    fakeConversations([apiMessage($connection, apiMessageId('1'), 'გამარჯობა, ეს კაბა რა ღირს?', now()->subMinute()->toIso8601String())]);

    expect(app(MetaInboxPoller::class)->poll($connection))->toBe(1);

    $chat = inShop($shop, fn () => ChatConversation::sole());

    expect($chat)
        ->status->toBe(ChatStatus::Open)
        ->external_thread_id->toBe('igsid-7')
        ->buyer_name->toBe('kk.buyer')
        ->and($chat->messages)->toHaveCount(1)
        ->and($chat->messages[0]['text'])->toBe('გამარჯობა, ეს კაბა რა ღირს?');

    expect($connection->fresh()->messages_checked_at)->not->toBeNull();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'igsid-7?'));
});

it('does not add a message twice when the webhook and the check both bring it', function () {
    [$shop, $connection] = pollingShop();
    $at = now()->subMinute();
    Http::fake(['graph.facebook.com/*/igsid-7*' => Http::response(['name' => 'K K', 'username' => 'kk.buyer'])]);

    // The webhook wrote the id one way ("ig_dm_item:…"), the conversations API writes it another ("new_ig_dm_item:…").
    ProcessMetaWebhook::dispatchSync(['object' => 'instagram', 'entry' => [[
        'id' => $connection->external_id,
        'time' => $at->getTimestampMs(),
        'messaging' => [[
            'sender' => ['id' => 'igsid-7'],
            'recipient' => ['id' => $connection->external_id],
            'timestamp' => $at->getTimestampMs(),
            'message' => ['mid' => apiMessageId('1', new: false), 'text' => 'გამარჯობა'],
        ]],
    ]]]);

    fakeConversations([
        apiMessage($connection, apiMessageId('2'), 'ზომა M გაქვთ?', now()->toIso8601String()),
        apiMessage($connection, apiMessageId('1'), 'გამარჯობა', $at->toIso8601String()),
    ]);

    $poller = app(MetaInboxPoller::class);

    expect($poller->poll($connection))->toBe(1)
        ->and($poller->poll($connection->fresh()))->toBe(0);

    expect(collect(inShop($shop, fn () => ChatConversation::sole())->messages)->pluck('text')->all())
        ->toBe(['გამარჯობა', 'ზომა M გაქვთ?']);
});

it('leaves messages from before the account was connected alone', function () {
    [$shop, $connection] = pollingShop();
    fakeConversations([apiMessage($connection, apiMessageId('1'), 'ძველი შეტყობინება', now()->subHours(3)->toIso8601String())]);

    expect(app(MetaInboxPoller::class)->poll($connection))->toBe(0)
        ->and(inShop($shop, fn () => ChatConversation::count()))->toBe(0);
});

it('keeps the shop’s own messages in the chat, oldest first', function () {
    [$shop, $connection] = pollingShop();
    fakeConversations([
        apiMessage($connection, apiMessageId('2'), 'კი, 79 ₾', now()->subSeconds(10)->toIso8601String(), fromShop: true),
        apiMessage($connection, apiMessageId('1'), 'რა ღირს?', now()->subSeconds(30)->toIso8601String()),
    ]);

    expect(app(MetaInboxPoller::class)->poll($connection))->toBe(2);

    $messages = inShop($shop, fn () => ChatConversation::sole())->messages;

    expect(collect($messages)->map(fn (array $message) => [$message['text'], $message['fromShop']])->all())
        ->toBe([['რა ღირს?', false], ['კი, 79 ₾', true]]);
});

it('lets the AI answer a message found late at once, and waits the pause for a fresh one', function (int $secondsAgo, int $expectedWait) {
    Queue::fake();
    config(['businessos.assistant.reply_delay' => 3]);
    [$shop, $connection] = pollingShop();
    $shop->update(['settings' => ['ai_replies' => true]]);
    fakeConversations([apiMessage($connection, apiMessageId('1'), 'სვიტრის შეძენა მინდა', now()->subSeconds($secondsAgo)->toIso8601String())]);

    app(MetaInboxPoller::class)->poll($connection);

    Queue::assertPushed(AnswerChatAutomatically::class, fn (AnswerChatAutomatically $job) => (int) round(now()->diffInSeconds($job->delay, true)) === $expectedWait);
})->with([
    'found 8 seconds after it was sent' => [8, 0],
    'found 1 second after it was sent' => [1, 2],
]);

it('marks the account broken when Meta says the login expired', function () {
    [, $connection] = pollingShop();
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Session has expired', 'code' => 190]], 400)]);

    expect(app(MetaInboxPoller::class)->poll($connection))->toBe(0)
        ->and($connection->fresh()->status)->toBe(ChannelConnection::STATUS_ERROR);
});

it('checks every live account itself, keeping the queue free for replies', function () {
    Queue::fake();
    [$shop, $connection] = pollingShop();
    ChannelConnection::factory()->demo()->create();
    fakeConversations([apiMessage($connection, apiMessageId('1'), 'გამარჯობა', now()->subMinute()->toIso8601String())]);

    $this->artisan('channels:poll')->assertSuccessful();

    expect(inShop($shop, fn () => ChatConversation::count()))->toBe(1);
    Queue::assertNotPushed(PollChannelMessages::class);
});

it('queues one check per live account with --queue, skipping demo and broken ones', function () {
    Queue::fake();
    [, $live] = pollingShop();
    ChannelConnection::factory()->demo()->create();
    ChannelConnection::factory()->create(['status' => ChannelConnection::STATUS_ERROR]);

    $this->artisan('channels:poll --queue')->assertSuccessful();

    Queue::assertPushed(PollChannelMessages::class, 1);
    Queue::assertPushed(PollChannelMessages::class, fn (PollChannelMessages $job) => $job->connectionId === $live->id);
});
