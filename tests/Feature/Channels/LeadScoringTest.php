<?php

use App\Enums\ChatStatus;
use App\Enums\CustomerStage;
use App\Enums\LeadLevel;
use App\Events\ChatUpdated;
use App\Jobs\AnswerChatAutomatically;
use App\Jobs\ProcessMetaWebhook;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\LeadNotification;
use App\Services\Chat\LeadScoring;
use App\Services\Notifications\NotificationPresenter;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/*
| How interested a person who wrote in is: hot, warm or nothing (LeadScoring), the signals that set it and where the
| inbox shows it. Online shops judge their buyers' messages by finer rules: see ShopLeadsTest.
*/

beforeEach(function () {
    Notification::fake();
});

/**
 * @return array{0: User, 1: Shop, 2: Customer, 3: ChatConversation}
 */
function leadChat(array $customerAttributes = []): array
{
    [$owner, $shop] = ownerWithShop();

    [$customer, $conversation] = inShop($shop, function () use ($shop, $customerAttributes): array {
        $customer = Customer::factory()->lead()->create(['shop_id' => $shop->id]);
        $customer->forceFill($customerAttributes)->save();
        $conversation = ChatConversation::factory()->create(['shop_id' => $shop->id, 'customer_id' => $customer->id]);

        return [$customer, $conversation];
    });

    return [$owner, $shop, $customer, $conversation];
}

function leadSignal(Shop $shop, Customer $customer, ChatConversation $conversation, LeadLevel $level, ?string $reason = null, bool $notify = true): Customer
{
    return inShop($shop, function () use ($customer, $conversation, $level, $reason, $notify): Customer {
        app(LeadScoring::class)->signal($customer->id, $level, $reason, $conversation, $notify);

        return $customer->refresh();
    });
}

function leadFromMessage(string $text, bool $aiOn = false, bool $echo = false): ?Customer
{
    [, $shop] = ownerWithShop();
    $shop->update(['business_type' => 'responder', 'settings' => ['ai_replies' => $aiOn]]);
    $connection = ChannelConnection::factory()->create(['shop_id' => $shop->id]);
    $buyer = ['id' => 'igsid-7'];
    $account = ['id' => $connection->external_id];

    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => $echo ? $account : $buyer, 'recipient' => $echo ? $buyer : $account, 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => 'm_'.fake()->uuid(), 'text' => $text, ...($echo ? ['is_echo' => true] : [])],
        ]]]],
    ]);

    return inShop($shop, fn () => Customer::query()->first());
}

