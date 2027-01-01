<?php

use App\Enums\ChatStatus;
use App\Enums\HandoffReason;
use App\Events\ChatUpdated;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Models\ShopMember;
use App\Services\Chat\ChatClaims;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Who from the team is answering a chat: the first to take it has it, and nobody else's message reaches the buyer.
*/

/**
 * A chat in a connected demo account, waiting for a person.
 *
 * @param  array<string, mixed>  $attributes
 */
function waitingChat(Shop $shop, array $attributes = []): ChatConversation
{
    return inShop($shop, function () use ($shop, $attributes): ChatConversation {
        $connection = ChannelConnection::query()->first() ?? ChannelConnection::factory()->create(['shop_id' => $shop->id, 'is_demo' => true]);

        return ChatConversation::factory()->create([
            'shop_id' => $shop->id,
            'channel_connection_id' => $connection->id,
            'external_thread_id' => 'buyer-'.fake()->unique()->numberBetween(1, 99999),
            'status' => ChatStatus::Open,
            'handler' => ChatConversation::HANDLER_PERSON,
            'last_buyer_message_at' => now(),
            'last_message_at' => now(),
            ...$attributes,
        ]);
    });
}

function freshChat(Shop $shop, ChatConversation $chat): ChatConversation
{
    return inShop($shop, fn () => $chat->fresh());
}

/**
 * @return list<string|null> Who sent each message of the shop
 */
function sentBy(Shop $shop, ChatConversation $chat): array
{
    return collect(freshChat($shop, $chat)->messages)->where('fromShop', true)->whereNotNull('sentBy')->pluck('sentBy')->values()->all();
}

it('gives the chat to the first person who takes it and tells the next one who has it', function () {
    [$owner, $shop] = ownerWithShop();
    $nino = staffOf($shop, ['name' => 'Nino']);
    $chat = waitingChat($shop);
    Event::fake([ChatUpdated::class]);

    $this->actingAs($nino)->post(route('inbox.take-over', $chat))->assertRedirect();
    Event::assertDispatchedTimes(ChatUpdated::class, 1);

    $this->actingAs($owner)->post(route('inbox.take-over', $chat))->assertInertiaFlash('error', 'Nino is already answering this chat.');
    expect(freshChat($shop, $chat)->claimed_by)->toBe($nino->id);

    $this->get(route('inbox.show', $chat))->assertInertia(fn (Assert $page) => $page
        ->where('hasTeam', true)->where('conversation.claim.name', 'Nino')->where('conversation.claim.mine', false));
});

it('decides by the database, not by what the second person had loaded', function () {
    [$owner, $shop] = ownerWithShop();
    $nino = staffOf($shop);
    $chat = waitingChat($shop);

    inShop($shop, function () use ($chat, $owner, $nino) {
        // Both opened it while it was free.
        $first = ChatConversation::query()->findOrFail($chat->id);
        $second = ChatConversation::query()->findOrFail($chat->id);

        expect(app(ChatClaims::class)->take($first, $nino))->toBeTrue()
            ->and(app(ChatClaims::class)->take($second, $owner))->toBeFalse()
            ->and($second->claimed_by)->toBe($nino->id);
    });
});

it('sends only the first person’s message to the buyer', function () {
    [$owner, $shop] = ownerWithShop();
    $nino = staffOf($shop, ['name' => 'Nino']);
    $chat = waitingChat($shop);

    $this->actingAs($nino)->post(route('inbox.reply', $chat), ['text' => 'გამარჯობა'])->assertSessionHasNoErrors();
    $this->actingAs($owner)->post(route('inbox.reply', $chat), ['text' => 'სალამი'])->assertSessionHasErrors(['text' => 'Nino is already answering this chat. Your message was not sent.']);

    expect(sentBy($shop, $chat))->toBe(['Nino'])
        ->and(freshChat($shop, $chat)->claimed_by)->toBe($nino->id);
});

it('lets a person take a colleague’s chat on purpose, and then the colleague cannot write', function () {
    [$owner, $shop] = ownerWithShop(['name' => 'Owner']);
    $nino = staffOf($shop, ['name' => 'Nino']);
    $chat = waitingChat($shop);

    $this->actingAs($nino)->post(route('inbox.take-over', $chat));
    $this->actingAs($owner)->post(route('inbox.take-over', $chat), ['instead' => true])->assertRedirect();
    expect(freshChat($shop, $chat)->claimed_by)->toBe($owner->id);

    $this->actingAs($nino)->post(route('inbox.reply', $chat), ['text' => 'გამარჯობა'])->assertSessionHasErrors('text');
    expect(sentBy($shop, $chat))->toBe([]);
});

it('lets one person answer many chats at once and lists them under My chats', function () {
    [, $shop] = ownerWithShop();
    $nino = staffOf($shop);
    $chats = collect(range(1, 3))->map(fn () => waitingChat($shop));
    waitingChat($shop);

    $chats->each(fn (ChatConversation $chat) => $this->actingAs($nino)->post(route('inbox.reply', $chat), ['text' => 'გამარჯობა'])->assertSessionHasNoErrors());

    $this->get(route('inbox.index', ['section' => 'mine']))->assertInertia(fn (Assert $page) => $page
        ->where('counts.mine', 3)->has('conversations.data', 3)->where('conversations.data.0.claim.mine', true));
});

