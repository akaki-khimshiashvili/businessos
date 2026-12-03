<?php

use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Jobs\AnswerChatAutomatically;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Notifications\NewChatNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/*
| "Import a chat": a person picks a conversation from a connected account and it comes in with its messages, read once.
*/

/**
 * @return array<string, mixed>
 */
function importMessage(ChannelConnection $connection, string $id, string $text, string $at, bool $fromShop = false): array
{
    $shop = ['id' => $connection->external_id, 'username' => $connection->username];
    $buyer = ['id' => 'igsid-42', 'username' => 'nini.buyer'];

    return ['id' => $id, 'created_time' => $at, 'from' => $fromShop ? $shop : $buyer, 'to' => ['data' => [$fromShop ? $buyer : $shop]], 'message' => $text];
}

function importShop(): array
{
    [$owner, $shop] = ownerWithShop();
    $connection = ChannelConnection::factory()->create(['shop_id' => $shop->id]);

    return [$owner, $shop, $connection];
}

beforeEach(function () {
    Notification::fake();
    Queue::fake();
});

it('lists the latest conversations of the connected accounts', function () {
    [$owner, $shop, $connection] = importShop();

    Http::fake(['graph.facebook.com/*/conversations*' => Http::response(['data' => [[
        'id' => 'conv-1',
        'updated_time' => now()->subHour()->toIso8601String(),
        'participants' => ['data' => [['id' => $connection->external_id, 'username' => $connection->username], ['id' => 'igsid-42', 'username' => 'nini.buyer']]],
        'messages' => ['data' => [importMessage($connection, 'm-2', 'ზომა 38 გაქვთ?', now()->subHour()->toIso8601String())]],
    ]]])]);

    $this->actingAs($owner)
        ->getJson(route('inbox.import.index'))
        ->assertOk()
        ->assertJsonPath('chats.0.conversationId', 'conv-1')
        ->assertJsonPath('chats.0.name', 'nini.buyer')
        ->assertJsonPath('chats.0.preview', 'ზომა 38 გაქვთ?')
        ->assertJsonPath('chats.0.chatId', null)
        ->assertJsonPath('failed', []);
});

it('imports the picked conversation, reads it and leaves it for the team without answering', function () {
    [$owner, $shop, $connection] = importShop();
    $shop->forceFill(['settings' => [...($shop->settings ?? []), 'ai_replies' => true]])->save();

    Http::fake(['graph.facebook.com/*/conv-1*' => Http::response(['messages' => ['data' => [
        importMessage($connection, 'm-3', 'ჩემი ნომერია 599 12 34 56', now()->subMinutes(10)->toIso8601String()),
        importMessage($connection, 'm-2', 'გამარჯობა! კი, გვაქვს.', now()->subMinutes(20)->toIso8601String(), fromShop: true),
        importMessage($connection, 'm-1', 'გამარჯობა, ამ კაბას ვიყიდი', now()->subMinutes(30)->toIso8601String()),
    ]]])]);

    $this->actingAs($owner)
        ->post(route('inbox.import.store'), ['connection_id' => $connection->id, 'conversation_id' => 'conv-1'])
        ->assertRedirect();

    $chat = inShop($shop, fn () => ChatConversation::sole());

    expect($chat)
        ->status->toBe(ChatStatus::Open)
        ->handler->toBe(ChatConversation::HANDLER_PERSON)
        ->handoff_reason->toBeNull()
        ->external_thread_id->toBe('igsid-42')
        ->intent->toBe(ChatIntent::Order)
        ->and(array_column($chat->messages, 'mid'))->toBe(['m-1', 'm-2', 'm-3'])
        ->and($chat->extracted['phone'])->toContain('599')
        ->and($chat->customer_id)->not->toBeNull();

    Queue::assertNotPushed(AnswerChatAutomatically::class);
    Notification::assertNotSentTo($owner, NewChatNotification::class);
});

it('goes on to the order form when imported from it', function () {
    [$owner, $shop, $connection] = importShop();

    Http::fake(['graph.facebook.com/*/conv-1*' => Http::response(['messages' => ['data' => [
        importMessage($connection, 'm-1', 'გამარჯობა, ამ კაბას ვიყიდი', now()->subMinutes(5)->toIso8601String()),
    ]]])]);

    $this->actingAs($owner)
        ->post(route('inbox.import.store'), ['connection_id' => $connection->id, 'conversation_id' => 'conv-1', 'then' => 'order'])
        ->assertRedirect(route('orders.create', ['chat' => inShop($shop, fn () => ChatConversation::sole()->id)]));
});

it('does not import the same message twice', function () {
    [$owner, $shop, $connection] = importShop();

    Http::fake(['graph.facebook.com/*/conv-1*' => Http::response(['messages' => ['data' => [
        importMessage($connection, 'm-1', 'რა ღირს?', now()->subMinutes(5)->toIso8601String()),
    ]]])]);

    $this->actingAs($owner)->post(route('inbox.import.store'), ['connection_id' => $connection->id, 'conversation_id' => 'conv-1']);
    $this->actingAs($owner)->post(route('inbox.import.store'), ['connection_id' => $connection->id, 'conversation_id' => 'conv-1']);

    expect(inShop($shop, fn () => ChatConversation::sole()->messages))->toHaveCount(1);
});

it('says so when the conversation has no message from the buyer', function () {
    [$owner, $shop, $connection] = importShop();

    Http::fake(['graph.facebook.com/*/conv-1*' => Http::response(['messages' => ['data' => [
        importMessage($connection, 'm-1', 'გამარჯობა!', now()->subMinutes(5)->toIso8601String(), fromShop: true),
    ]]])]);

    $this->actingAs($owner)
        ->post(route('inbox.import.store'), ['connection_id' => $connection->id, 'conversation_id' => 'conv-1'])
        ->assertSessionHasErrors('conversation_id');

    expect(inShop($shop, fn () => ChatConversation::count()))->toBe(0);
});

it('cannot import through another shop’s account', function () {
    [$owner] = importShop();
    [, , $otherConnection] = importShop();

    $this->actingAs($owner)
        ->post(route('inbox.import.store'), ['connection_id' => $otherConnection->id, 'conversation_id' => 'conv-1'])
        ->assertNotFound();
});