describe('the rules', function () {
    it('moves a person up and never down', function () {
        [, $shop, $customer, $chat] = leadChat();

        expect(leadSignal($shop, $customer, $chat, LeadLevel::Warm, 'asked the price')->lead_level)->toBe(LeadLevel::Warm)
            ->and(leadSignal($shop, $customer, $chat, LeadLevel::Hot, 'wants to book')->lead_level)->toBe(LeadLevel::Hot)
            ->and(leadSignal($shop, $customer, $chat, LeadLevel::Warm, 'asked about parking')->lead_reason)->toBe('wants to book')
            ->and(leadSignal($shop, $customer, $chat, LeadLevel::None)->lead_level)->toBe(LeadLevel::Hot);
    });

    it('refreshes the reason at the same level, but not with nothing', function () {
        [, $shop, $customer, $chat] = leadChat();

        leadSignal($shop, $customer, $chat, LeadLevel::Warm, 'asked the price');

        expect(leadSignal($shop, $customer, $chat, LeadLevel::Warm, 'asked about dyeing')->lead_reason)->toBe('asked about dyeing')
            ->and(leadSignal($shop, $customer, $chat, LeadLevel::Warm)->lead_reason)->toBe('asked about dyeing');
    });

    it('leaves alone a level the team set, a customer and a blacklisted person', function (array $attributes) {
        [, $shop, $customer, $chat] = leadChat($attributes);

        expect(leadSignal($shop, $customer, $chat, LeadLevel::Hot, 'wants to buy')->lead_level?->value)->toBe($attributes['lead_level'] ?? null);
        Notification::assertNothingSent();
    })->with([
        'set by a person' => [['lead_level' => 'none', 'lead_by_person' => true]],
        'already a customer' => [['stage' => CustomerStage::Customer]],
        'blacklisted' => [['blacklisted_at' => '2026-01-01 10:00:00']],
    ]);

    it('tells the team once, when a person becomes hot', function () {
        [$owner, $shop, $customer, $chat] = leadChat();

        leadSignal($shop, $customer, $chat, LeadLevel::Warm, 'asked the price');
        Notification::assertNothingSent();

        leadSignal($shop, $customer, $chat, LeadLevel::Hot, 'wants to book');
        leadSignal($shop, $customer, $chat, LeadLevel::Hot, 'wants to book on Friday');

        Notification::assertSentTimes(LeadNotification::class, 1);
        Notification::assertSentTo($owner, LeadNotification::class, fn (LeadNotification $notification): bool => $notification->toArray($owner) === [
            'kind' => 'lead', 'conversationId' => $chat->id, 'buyerName' => $chat->buyer_name, 'reason' => 'wants to book',
        ]);
    });

    it('stays quiet when asked not to notify, and refreshes open screens', function () {
        Event::fake([ChatUpdated::class]);
        [, $shop, $customer, $chat] = leadChat();

        leadSignal($shop, $customer, $chat, LeadLevel::Hot, 'wants to book', notify: false);

        Notification::assertNothingSent();
        Event::assertDispatched(ChatUpdated::class);
    });

    it('is set by a person for good', function () {
        [, $shop, $customer, $chat] = leadChat();

        inShop($shop, fn () => app(LeadScoring::class)->setByPerson($customer, LeadLevel::Warm));

        expect(leadSignal($shop, $customer, $chat, LeadLevel::Hot)->lead_level)->toBe(LeadLevel::Warm)
            ->and($customer->lead_by_person)->toBeTrue();
    });

    it('reads as customer, hot, warm or nothing', function () {
        $shop = Shop::factory()->create();

        inShop($shop, function () use ($shop): void {
            expect(Customer::factory()->hot()->create(['shop_id' => $shop->id])->leadStatus())->toBe('hot')
                ->and(Customer::factory()->warm()->create(['shop_id' => $shop->id])->leadStatus())->toBe('warm')
                ->and(Customer::factory()->lead()->create(['shop_id' => $shop->id])->leadStatus())->toBeNull()
                ->and(Customer::factory()->hot()->create(['shop_id' => $shop->id, 'stage' => CustomerStage::Customer])->leadStatus())->toBe('customer');
        });
    });

    it('remembers when a lead became a customer', function () {
        [, $shop, $customer] = leadChat();

        inShop($shop, fn () => $customer->update(['stage' => CustomerStage::Customer]));
        expect($customer->refresh()->converted_at)->not->toBeNull();

        inShop($shop, fn () => $customer->update(['stage' => CustomerStage::Lead]));
        expect($customer->refresh()->converted_at)->toBeNull();
    });

    it('shows in the bell in the reader’s language', function (string $locale, string $body) {
        [, , , $chat] = leadChat();
        app()->setLocale($locale);
        $item = app(NotificationPresenter::class)->present('1', (new LeadNotification($chat, 'dyeing'))->toArray(new User), null, now());

        expect($item['kind'])->toBe('lead')
            ->and($item['body'])->toBe($body)
            ->and($item['url'])->toBe(route('inbox.show', $chat->id));
    })->with(['english' => ['en', 'Hot lead: dyeing'], 'georgian' => ['ka', 'ცხელი ლიდი: dyeing']]);
});

describe('a buyer’s message', function () {
    beforeEach(function () {
        Queue::fake([AnswerChatAutomatically::class]);
        Http::fake(['graph.facebook.com/*' => Http::response(['name' => 'Nino', 'username' => 'nino.b_92'])]);
    });

    it('is read for clear words when no AI answers', function (string $text, ?string $level) {
        expect(leadFromMessage($text)?->lead_level?->value)->toBe($level);
    })->with([
        'georgian booking' => ['ხვალ ჩამწერეთ', 'hot'],
        'latin buying' => ['shevukvetav am kabas', 'hot'],
        'english buying' => ['I want to order the black one', 'hot'],
        'russian booking' => ['Запишите меня на пятницу', 'hot'],
        'georgian price' => ['რა ღირს ეს?', 'warm'],
        'latin price' => ['gamarjoba ra girs', 'warm'],
        'english availability' => ['is it in stock?', 'warm'],
        'russian price' => ['сколько стоит?', 'warm'],
        'only a greeting' => ['გამარჯობა', null],
        'thanks' => ['მადლობა', null],
        'a job seeker' => ['გამარჯობა, ვაკანსია გაქვთ?', null],
        'a job seeker with a number' => ['looking for a job, call me 599 12 34 56', null],
        'not buying' => ['არ ვიყიდი', null],
    ]);

    it('makes them hot with a phone number, whether the AI is on or off', function (bool $aiOn) {
        expect(leadFromMessage('ჩემი ნომერია 599 12 34 56', $aiOn)->lead_level)->toBe(LeadLevel::Hot);
        Notification::assertSentTimes(LeadNotification::class, 1);
    })->with(['AI off' => false, 'AI on' => true]);

    it('leaves the words to the AI when it is going to answer', function () {
        expect(leadFromMessage('რა ღირს ეს?', aiOn: true)->lead_level)->toBeNull();
    });

    it('is not read when the shop itself wrote it', function () {
        expect(leadFromMessage('დაგვირეკეთ 599 12 34 56, რა ღირს', echo: true)?->lead_level)->toBeNull();
    });
});