it('frees the chat when it is released, finished, or nobody has written for hours', function () {
    [$owner, $shop] = ownerWithShop();
    $nino = staffOf($shop);
    $chat = waitingChat($shop);

    $this->actingAs($nino)->post(route('inbox.take-over', $chat));
    $this->actingAs($owner)->post(route('inbox.release', $chat));
    expect(freshChat($shop, $chat)->isClaimed())->toBeTrue();

    $this->actingAs($nino)->post(route('inbox.release', $chat));
    expect(freshChat($shop, $chat)->isClaimed())->toBeFalse();

    $this->post(route('inbox.take-over', $chat));
    $this->travel(13)->hours();
    $this->actingAs($owner)->post(route('inbox.take-over', $chat));
    expect(freshChat($shop, $chat)->claimed_by)->toBe($owner->id);

    $this->patch(route('inbox.update', $chat), ['status' => 'done']);
    expect(freshChat($shop, $chat)->claimed_by)->toBeNull();
});

it('does not let a colleague finish the chat or give it to the assistant', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => [...($shop->settings ?? []), 'ai_replies' => true]]);
    $nino = staffOf($shop);
    $chat = waitingChat($shop);
    $this->actingAs($nino)->post(route('inbox.take-over', $chat));

    $this->actingAs($owner)->patch(route('inbox.update', $chat), ['status' => 'done']);
    $this->post(route('inbox.resume-ai', $chat));

    expect(freshChat($shop, $chat))->status->toBe(ChatStatus::Open)->handler->toBe(ChatConversation::HANDLER_PERSON)->claimed_by->toBe($nino->id);
});

it('stops the assistant when someone takes its chat, and keeps it out of a finished order someone took', function () {
    [$owner, $shop] = ownerWithShop();
    $chat = waitingChat($shop, ['handler' => ChatConversation::HANDLER_AI]);

    $this->actingAs($owner)->post(route('inbox.take-over', $chat));
    expect(freshChat($shop, $chat))->handler->toBe(ChatConversation::HANDLER_PERSON)->handoff_reason->toBe(HandoffReason::TakenOver)->claimed_by->toBe($owner->id);

    $ready = waitingChat($shop, ['handoff_reason' => HandoffReason::OrderReady, 'handoff_at' => now(), 'messages' => []]);
    expect($ready->assistantMayAnswer())->toBeTrue();
    $this->post(route('inbox.take-over', $ready));
    expect(freshChat($shop, $ready))->assistantMayAnswer()->toBeFalse()->handoff_reason->toBe(HandoffReason::OrderReady);
});

it('frees the chats of someone who leaves the team or may no longer answer', function (Closure $leave) {
    [$owner, $shop] = ownerWithShop();
    $nino = staffOf($shop);
    $chat = waitingChat($shop);
    $this->actingAs($nino)->post(route('inbox.take-over', $chat));

    $member = ShopMember::query()->where('user_id', $nino->id)->sole();
    $this->actingAs($owner);
    $leave($this, $member);

    expect(freshChat($shop, $chat)->claimed_by)->toBeNull();
})->with([
    'removed' => [fn ($test, ShopMember $member) => $test->delete(route('team.members.destroy', $member))->assertRedirect()],
    'no chats' => [fn ($test, ShopMember $member) => $test->put(route('team.members.permissions', $member), ['permissions' => ['chats' => false]])->assertRedirect()],
]);

it('works the same for every kind of business', function (string $type) {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['business_type' => $type]);
    $nino = staffOf($shop, ['name' => 'Nino']);
    $chat = waitingChat($shop);

    $this->actingAs($nino)->post(route('inbox.take-over', $chat))->assertRedirect();
    $this->actingAs($owner)->post(route('inbox.reply', $chat), ['text' => 'გამარჯობა'])->assertSessionHasErrors('text');
})->with(['shop', 'clinic', 'appointments', 'responder']);

it('says nothing about a team to someone working alone', function () {
    [$owner, $shop] = ownerWithShop();
    $chat = waitingChat($shop);
    $this->actingAs($owner)->post(route('inbox.reply', $chat), ['text' => 'გამარჯობა'])->assertSessionHasNoErrors();

    $this->get(route('inbox.index'))->assertInertia(fn (Assert $page) => $page->where('hasTeam', false)->where('counts.mine', 0));
});

it('keeps other shops and people without chat access out', function () {
    [, $shop] = ownerWithShop();
    [$stranger] = ownerWithShop();
    $chat = waitingChat($shop);

    $this->actingAs($stranger)->post(route('inbox.take-over', $chat))->assertNotFound();
    $this->actingAs(staffWith($shop, ['chats' => false]))->post(route('inbox.take-over', $chat))->assertForbidden();
    expect(freshChat($shop, $chat)->claimed_by)->toBeNull();
});

it('frees a chat finished by an order, so the buyer’s next message is anyone’s', function () {
    [$owner, $shop] = ownerWithShop();
    $nino = staffOf($shop);
    $chat = waitingChat($shop);
    $this->actingAs($nino)->post(route('inbox.take-over', $chat));
    expect(freshChat($shop, $chat)->claimed_by)->toBe($nino->id);

    inShop($shop, fn () => ChatConversation::query()->findOrFail($chat->id)->update(['status' => ChatStatus::Done]));
    inShop($shop, fn () => ChatConversation::query()->findOrFail($chat->id)->update(['status' => ChatStatus::Open]));

    expect(freshChat($shop, $chat)->claimed_by)->toBeNull();
    $this->actingAs($owner)->post(route('inbox.take-over', $chat));
    expect(freshChat($shop, $chat)->claimed_by)->toBe($owner->id);
});

it('says a chat is finished instead of giving it to someone with an old page open', function () {
    [$owner, $shop] = ownerWithShop();
    staffOf($shop);
    $chat = waitingChat($shop, ['status' => ChatStatus::Done]);

    $this->actingAs($owner)->post(route('inbox.take-over', $chat))->assertInertiaFlash('error', 'This chat is already finished.');

    expect(freshChat($shop, $chat)->claimed_by)->toBeNull()
        ->and(freshChat($shop, $chat)->status)->toBe(ChatStatus::Done);
});
