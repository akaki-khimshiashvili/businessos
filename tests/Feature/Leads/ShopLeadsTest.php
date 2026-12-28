<?php

use App\Enums\CustomerStage;
use App\Enums\LeadLevel;
use App\Enums\LeadSignal;
use App\Enums\LeadStage;
use App\Enums\OrderStatus;
use App\Enums\ShopType;
use App\Jobs\AnswerChatAutomatically;
use App\Jobs\ProcessMetaWebhook;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Notifications\LeadNotification;
use App\Services\Chat\LeadScoring;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/*
| How an online shop's leads live: judged as buyers write, cooled by their silence but not the shop's, ended by an order,
| and shown on Customers → Leads.
*/

beforeEach(function () {
    Notification::fake();
    Queue::fake([AnswerChatAutomatically::class]);
    Http::fake(['graph.facebook.com/*' => Http::response(['name' => 'Nino', 'username' => 'nino.b_92'])]);
    $this->travelTo('2026-12-01 10:00:00');
    [$this->owner, $this->shop] = ownerWithShop();
    $this->shop->update(['settings' => ['type' => 'clothing']]);
    $this->connection = ChannelConnection::factory()->create(['shop_id' => $this->shop->id]);
});

function leadDm(string $text, bool $fromShop = false, string $buyerId = 'igsid-7'): void
{
    $connection = test()->connection;
    [$buyer, $account] = [['id' => $buyerId], ['id' => $connection->external_id]];

    ProcessMetaWebhook::dispatchSync(['object' => 'instagram', 'entry' => [['id' => $connection->external_id, 'messaging' => [[
        'sender' => $fromShop ? $account : $buyer, 'recipient' => $fromShop ? $buyer : $account, 'timestamp' => now()->getTimestampMs(),
        'message' => ['mid' => 'm_'.fake()->uuid(), 'text' => $text, ...($fromShop ? ['is_echo' => true] : [])],
    ]]]]]);
}

function openLeadNow(): ?Lead
{
    return inShop(test()->shop, fn () => Lead::query()->where('is_current', true)->with('customer')->first());
}

function coolLeads(): void
{
    test()->artisan('leads:refresh')->assertSuccessful();
}

function leadOrder(Customer $customer, ?string $at = null): Order
{
    return inShop(test()->shop, fn () => Order::factory()->create([
        'shop_id' => test()->shop->id, 'customer_id' => $customer->id, 'status' => OrderStatus::Delivered, ...($at !== null ? ['created_at' => $at] : []),
    ]));
}