describe('the inbox', function () {
    beforeEach(function () {
        [$this->owner, $this->shop] = ownerWithShop();
        $shop = $this->shop;
        $this->chats = inShop($shop, function () use ($shop): array {
            $make = fn (Customer $customer, ChatStatus $status = ChatStatus::Open): ChatConversation => ChatConversation::factory()->create(['shop_id' => $shop->id, 'customer_id' => $customer->id, 'status' => $status, 'intent' => 'price']);

            return [
                'hot' => $make(Customer::factory()->hot('wants a dress')->create(['shop_id' => $shop->id])),
                'warm' => $make(Customer::factory()->warm()->create(['shop_id' => $shop->id])),
                'plain' => $make(Customer::factory()->lead()->create(['shop_id' => $shop->id])),
                'client' => $make(Customer::factory()->create(['shop_id' => $shop->id])),
                'handled' => $make(Customer::factory()->hot()->create(['shop_id' => $shop->id]), ChatStatus::Done),
            ];
        });
        $this->actingAs($this->owner);
    });

    it('shows where each person stands', function () {
        $chats = $this->chats;

        $this->get(route('inbox.index', ['section' => 'questions']))
            ->assertInertia(fn (Assert $page) => $page->where('conversations.data', function ($rows) use ($chats): bool {
                $byId = collect($rows)->pluck('leadStatus', 'id');

                return $byId[$chats['hot']->id] === 'hot' && $byId[$chats['warm']->id] === 'warm' && $byId[$chats['plain']->id] === null && $byId[$chats['client']->id] === 'customer';
            }));
    });

    it('filters by hot or warm within the open section, and leaves the section counts alone', function (string $lead) {
        $this->get(route('inbox.index', ['section' => 'questions', 'lead' => $lead]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('conversations.data', 1)
                ->where('conversations.data.0.id', $this->chats[$lead]->id)
                ->where('filters.lead', $lead)
                ->where('leadCounts', ['hot' => 1, 'warm' => 1])
                ->where('counts.questions', 4)
                ->where('counts.done', 1));
    })->with(['hot', 'warm']);

    it('shows the reason on the chat page and lets the team set the level', function () {
        $chat = $this->chats['hot'];

        $this->get(route('inbox.show', $chat->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('conversation.leadStatus', 'hot')
                ->where('conversation.customer.leadReason', 'wants a dress'));

        $this->post(route('inbox.lead', $chat->id), ['level' => 'warm'])->assertRedirect();

        $customer = inShop($this->shop, fn () => Customer::query()->findOrFail($chat->customer_id));
        expect($customer->lead_level)->toBe(LeadLevel::Warm)->and($customer->lead_by_person)->toBeTrue();
    });

    it('refuses a level that does not exist and a chat of another business', function () {
        [, , $otherCustomer, $otherChat] = leadChat();

        $this->post(route('inbox.lead', $this->chats['hot']->id), ['level' => 'boiling'])->assertSessionHasErrors('level');
        $this->post(route('inbox.lead', $otherChat->id), ['level' => 'hot'])->assertNotFound();

        expect($otherCustomer->refresh()->lead_level)->toBeNull();
    });

    it('keeps out staff without chats', function () {
        $this->actingAs(staffWith($this->shop, ['chats' => false]))
            ->post(route('inbox.lead', $this->chats['hot']->id), ['level' => 'hot'])
            ->assertForbidden();
    });
});
