<?php

use App\Enums\ChatIntent;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Services\Chat\UnfinishedOrderNudger;
use Illuminate\Support\Collection;

/*
| A buyer who started an order with the assistant and went quiet gets one friendly reminder, while Meta still allows it.
*/

/**
 * An AI chat where the buyer picked an item, the assistant asked for the rest, and the buyer has been quiet for a while.
 *
 * @param  array<string, mixed>  $overrides
 */
function quietOrderChat(Shop $shop, int $quietHours = 4, array $overrides = [], string $buyerText = 'შავი კაბა მინდა M ზომა'): ChatConversation
{
    return inShop($shop, function () use ($shop, $quietHours, $overrides, $buyerText) {
        $connection = ChannelConnection::factory()->demo()->create(['shop_id' => $shop->id]);
        $at = now()->subHours($quietHours);

        return ChatConversation::factory()->intent(ChatIntent::Order)->create([
            'shop_id' => $shop->id,
            'channel_connection_id' => $connection->id,
            'external_thread_id' => 'igsid-'.fake()->unique()->numberBetween(1, 99999),
            'last_buyer_message_at' => $at,
            'messages' => [
                ['author' => 'nino', 'fromShop' => false, 'text' => $buyerText, 'time' => null, 'at' => $at->toIso8601String()],
                ['author' => 'shop', 'fromShop' => true, 'text' => 'გთხოვთ, მოგვწეროთ ტელეფონი და მისამართი.', 'time' => null, 'byAssistant' => true, 'at' => $at->addMinute()->toIso8601String()],
            ],
            'extracted' => ['phone' => null, 'city' => null, 'address' => null, 'items' => [['productId' => 1, 'name' => 'შავი საღამოს კაბა', 'size' => 'M', 'color' => null, 'quantity' => 1]], 'source' => 'assistant'],
            ...$overrides,
        ]);
    });
}

function shopWithAi(): Shop
{
    [, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true]]);

    return $shop;
}

/**
 * @return Collection<int, array<string, mixed>>
 */
function nudgesIn(ChatConversation $chat): Collection
{
    return collect($chat->fresh()->messages)->where('assistantTag', UnfinishedOrderNudger::TAG)->values();
}

it('reminds a quiet buyer once about the item they wanted, in their language', function () {
    $shop = shopWithAi();
    $chat = quietOrderChat($shop);

    $this->artisan('chats:nudge')->assertSuccessful();
    $this->artisan('chats:nudge')->assertSuccessful();

    $nudges = nudgesIn($chat);
    expect($nudges)->toHaveCount(1)
        ->and($nudges->first())->toMatchArray(['fromShop' => true, 'byAssistant' => true])
        ->and($nudges->first()['text'])->toContain('შავი საღამოს კაბა');

    $cyrillic = quietOrderChat($shop, buyerText: 'Хочу черное платье M');
    $this->artisan('chats:nudge');
    // Russian is no longer a buyer language: Cyrillic gets the English template.
    expect(nudgesIn($cyrillic)->first()['text'])->toContain('Hi again!');
});

it('reminds buyers who write Georgian in Latin letters too, without stopping the run', function () {
    $shop = shopWithAi();
    $first = quietOrderChat($shop, buyerText: 'shavi kaba minda M zoma');
    $second = quietOrderChat($shop, buyerText: 'shavi kaba M');

    $this->artisan('chats:nudge')->assertSuccessful();

    expect(nudgesIn($first))->toHaveCount(1)
        ->and(nudgesIn($second))->toHaveCount(1);
});

it('leaves buyers alone too early, too late, after they answered, or with nothing picked', function () {
    $shop = shopWithAi();
    $tooEarly = quietOrderChat($shop, quietHours: 1);
    $tooLate = quietOrderChat($shop, quietHours: 23);
    $nothingPicked = quietOrderChat($shop, overrides: ['extracted' => ['phone' => null, 'city' => null, 'address' => null, 'items' => []]]);
    $buyerHadLastWord = quietOrderChat($shop);
    $buyerHadLastWord->update(['messages' => [...$buyerHadLastWord->messages, ['author' => 'nino', 'fromShop' => false, 'text' => 'კარგი', 'time' => null]]]);

    $this->artisan('chats:nudge')->assertSuccessful();

    foreach ([$tooEarly, $tooLate, $nothingPicked, $buyerHadLastWord] as $chat) {
        expect(nudgesIn($chat))->toBeEmpty();
    }
});

it('does not remind when a person has the chat, the order is with the team, the buyer is blocked, or the AI is off', function () {
    $shop = shopWithAi();
    $person = quietOrderChat($shop, overrides: ['handler' => ChatConversation::HANDLER_PERSON]);
    $handedOver = quietOrderChat($shop, overrides: ['handoff_reason' => 'order_ready', 'handoff_at' => now()->subHours(3)]);
    $blocked = quietOrderChat($shop, overrides: ['ai_blocked_at' => now()]);

    $this->artisan('chats:nudge');

    foreach ([$person, $handedOver, $blocked] as $chat) {
        expect(nudgesIn($chat))->toBeEmpty();
    }

    $shop->update(['settings' => ['ai_replies' => false]]);
    $chat = quietOrderChat($shop);
    $this->artisan('chats:nudge');
    expect(nudgesIn($chat))->toBeEmpty();
});
