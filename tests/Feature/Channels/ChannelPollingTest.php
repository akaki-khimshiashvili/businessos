<?php

use App\Enums\ChatStatus;
use App\Jobs\AnswerChatAutomatically;
use App\Jobs\PollChannelMessages;
use App\Jobs\ProcessMetaWebhook;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Services\Channels\IncomingMessage;
use App\Services\Channels\MetaInboxPoller;
use App\Services\Channels\WebhookHealth;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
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
    $this->freezeSecond();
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

function webhookFrom(ChannelConnection $connection, string $number, string $text): void
{
    Http::fake(['graph.facebook.com/*/igsid-7*' => Http::response(['name' => 'K K', 'username' => 'kk.buyer'])]);

    ProcessMetaWebhook::dispatchSync(['object' => 'instagram', 'entry' => [[
        'id' => $connection->external_id,
        'time' => now()->getTimestampMs(),
        'messaging' => [[
            'sender' => ['id' => 'igsid-7'],
            'recipient' => ['id' => $connection->external_id],
            'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => apiMessageId($number, new: false), 'text' => $text],
        ]],
    ]]]);
}

it('checks a quiet account once a minute, and one whose webhooks arrive every five minutes', function () {
    [, $connection] = pollingShop();
    $health = app(WebhookHealth::class);

    expect($health->isDueForPolling($connection))->toBeTrue();
    $health->polled($connection);
    $this->travel(WebhookHealth::UNPROVEN_SECONDS - 1)->seconds();
    expect($health->isDueForPolling($connection))->toBeFalse();
    $this->travel(1)->seconds();
    expect($health->isDueForPolling($connection))->toBeTrue();

    webhookFrom($connection, '1', 'გამარჯობა');
    $health->polled($connection);
    $this->travel(WebhookHealth::SAFETY_NET_SECONDS - 1)->seconds();
    expect($health->isDueForPolling($connection))->toBeFalse();
    $this->travel(1)->seconds();
    expect($health->isDueForPolling($connection))->toBeTrue();
});

it('leaves an account with working webhooks out of the run between safety checks', function () {
    Queue::fake();
    [, $connection] = pollingShop();
    app(WebhookHealth::class)->polled($connection);
    app(WebhookHealth::class)->received(new IncomingMessage($connection->provider, $connection->external_id, 'igsid-7', 'mid-1', 'hi', false, now()));

    $this->artisan('channels:poll --queue')->assertSuccessful();

    Queue::assertNotPushed(PollChannelMessages::class);
});

it('checks often for a few minutes when the safety net finds a message the webhooks missed, then once a minute', function () {
    [, $connection] = pollingShop();
    webhookFrom($connection, '1', 'გამარჯობა');
    fakeConversations([apiMessage($connection, apiMessageId('2'), 'ალო?', now()->subSeconds(45)->toIso8601String())]);

    $health = app(WebhookHealth::class);
    expect(app(MetaInboxPoller::class)->poll($connection))->toBe(1)
        ->and($health->isDueForPolling($connection))->toBeFalse();

    $this->travel(WebhookHealth::MISSED_SECONDS)->seconds();
    expect($health->isDueForPolling($connection))->toBeTrue();

    $this->travel(6)->minutes();
    $health->polled($connection);
    $this->travel(WebhookHealth::MISSED_SECONDS)->seconds();
    expect($health->isDueForPolling($connection))->toBeFalse();
});

it('does not take comments, the shop’s own echoes or late retries as proof that webhooks work', function (bool $fromShop, ?string $commentId, int $minutesAgo) {
    [, $connection] = pollingShop();
    $health = app(WebhookHealth::class);
    $health->polled($connection);

    $health->received(new IncomingMessage($connection->provider, $connection->external_id, 'igsid-7', 'mid-1', 'hi', $fromShop, now()->subMinutes($minutesAgo), commentId: $commentId));
    $this->travel(WebhookHealth::UNPROVEN_SECONDS)->seconds();

    expect($health->isDueForPolling($connection))->toBeTrue();
})->with([
    'echo' => [true, null, 0],
    'comment' => [false, 'comment-1', 0],
    'late retry' => [false, null, 30],
]);

it('lets the same person write to the shop that took the account over, and leaves the old chat with the first shop', function () {
    [$first, $connection] = pollingShop();
    fakeConversations([apiMessage($connection, apiMessageId('1'), 'გამარჯობა', now()->subMinute()->toIso8601String())]);
    app(MetaInboxPoller::class)->poll($connection);

    [, $second] = ownerWithShop();
    $connection->update(['shop_id' => $second->id]);
    Http::clearResolvedInstances();
    Http::swap(new Factory);
    fakeConversations([apiMessage($connection, apiMessageId('2'), 'ახალი კითხვა', now()->toIso8601String())]);

    expect(app(MetaInboxPoller::class)->poll($connection->fresh()))->toBe(1)
        ->and(inShop($second, fn () => ChatConversation::sole())->messages[0]['text'])->toBe('ახალი კითხვა');

    $old = inShop($first, fn () => ChatConversation::sole());
    expect($old->channel_connection_id)->toBeNull()
        ->and($old->messages[0]['text'])->toBe('გამარჯობა')
        ->and($old->canReplyInApp(byPerson: true))->toBeFalse();
});

