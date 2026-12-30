<?php

use App\Enums\ChatIntent;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Services\Chat\UnfinishedOrderNudger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/*
| A buyer who asked about an item and went quiet gets one friendly reminder from where they stopped, while Meta still allows it.
*/

beforeEach(fn () => Carbon::setTestNow('2026-12-04 14:00:00'));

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
        $dress = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი საღამოს კაბა', 'is_active' => true]);
        foreach (['S' => 1, 'M' => 2, 'L' => 0] as $size => $stock) {
            ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $dress->id, 'size' => $size, 'color' => null, 'stock_qty' => $stock]);
        }

        return ChatConversation::factory()->intent(ChatIntent::Order)->create([
            'shop_id' => $shop->id,
            'channel_connection_id' => $connection->id,
            'external_thread_id' => 'igsid-'.fake()->unique()->numberBetween(1, 99999),
            'last_buyer_message_at' => $at,
            'messages' => [
                ['author' => 'nino', 'fromShop' => false, 'text' => $buyerText, 'time' => null, 'at' => $at->toIso8601String()],
                ['author' => 'shop', 'fromShop' => true, 'text' => 'გთხოვთ, მოგვწეროთ ტელეფონი და მისამართი.', 'time' => null, 'byAssistant' => true, 'at' => $at->addMinute()->toIso8601String()],
            ],
            'extracted' => ['phone' => null, 'city' => null, 'address' => null, 'items' => [['productId' => $dress->id, 'name' => 'შავი საღამოს კაბა', 'size' => 'M', 'color' => null, 'quantity' => 1]], 'source' => 'assistant'],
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

/**
 * What the buyer has chosen or told so far, on top of the dress.
 *
 * @param  array<string, mixed>  $item
 * @param  array<string, mixed>  $details
 */
function buyerChose(ChatConversation $chat, array $item, array $details = []): void
{
    $chat->update(['extracted' => [...$chat->extracted, ...$details, 'items' => [[...$chat->extracted['items'][0], ...$item]]]]);
}

it('picks up where the buyer stopped', function (string $buyerText, array $item, array $details, string $says) {
    $shop = shopWithAi();
    $chat = quietOrderChat($shop, quietHours: 2, buyerText: $buyerText);
    buyerChose($chat, $item, $details);
    $this->artisan('chats:nudge')->assertSuccessful();

    expect(nudgesIn($chat)->first()['text'] ?? null)->toBe($says);
})->with([
    'asked the price: which size, only those in stock' => ['რა ღირს?', ['size' => null], [], 'გამარჯობა! კიდევ გაინტერესებთ შავი საღამოს კაბა? გვაქვს: S, M. რომელი გნებავთ? 😊'],
    'asked about delivery: which city' => ['მიტანა გაქვთ?', ['size' => null], [], 'გამარჯობა! კიდევ გაინტერესებთ შავი საღამოს კაბა? რომელ ქალაქში გნებავთ მიტანა? 😊'],
    'asked about delivery to their city: which size' => ['ბათუმში აგზავნით?', ['size' => null], ['city' => 'ბათუმი'], 'გამარჯობა! კიდევ გაინტერესებთ შავი საღამოს კაბა? გვაქვს: S, M. რომელი გნებავთ? 😊'],
    'named the city, though it was not noted' => ['ქუთაისში რა ღირს მიტანა?', ['size' => null], [], 'გამარჯობა! კიდევ გაინტერესებთ შავი საღამოს კაბა? გვაქვს: S, M. რომელი გნებავთ? 😊'],
    'chose the size: phone and address' => ['M მინდა', [], [], 'გამარჯობა! კიდევ გაინტერესებთ შავი საღამოს კაბა (M)? გვაქვს მარაგში. შესაკვეთად მოგვწერეთ ტელეფონის ნომერი და მისამართი 😊'],
    'gave the phone' => ['M მინდა', [], ['phone' => '+995555111222'], 'გამარჯობა! კიდევ გაინტერესებთ შავი საღამოს კაბა (M)? გვაქვს მარაგში. მოგვწერეთ და შეკვეთას გავაფორმებთ 😊'],
    'collects it: no address' => ['M მინდა', [], ['delivery' => 'pickup'], 'გამარჯობა! კიდევ გაინტერესებთ შავი საღამოს კაბა (M)? გვაქვს მარაგში. მოგვწერეთ და შეკვეთას გავაფორმებთ 😊'],
    'in English' => ['how much is the dress?', ['size' => null], [], 'Hi again! Are you still interested in შავი საღამოს კაბა? We have: S, M. Which one would you like? 😊'],
]);

it('leaves alone who refused, will think, only thanked, has a problem, or wants what is sold out', function (string $buyerText, array $item) {
    $shop = shopWithAi();
    $chat = quietOrderChat($shop, quietHours: 2, buyerText: $buyerText);
    buyerChose($chat, $item);
    $this->artisan('chats:nudge')->assertSuccessful();

    expect(nudgesIn($chat))->toBeEmpty();
})->with([
    'refused' => ['აღარ მინდა', []], 'will think' => ['მოვიფიქრებ და მოგწერთ', []], 'too expensive' => ['ძალიან ძვირია', []], 'just looking' => ['უბრალოდ ვიკითხე', []],
    'thanks' => ['დიდი მადლობა', []], 'a return' => ['დაბრუნება მინდა', []], 'sold out' => ['L მინდა', ['size' => 'L']],
]);

it('reminds about an hour after the last message, not sooner, and once a week at most', function () {
    $shop = shopWithAi();
    $soon = quietOrderChat($shop, quietHours: 1);
    $again = quietOrderChat($shop, quietHours: 2);
    $again->update(['messages' => [['author' => 'shop', 'fromShop' => true, 'text' => 'x', 'time' => null, 'byAssistant' => true, 'assistantTag' => UnfinishedOrderNudger::TAG, 'at' => now()->subDays(3)->toIso8601String()], ...$again->messages], 'request_from' => 1]);
    $this->artisan('chats:nudge');

    expect(nudgesIn($soon))->toBeEmpty()->and(nudgesIn($again))->toHaveCount(1);

    Carbon::setTestNow(now()->addMinutes(2));
    $this->artisan('chats:nudge');
    expect(nudgesIn($soon))->toHaveCount(1);
});

it('sends nothing when the owner turned reminders off, or to someone who only commented', function () {
    $shop = shopWithAi();
    $commented = quietOrderChat($shop, overrides: ['last_buyer_message_at' => null]);
    $this->artisan('chats:nudge');
    expect(nudgesIn($commented))->toBeEmpty();

    $shop->update(['settings' => ['ai_replies' => true, 'follow_up' => false]]);
    $chat = quietOrderChat($shop);
    $this->artisan('chats:nudge');
    expect(nudgesIn($chat))->toBeEmpty();
});

it('remembers the size when it asks for the color', function () {
    $shop = shopWithAi();
    $chat = quietOrderChat($shop, quietHours: 2, buyerText: 'M მინდა');
    inShop($shop, function () use ($chat): void {
        $dress = Product::query()->findOrFail($chat->extracted['items'][0]['productId']);
        $dress->variants()->update(['color' => 'შავი']);
        ProductVariant::factory()->create(['shop_id' => $dress->shop_id, 'product_id' => $dress->id, 'size' => 'M', 'color' => 'წითელი', 'stock_qty' => 1]);
    });
    $this->artisan('chats:nudge');

    expect(nudgesIn($chat)->first()['text'])->toBe('გამარჯობა! კიდევ გაინტერესებთ შავი საღამოს კაბა (M)? გვაქვს: შავი, წითელი. რომელი გნებავთ? 😊');
});

it('reminds about the product in the post they commented on when the assistant noted no item', function () {
    $shop = shopWithAi();
    $chat = quietOrderChat($shop, quietHours: 2, buyerText: 'თეთრი გაქვთ?');
    $dressId = $chat->extracted['items'][0]['productId'];
    $comment = ['author' => 'nino', 'fromShop' => false, 'text' => 'ფასი?', 'time' => null, 'comment' => true, 'productIds' => [$dressId], 'at' => now()->subHours(3)->toIso8601String()];
    $chat->update(['messages' => [$comment, ...$chat->messages], 'extracted' => [...$chat->extracted, 'items' => []]]);
    $several = quietOrderChat($shop, quietHours: 2);
    $several->update(['messages' => [[...$comment, 'productIds' => [$dressId, $several->extracted['items'][0]['productId']]], ...$several->messages], 'extracted' => [...$several->extracted, 'items' => []]]);
    $this->artisan('chats:nudge');

    expect(nudgesIn($chat)->first()['text'])->toContain('შავი საღამოს კაბა')->and(nudgesIn($several))->toBeEmpty();
});

it('uses the English name of the product in English', function () {
    $shop = shopWithAi();
    $chat = quietOrderChat($shop, quietHours: 2, buyerText: 'how much is the dress?');
    inShop($shop, fn () => Product::query()->whereKey($chat->extracted['items'][0]['productId'])->update(['name_en' => 'Black evening dress']));
    $this->artisan('chats:nudge');

    expect(nudgesIn($chat)->first()['text'])->toContain('Black evening dress (M)?');
});
