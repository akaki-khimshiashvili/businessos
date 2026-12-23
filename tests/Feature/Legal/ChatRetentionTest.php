<?php

use App\Enums\ChatStatus;
use App\Enums\HandoffReason;
use App\Models\Appointment;
use App\Models\BookingChat;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Shop;
use App\Services\Booking\BookingChatKeeper;
use App\Services\Channels\ChannelMessageIngestor;
use App\Services\Channels\IncomingMessage;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @param  array<string, mixed>  $attributes
 */
function quietChat(Shop $shop, int $days, array $attributes = []): ChatConversation
{
    return ChatConversation::factory()->create([
        'shop_id' => $shop->id, 'last_message_at' => now()->subDays($days), 'created_at' => now()->subDays($days), ...$attributes,
    ]);
}

it('deletes the words, files and contact details of a chat a week after its last message', function () {
    Storage::fake(config('filesystems.default'));
    Storage::disk(config('filesystems.default'))->put('chat-media/a.jpg', 'x');
    [, $shop] = ownerWithShop();
    $old = quietChat($shop, 8, [
        'handoff_reason' => HandoffReason::Requested, 'handler' => ChatConversation::HANDLER_PERSON, 'ai_session_summary' => 'Wants a dress',
        'messages' => [['author' => 'ნინო', 'fromShop' => false, 'text' => 'გამარჯობა', 'time' => null, 'media' => [['id' => '1', 'type' => 'image', 'path' => 'chat-media/a.jpg', 'mime' => 'image/jpeg']]]],
        'extracted' => ['phone' => '+995555123456', 'city' => 'თბილისი', 'address' => 'რუსთაველის 1', 'items' => [
            ['productId' => 5, 'name' => 'კაბა', 'size' => null, 'color' => null, 'quantity' => 1],
            ['productId' => null, 'name' => 'რაღაც', 'size' => null, 'color' => null, 'quantity' => 1],
        ]],
    ]);
    $recent = quietChat($shop, 6);

    $this->artisan('chats:erase-old')->assertSuccessful();

    $old->refresh();
    expect($old->messages)->toBe([])
        ->and($old->transcript)->toBe('')
        ->and($old->ai_session_summary)->toBeNull()
        ->and($old->extracted['phone'])->toBeNull()
        ->and($old->extracted['address'])->toBeNull()
        ->and(array_column($old->extracted['items'], 'productId'))->toBe([5])
        ->and($old->status)->toBe(ChatStatus::Done)
        ->and($old->handoff_reason)->toBeNull()
        ->and($old->words_deleted_at)->not->toBeNull()
        ->and($recent->refresh()->messages)->toHaveCount(1)
        ->and($recent->words_deleted_at)->toBeNull();
    Storage::disk(config('filesystems.default'))->assertMissing('chat-media/a.jpg');
});

it('shows an erased chat nowhere, and an old link to it leads to the inbox', function () {
    [$owner, $shop] = ownerWithShop();
    $customer = Customer::factory()->create(['shop_id' => $shop->id]);
    $chat = quietChat($shop, 8, ['customer_id' => $customer->id, 'buyer_name' => 'Tamar']);
    $this->artisan('chats:erase-old');

    $this->actingAs($owner);
    $this->get(route('inbox.index', ['q' => 'Tamar']))->assertInertia(fn (Assert $page) => $page
        ->has('conversations.data', 0)->where('counts.done', 0)->where('hasAnyChats', false));
    $this->get(route('customers.show', $customer))->assertInertia(fn (Assert $page) => $page->has('chats.data', 0));
    $this->get(route('inbox.show', $chat))->assertRedirect(route('inbox.index'));
});

it('opens as a fresh chat when the buyer writes again, and stays blocked from AI', function () {
    [, $shop] = ownerWithShop();
    $connection = ChannelConnection::factory()->create(['shop_id' => $shop->id, 'is_demo' => true]);
    $chat = quietChat($shop, 8, ['channel_connection_id' => $connection->id, 'external_thread_id' => 'buyer-1', 'ai_blocked_at' => now()->subDays(8)]);
    $this->artisan('chats:erase-old');

    app(ChannelMessageIngestor::class)->ingest(new IncomingMessage($connection->provider, $connection->external_id, 'buyer-1', 'mid-new', 'ისევ მე ვარ', false, now()));

    $chat->refresh();
    expect($chat->messages)->toHaveCount(1)
        ->and($chat->status)->toBe(ChatStatus::Open)
        ->and($chat->words_deleted_at)->toBeNull()
        ->and($chat->isBlockedFromAi())->toBeTrue()
        ->and(ChatConversation::withoutGlobalScopes()->count())->toBe(1);
});

it('does not empty the chat kept with a visit', function () {
    [, $shop] = ownerWithShop();
    $chat = quietChat($shop, 8);
    $visit = Appointment::factory()->create(['shop_id' => $shop->id, 'chat_conversation_id' => $chat->id]);
    inShop($shop, fn () => app(BookingChatKeeper::class)->keep($visit));
    $this->artisan('chats:erase-old');

    inShop($shop, fn () => app(BookingChatKeeper::class)->keep($visit));

    expect(BookingChat::withoutGlobalScopes()->sole()->messages)->toHaveCount(1);
});