describe('as they write', function () {
    it('goes from cold to hot, and tells the team once', function () {
        leadDm('ფასი?');
        expect(openLeadNow()->level)->toBe(LeadLevel::Cold)->and(openLeadNow()->customer->leadStatus())->toBe('cold');

        leadDm('ზომა M გაქვთ? მიტანა?');
        expect(openLeadNow()->level)->toBe(LeadLevel::Warm)->and(openLeadNow()->trend)->toBe('up');
        Notification::assertNotSentTo($this->owner, LeadNotification::class);

        leadDm('ავიღებ, რა ანგარიშზე ჩავრიცხო?');
        leadDm('599 12 34 56');
        expect(openLeadNow()->level)->toBe(LeadLevel::Hot)
            ->and(openLeadNow()->stage)->toBe(LeadStage::Details)
            ->and(openLeadNow()->customer->lead_level)->toBe(LeadLevel::Hot);
        Notification::assertSentToTimes($this->owner, LeadNotification::class, 1);
    });

    it('falls when they say no', function () {
        leadDm('ზომა M გაქვთ? მიტანა? ფასი?');
        leadDm('აღარ მინდა');

        expect(openLeadNow()->level)->toBe(LeadLevel::Cold)->and(openLeadNow()->dropped)->toBeTrue()->and(openLeadNow()->trend)->toBe('down');
    });

    it('leaves the alert to the AI assistant while it answers', function () {
        $this->shop->update(['settings' => ['type' => 'clothing', 'ai_replies' => true]]);
        leadDm('შევუკვეთავ, რა ანგარიშზე ჩავრიცხო?');
        Notification::assertNotSentTo($this->owner, LeadNotification::class);

        inShop($this->shop, fn () => app(LeadScoring::class)->fromAssistant(ChatConversation::query()->firstOrFail(), ['level' => LeadLevel::Hot, 'reason' => 'შავი კაბა', 'signals' => ['wants_to_order']]));
        Notification::assertSentToTimes($this->owner, LeadNotification::class, 1);
        expect(openLeadNow()->customer->lead_reason)->toBe('შავი კაბა');
    });

    it('adds what only the AI understood, and ignores what it may not say', function () {
        leadDm('აბა ესეც იყოს რა');
        inShop($this->shop, fn () => app(LeadScoring::class)->fromAssistant(ChatConversation::query()->firstOrFail(), ['level' => LeadLevel::Hot, 'reason' => null, 'signals' => ['wants_to_order', 'asks_payment', 'gave_phone', 'nonsense']]));

        expect(array_keys(openLeadNow()->signals))->toEqualCanonicalizing(['wants_to_order', 'asks_payment'])->and(openLeadNow()->level)->toBe(LeadLevel::Hot);
    });

    it('does not take a question about an order they already have for a wish to buy', function () {
        leadDm('სად არის ჩანთა, როდის მოვა?');
        $before = openLeadNow()->score;

        inShop($this->shop, function () {
            $conversation = ChatConversation::query()->firstOrFail();
            $conversation->forceFill(['extracted' => ['items' => [['productId' => 1, 'size' => 'M', 'color' => null]], 'address' => 'ჭავჭავაძის 5']])->save();
            app(LeadScoring::class)->fromAssistant($conversation, ['level' => LeadLevel::None, 'reason' => null, 'signals' => ['asks_delivery', 'asks_payment']]);
        });

        expect(openLeadNow()->score)->toBe($before)->and(openLeadNow()->level)->toBe(LeadLevel::Cold);
    });

    it('keeps the buyer’s words out of the lead', function () {
        leadDm('შევუკვეთავ, ჩემი ნომერია 599 12 34 56');

        expect(json_encode(openLeadNow()->getAttributes(), JSON_UNESCAPED_UNICODE))->not->toContain('599')->not->toContain('შევუკვეთავ');
    });
});