it('imports everyone else when one chat cannot be saved, and tries that one again', function () {
    Exceptions::fake();
    [$shop, $connection] = pollingShop();
    $at = now()->toIso8601String();
    $broken = apiMessage($connection, apiMessageId('1'), 'პირველი', $at);
    $fine = [...apiMessage($connection, apiMessageId('2'), 'მეორე', $at), 'from' => ['id' => 'igsid-8', 'username' => 'other.buyer']];
    Http::fake(['graph.facebook.com/*/conversations*' => Http::response(['data' => array_map(fn (array $message): array => [
        'id' => $message['id'], 'updated_time' => $at, 'messages' => ['data' => [$message]],
    ], [$broken, $fine])])]);
    $fails = true;
    ChatConversation::creating(function (ChatConversation $chat) use (&$fails): void {
        throw_if($fails && $chat->external_thread_id === 'igsid-7', new RuntimeException('Cannot save'));
    });

    expect(app(MetaInboxPoller::class)->poll($connection))->toBe(1)
        ->and($connection->fresh()->messages_checked_at)->toBeNull();
    Exceptions::assertReported(RuntimeException::class);

    $fails = false;
    expect(app(MetaInboxPoller::class)->poll($connection->fresh()))->toBe(1)
        ->and(inShop($shop, fn () => ChatConversation::count()))->toBe(2);
});

it('leaves an account alone for as long as Meta says after too many calls, within limits', function (?int $minutes, int $waits) {
    [, $connection] = pollingShop();
    $usage = $minutes === null ? [] : ['X-Business-Use-Case-Usage' => json_encode([$connection->external_id => [['type' => 'instagram', 'call_count' => 37, 'total_cputime' => 201, 'estimated_time_to_regain_access' => $minutes]]])];
    Http::fake(['graph.facebook.com/*/conversations*' => Http::sequence()
        ->push(['error' => ['message' => '(#80002) There have been too many calls to this Instagram account.', 'code' => 80002]], 400, $usage)
        ->whenEmpty(Http::response(['data' => []]))]);

    $this->artisan('channels:poll')->assertSuccessful();
    $this->travel($waits - 1)->minutes();
    $this->artisan('channels:poll')->assertSuccessful();
    Http::assertSentCount(1);
    expect($connection->fresh()->isActive())->toBeTrue();

    $this->travel(2)->minutes();
    $this->artisan('channels:poll')->assertSuccessful();
    Http::assertSentCount(2);
})->with([
    'not said' => [null, 30],
    'a few minutes' => [3, 30],
    'two hours' => [120, 120],
    'most of a day' => [801, 360],
]);

it('does not ask an account more often when Meta keeps failing for another reason', function () {
    pollingShop();
    Http::fake(['graph.facebook.com/*/conversations*' => Http::response(['error' => ['message' => 'Please try again later', 'code' => 2]], 500)]);

    $this->artisan('channels:poll')->assertSuccessful();
    $this->travel(WebhookHealth::UNPROVEN_SECONDS - 5)->seconds();
    $this->artisan('channels:poll')->assertSuccessful();
    Http::assertSentCount(1);

    $this->travel(5)->seconds();
    $this->artisan('channels:poll')->assertSuccessful();
    Http::assertSentCount(2);
});

it('checks 200 shops’ accounts within their limits, and one blocked or unreachable account holds back nobody', function () {
    $connections = collect(range(1, 200))->map(function (int $number): ChannelConnection {
        [, $shop] = ownerWithShop();

        return ChannelConnection::factory()->create(['shop_id' => $shop->id, 'external_id' => "account-{$number}", 'created_at' => now()->subHour()]);
    });
    $asked = [];
    Http::fake(function (Request $request) use (&$asked, $connections) {
        $account = str($request->url())->after('graph.facebook.com/')->after('/')->before('/')->toString();
        $asked[$account] = ($asked[$account] ?? 0) + 1;
        $connection = $connections->firstWhere('external_id', $account);

        // Each shop's own access is used for its own account.
        expect($request->hasHeader('Authorization', 'Bearer '.$connection->access_token))->toBeTrue();

        return match ($account) {
            'account-7' => Http::response(['error' => ['message' => '(#80002) There have been too many calls.', 'code' => 80002]], 400),
            'account-8' => Http::failedConnection(),
            default => Http::response(['data' => [['id' => 't', 'updated_time' => now()->toIso8601String(), 'messages' => ['data' => [
                apiMessage($connection, "mid-{$account}", "hello {$account}", now()->subSeconds(30)->toIso8601String()),
            ]]]]]),
        };
    });

    $this->artisan('channels:poll')->assertSuccessful();

    expect($asked)->toHaveCount(200)->and(array_sum($asked))->toBe(200);
    $connections->each(function (ChannelConnection $connection): void {
        $texts = ChatConversation::withoutGlobalScopes()->where('shop_id', $connection->shop_id)->get()->flatMap(fn (ChatConversation $chat): array => array_column($chat->messages, 'text'))->all();
        expect($texts)->toBe(in_array($connection->external_id, ['account-7', 'account-8'], true) ? [] : ["hello {$connection->external_id}"]);
    });
});

it('asks a quiet account no more than once a minute over an hour of runs every five seconds', function () {
    pollingShop();
    Http::fake(['graph.facebook.com/*/conversations*' => Http::response(['data' => []])]);

    foreach (range(1, 720) as $run) {
        $this->artisan('channels:poll');
        $this->travel(5)->seconds();
    }

    Http::assertSentCount(60);
});
