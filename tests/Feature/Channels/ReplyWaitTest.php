<?php

use App\Jobs\ProcessMetaWebhook;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Services\Assistant\AssistantDecision;
use App\Services\Assistant\ChatAssistant;
use App\Services\Channels\WebhookHealth;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/*
| One thought in several messages: the assistant answers once, after the buyer has been quiet for a few seconds.
*/

beforeEach(function () {
    Notification::fake();
    Http::fake(['*' => Http::response(['message_id' => 'sent-'.fake()->uuid(), 'name' => 'Ana'])]);
    config(['queue.default' => 'database', 'businessos.assistant.reply_delay' => 5, 'businessos.assistant.reply_delay_max' => 25]);
    $this->freezeSecond();
});

/**
 * @return array{0: Shop, 1: ChannelConnection, 2: object}
 */
function shopThatWaits(bool $webhooksWork = true): array
{
    [, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true]]);
    $connection = ChannelConnection::factory()->create(['shop_id' => $shop->id]);
    $assistant = new class implements ChatAssistant
    {
        /** @var list<list<string>> */
        public array $read = [];

        public function decide(ChatConversation $conversation): AssistantDecision
        {
            $this->read[] = array_column(array_filter($conversation->currentMessages(), fn (array $message): bool => ! $message['fromShop']), 'text');

            return AssistantDecision::answer('Hello!');
        }
    };
    app()->instance(ChatAssistant::class, $assistant);

    if (! $webhooksWork) {
        app()->instance(WebhookHealth::class, new class extends WebhookHealth
        {
            public function delivers(ChannelConnection $connection): bool
            {
                return false;
            }
        });
    }

    return [$shop, $connection, $assistant];
}

function buyerSays(ChannelConnection $connection, string $text): void
{
    ProcessMetaWebhook::dispatchSync(['object' => 'instagram', 'entry' => [['id' => $connection->external_id, 'messaging' => [[
        'sender' => ['id' => 'buyer-1'], 'recipient' => ['id' => $connection->external_id], 'timestamp' => now()->getTimestampMs(),
        'message' => ['mid' => 'm_'.fake()->uuid(), 'text' => $text],
    ]]]]]);
}

/**
 * Seconds go by with a queue worker running.
 */
function secondsPass(int $seconds): void
{
    foreach (range(1, $seconds) as $second) {
        test()->travel(1)->seconds();
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--tries' => 1, '--sleep' => 0]);
    }
}

it('answers three messages in a row once, five seconds after the last one', function () {
    [, $connection, $assistant] = shopThatWaits();

    buyerSays($connection, 'xval');
    secondsPass(4);
    buyerSays($connection, 'tu aris');
    secondsPass(4);
    buyerSays($connection, 'adgilebi?');
    secondsPass(4);
    expect($assistant->read)->toBe([]);

    secondsPass(1);
    expect($assistant->read)->toBe([['xval', 'tu aris', 'adgilebi?']]);

    secondsPass(10);
    expect($assistant->read)->toHaveCount(1);
});

it('answers someone who never stops writing after 25 more seconds', function () {
    [, $connection, $assistant] = shopThatWaits();

    foreach (range(1, 11) as $number) {
        buyerSays($connection, "message {$number}");
        secondsPass(3);
    }

    expect($assistant->read)->toHaveCount(1);
});

it('waits for an inbox check after the quiet seconds when Meta does not deliver messages by itself', function () {
    [, $connection, $assistant] = shopThatWaits(webhooksWork: false);

    buyerSays($connection, 'xval');
    $connection->forceFill(['messages_checked_at' => now()])->saveQuietly();
    secondsPass(8);
    expect($assistant->read)->toBe([]);

    $connection->forceFill(['messages_checked_at' => now()])->saveQuietly();
    secondsPass(2);
    expect($assistant->read)->toBe([['xval']]);
});

it('answers in the end when the inbox checks stopped', function () {
    [, $connection, $assistant] = shopThatWaits(webhooksWork: false);

    buyerSays($connection, 'xval');
    secondsPass(32);

    expect($assistant->read)->toHaveCount(1);
});