describe('what the shop sells', function () {
    it('reads the words of every kind of goods the shop sells', function () {
        $this->shop->update(['settings' => ['type' => 'clothing', 'types' => ['clothing', 'cosmetics']]]);
        leadDm('რამდენი მლ არის? ვარგისიანობის ვადა?');

        expect(array_keys(openLeadNow()->signals))->toEqualCanonicalizing(['asks_size', 'asks_details']);
    });

    it('gives a buyer of furniture longer to decide than a buyer of a cake', function (string $type, bool $sameLead, array $quiet) {
        $this->shop->update(['settings' => ['type' => $type]]);
        leadDm('ეს შევუკვეთო? მიტანა რა ღირს?');
        leadDm('10 ლარი', fromShop: true);
        $first = openLeadNow()->id;

        $this->travel(2)->days();
        $this->actingAs($this->owner);
        expect(leadsListed('quiet'))->toHaveCount($quiet[0]);

        $this->travel(10)->days();
        expect(leadsListed('quiet'))->toHaveCount($quiet[1]);

        leadDm('მიტანა როდის იქნება?');
        expect(openLeadNow()->id === $first)->toBe($sameLead);
    })->with([
        'food' => ['food', false, [1, 1]],
        'home' => ['home', true, [0, 1]],
    ]);

    it('says a product is chosen once its option is known, or it has none', function (int $options, ?string $size, string $signal) {
        $this->shop->update(['settings' => ['type' => 'electronics']]);
        leadDm('ფასი?');

        inShop($this->shop, function () use ($options, $size) {
            $product = Product::factory()->create(['shop_id' => $this->shop->id]);
            foreach (range(1, $options) as $number) {
                ProductVariant::factory()->create(['product_id' => $product->id, 'size' => "{$number}28 GB", 'color' => null]);
            }
            $conversation = ChatConversation::query()->firstOrFail();
            $conversation->forceFill(['extracted' => ['items' => [['productId' => $product->id, 'size' => $size, 'color' => null]]]])->save();
            app(LeadScoring::class)->fromAssistant($conversation, ['level' => LeadLevel::Warm, 'reason' => null, 'signals' => ['asks_price']]);
        });

        expect(openLeadNow()->signals)->toHaveKey($signal);
    })->with([
        'one option' => [1, null, 'chose_product'],
        'two, none picked' => [2, null, 'named_product'],
        'two, one picked' => [2, '128 GB', 'chose_product'],
    ]);

    it('names what they asked about in words that fit the shop', function () {
        $this->shop->update(['settings' => ['type' => 'home']]);
        leadDm('სიგანე რამდენია? განვადება გაქვთ?');
        inShop($this->shop, fn () => Customer::query()->update(['lead_reason' => null]));

        $this->actingAs($this->owner)->get(route('customers.leads'))
            ->assertInertia(fn (Assert $page) => $page->where('leads.data.0.reason', implode(' · ', [__('Asked about instalments'), __('Asked about a product'), __('Asked about the dimensions')])));
    });

    it('puts sample buyers in any kind of shop', function (string $type) {
        $this->shop->update(['settings' => ['type' => $type]]);
        inShop($this->shop, fn () => ProductVariant::factory()->create(['product_id' => Product::factory()->create(['shop_id' => $this->shop->id, 'is_active' => true])->id]));

        $this->artisan('demo:leads', ['shop' => $this->shop->id])->assertSuccessful();

        $levels = inShop($this->shop, fn () => Lead::query()->where('is_current', true)->pluck('level')->countBy(fn (LeadLevel $level): string => $level->value));
        expect($levels->keys()->all())->toEqualCanonicalizing(['hot', 'warm', 'cold']);
    })->with(ShopType::values());
});

describe('as time passes', function () {
    it('cools a buyer the shop answered', function () {
        leadDm('ავიღებ, რა ანგარიშზე ჩავრიცხო?');
        leadDm('აი ანგარიში', fromShop: true);

        $this->travel(4)->days();
        coolLeads();
        expect(openLeadNow()->level)->toBe(LeadLevel::Warm)->and(openLeadNow()->trend)->toBe('down');

        $this->travel(12)->days();
        coolLeads();
        expect(openLeadNow()->level)->toBe(LeadLevel::Cold)->and(openLeadNow()->customer->lead_level)->toBe(LeadLevel::Cold);
    });

    it('does not cool a buyer who waits for the shop, also once answered', function () {
        leadDm('ავიღებ, რა ანგარიშზე ჩავრიცხო?');
        $this->travel(4)->days();
        coolLeads();
        expect(openLeadNow()->level)->toBe(LeadLevel::Hot)->and(openLeadNow()->waiting_since)->not->toBeNull();

        leadDm('აი ანგარიში', fromShop: true);
        coolLeads();
        expect(openLeadNow()->level)->toBe(LeadLevel::Hot)
            ->and(openLeadNow()->waiting_since)->toBeNull()
            ->and(openLeadNow()->longest_wait)->toBe(4 * 24 * 60);
    });

    it('does not wait for an answer to "thanks"', function () {
        leadDm('ფასი?');
        leadDm('50 ლარი', fromShop: true);
        leadDm('მადლობა ❤️');

        expect(openLeadNow()->waiting_since)->toBeNull();
    });

    it('stops waiting once the chat is long gone', function () {
        leadDm('ფასი? მიტანა? ზომა?');
        $this->travel(8)->days();
        coolLeads();

        expect(openLeadNow()->waiting_since)->toBeNull()->and(openLeadNow()->level)->toBe(LeadLevel::Cold);
    });

    it('starts again after a week of silence', function () {
        leadDm('შევუკვეთავ, რა ანგარიშზე ჩავრიცხო?');
        $this->travel(8)->days();
        leadDm('ფასი?');

        expect(openLeadNow()->level)->toBe(LeadLevel::Cold)->and(inShop($this->shop, fn () => Lead::query()->count()))->toBe(2);
    });
});

describe('the team’s choice', function () {
    it('stays until the next request', function () {
        leadDm('ფასი?');
        inShop($this->shop, fn () => app(LeadScoring::class)->setByPerson(openLeadNow()->customer, LeadLevel::Hot));
        leadDm('აღარ მინდა');
        $this->travel(3)->days();
        coolLeads();
        expect(openLeadNow()->level)->toBe(LeadLevel::Hot)->and(openLeadNow()->customer->lead_level)->toBe(LeadLevel::Hot);

        $this->travel(8)->days();
        leadDm('ფასი?');
        expect(openLeadNow()->level)->toBe(LeadLevel::Cold)->and(openLeadNow()->customer->lead_by_person)->toBeFalse();
    });
});

describe('an order', function () {
    it('ends the lead, and thanks does not start another', function () {
        leadDm('შევუკვეთავ M ზომას');
        $lead = openLeadNow();
        $this->travel(5)->minutes();
        $order = leadOrder($lead->customer);
        inShop($this->shop, fn () => $lead->customer->update(['stage' => CustomerStage::Customer]));
        $this->travel(1)->minutes();
        leadDm('მადლობა');

        $lead = inShop($this->shop, fn () => $lead->refresh());
        expect($lead->stage)->toBe(LeadStage::Ordered)
            ->and($lead->order_id)->toBe($order->id)
            ->and(inShop($this->shop, fn () => Lead::query()->count()))->toBe(1);

        $this->travel(2)->days();
        leadDm('კიდევ ერთი მინდა შევიძინო, ზომა L');
        expect(openLeadNow()->id)->not->toBe($lead->id)->and(openLeadNow()->has(LeadSignal::BoughtBefore))->toBeTrue();
    });
});

describe('the Leads page', function () {
    function leadsListed(string $list, array $query = []): array
    {
        $names = [];
        test()->actingAs(test()->owner)->get(route('customers.leads', ['list' => $list, ...$query]))->assertOk()
            ->assertInertia(function (Assert $page) use (&$names): void {
                $page->component('Customers/Leads');
                $names = collect($page->toArray()['props']['leads']['data'])->pluck('name')->all();
            });

        return $names;
    }

    function leadCalled(string $name, int $score, LeadLevel $level, array $lead = [], array $customer = []): Lead
    {
        $shop = test()->shop;

        return inShop($shop, function () use ($shop, $name, $score, $level, $lead, $customer): Lead {
            $person = Customer::factory()->lead()->create(['shop_id' => $shop->id, 'name' => $name, ...$customer]);

            return Lead::factory()->scored($score, $level)->create(['shop_id' => $shop->id, 'customer_id' => $person->id, ...$lead]);
        });
    }

    it('orders new leads by likelihood, then by who waits longest', function () {
        leadCalled('warm', 40, LeadLevel::Warm);
        leadCalled('hot, answered', 70, LeadLevel::Hot);
        leadCalled('hot, waits', 70, LeadLevel::Hot, ['waiting_since' => now()->subHours(3)]);
        leadCalled('cold', 8, LeadLevel::Cold);
        leadCalled('not a lead', 0, LeadLevel::None);

        expect(leadsListed('new'))->toBe(['hot, waits', 'hot, answered', 'warm', 'cold'])->and(leadsListed('new', ['level' => 'hot']))->toBe(['hot, waits', 'hot, answered']);
    });

    it('puts each person in one list', function () {
        $buyer = ['stage' => CustomerStage::Customer];
        leadCalled('new', 40, LeadLevel::Warm);
        leadCalled('quiet', 20, LeadLevel::Cold, ['peak_score' => 65, 'last_buyer_at' => now()->subDays(4), 'signals' => ['too_expensive' => ['at' => now()->subDays(4)->toIso8601String()]]]);
        leadCalled('never interested', 4, LeadLevel::Cold, ['last_buyer_at' => now()->subDays(4)]);
        leadCalled('returning', 50, LeadLevel::Warm, customer: $buyer);
        leadCalled('ordered', 90, LeadLevel::Hot, ['ordered_at' => now()], $buyer);

        expect(leadsListed('new'))->toBe(['new', 'never interested'])->and(leadsListed('returning'))->toBe(['returning'])->and(leadsListed('quiet'))->toBe(['quiet']);

        $this->get(route('customers.leads', ['list' => 'quiet']))->assertInertia(fn (Assert $page) => $page
            ->where('counts', ['new' => 2, 'returning' => 1, 'quiet' => 1])
            ->where('leads.data.0.stopReason', 'the price')
            ->missing('leads.data.0.score'));
    });

    it('shows a buyer who usually orders by now, before they write', function () {
        $regular = inShop($this->shop, fn () => Customer::factory()->create(['shop_id' => $this->shop->id, 'name' => 'regular']));
        $recent = inShop($this->shop, fn () => Customer::factory()->create(['shop_id' => $this->shop->id, 'name' => 'just ordered']));
        foreach (['2026-08-23 10:00:00', '2026-09-27 10:00:00', '2026-10-29 10:00:00'] as $at) {
            leadOrder($regular, $at);
        }
        foreach (['2026-10-25 10:00:00', '2026-11-29 10:00:00'] as $at) {
            leadOrder($recent, $at);
        }

        expect(leadsListed('returning'))->toBe(['regular']);
        $this->get(route('customers.leads', ['list' => 'returning']))->assertInertia(fn (Assert $page) => $page
            ->where('leads.data.0.level', null)->where('leads.data.0.due', 'Usually orders every 5 weeks')->etc());
    });

    it('is for this shop’s people with access to customers', function () {
        leadCalled('mine', 40, LeadLevel::Warm);
        [$other] = ownerWithShop();

        $this->actingAs($other)->get(route('customers.leads'))->assertInertia(fn (Assert $page) => $page->where('total', 0));
        $this->actingAs(staffWith($this->shop, ['customers' => false]))->get(route('customers.leads'))->assertForbidden();
    });
});

it('reads the chats kept from before, and cools people whose chat is gone', function () {
    inShop($this->shop, function (): void {
        $ids = ['shop_id' => $this->shop->id];
        ChatConversation::factory()->create([...$ids, 'customer_id' => Customer::factory()->hot()->create([...$ids, 'name' => 'chat'])->id, 'last_message_at' => now()->subDays(6), 'messages' => [['author' => 'n', 'fromShop' => false, 'text' => 'ფასი? ზომა? მიტანა?', 'time' => null], ['author' => 's', 'fromShop' => true, 'text' => '50 ლარი', 'time' => null]]]);
        Customer::factory()->hot()->create([...$ids, 'name' => 'gone']);
    });

    $this->artisan('leads:refresh', ['--rebuild' => true])->assertSuccessful();

    expect(inShop($this->shop, fn () => Customer::query()->pluck('lead_level', 'name')->map->value->all()))->toEqual(['chat' => 'cold', 'gone' => 'cold'])
        ->and(openLeadNow()->score)->toBeLessThan(25)
        ->and(openLeadNow()->peak_score)->toBeGreaterThanOrEqual(25);
    Notification::assertNothingSent();
});
