<?php

use App\Enums\HandoffReason;
use App\Models\AiUsage;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Product;
use App\Services\Assistant\AssistantDecision;
use App\Services\Assistant\AssistantMessage;
use App\Services\Assistant\ChatAssistant;
use App\Services\Booking\ClinicNotifier;
use App\Services\Booking\SilentClinicNotifier;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Notification::fake();
    [$this->owner, $this->shop] = ownerWithShop();

    $this->assistant = new class implements ChatAssistant
    {
        /** @var list<Closure> What each call does, in order; the last one repeats. */
        public array $answers = [];

        /** @var list<list<array<string, mixed>>> The messages the assistant was given, per call. */
        public array $saw = [];

        public ?ChatConversation $conversation = null;

        public function decide(ChatConversation $conversation): AssistantDecision
        {
            $this->saw[] = $conversation->messages;
            $this->conversation = $conversation;
            $answer = count($this->answers) > 1 ? array_shift($this->answers) : ($this->answers[0] ?? fn () => AssistantDecision::answer('კი, გვაქვს.'));

            return $answer($conversation);
        }
    };

    app()->instance(ChatAssistant::class, $this->assistant);
    $this->actingAs($this->owner);
    $this->say = fn (string $text = 'გამარჯობა, კაბა გაქვთ?') => $this->post(route('settings.ai.test.store'), ['text' => $text]);
});

it('answers with the production assistant and the same message a buyer would get', function () {
    ($this->say)();

    $expected = inShop($this->shop, fn () => app(AssistantMessage::class)->compose(
        new ChatConversation(['messages' => [['author' => null, 'fromShop' => false, 'text' => 'გამარჯობა, კაბა გაქვთ?', 'time' => null]], 'request_from' => 0, 'language' => 'ka']),
        $this->shop,
        AssistantDecision::answer('კი, გვაქვს.'),
    ));

    $this->get(route('settings.ai.test'))->assertInertia(fn (Assert $page) => $page
        ->component('Settings/AiTest')
        ->has('messages', 2)
        ->where('messages.0.text', 'გამარჯობა, კაბა გაქვთ?')
        ->where('messages.1.fromShop', true)
        ->where('messages.1.text', $expected)
        ->where('left', 19)
        ->where('limit', 20));
});

it('remembers the conversation, so the assistant sees what was said before', function () {
    ($this->say)('კაბა გაქვთ?');
    ($this->say)('M ზომა?');

    expect($this->assistant->saw[1])->toHaveCount(3)
        ->and($this->assistant->saw[1][1])->toMatchArray(['fromShop' => true, 'byAssistant' => true])
        ->and($this->assistant->saw[1][2]['text'])->toBe('M ზომა?');
});

it('introduces the assistant once, like in a real chat', function () {
    ($this->say)();
    ($this->say)();

    $this->get(route('settings.ai.test'))->assertInertia(fn (Assert $page) => $page
        ->where('messages.1.text', fn (string $text) => str_contains($text, $this->shop->name))
        ->where('messages.3.text', 'კი, გვაქვს.'));
});

it('leaves nothing behind: no chat in the inbox, nothing the assistant wrote to the database, nobody notified', function () {
    $this->assistant->answers = [function (ChatConversation $conversation) {
        Customer::factory()->create(['shop_id' => $conversation->shop_id]);

        return AssistantDecision::handOff(HandoffReason::Requested);
    }];

    ($this->say)('operator');

    expect(ChatConversation::withoutGlobalScopes()->count())->toBe(0)
        ->and(Customer::withoutGlobalScopes()->count())->toBe(0);
    Notification::assertNothingSent();
});

it('gives the assistant a notifier that tells nobody about a booking, only while testing', function () {
    $during = null;
    $this->assistant->answers = [function () use (&$during) {
        $during = app(ClinicNotifier::class);

        return AssistantDecision::answer('ჩაგწერეთ.');
    }];

    ($this->say)();

    expect($during)->toBeInstanceOf(SilentClinicNotifier::class)
        ->and(app(ClinicNotifier::class))->not->toBeInstanceOf(SilentClinicNotifier::class);
});

it('keeps the record of what the AI calls cost', function () {
    $this->assistant->answers = [function (ChatConversation $conversation) {
        AiUsage::factory()->create(['shop_id' => $conversation->shop_id, 'chat_conversation_id' => $conversation->id, 'cost_micro_usd' => 1234]);

        return AssistantDecision::answer('კი.');
    }];

    ($this->say)();

    expect(AiUsage::query()->sole())
        ->cost_micro_usd->toBe(1234)
        ->chat_conversation_id->toBeNull();
});

it('shows why it would hand over and the order it understood', function () {
    $this->assistant->answers = [fn () => new AssistantDecision('ჯამი 125 ₾.', HandoffReason::OrderReady, order: [
        'phone' => '599123456', 'city' => 'თბილისი', 'address' => 'ჭავჭავაძის 12', 'delivery' => 'courier', 'payment' => 'cod',
        'items' => [['productId' => 1, 'name' => 'შავი კაბა', 'size' => 'M', 'color' => null, 'quantity' => 2]],
    ])];

    ($this->say)('ავიღებ');

    $this->get(route('settings.ai.test'))->assertInertia(fn (Assert $page) => $page
        ->where('messages.1.debug.handoff', __('Order ready to confirm'))
        ->where('messages.1.debug.order.items', ['შავი კაბა · M · ×2'])
        ->where('messages.1.debug.order.phone', '599123456'));

    // As in a real chat, the next message is answered knowing the order is already with the team.
    ($this->say)('როდის მოვა?');

    expect($this->assistant->conversation->handoff_reason)->toBe(HandoffReason::OrderReady)
        ->and($this->assistant->conversation->extracted['phone'])->toBe('599123456');
});

it('shows the product photos the assistant would send', function () {
    $product = inShop($this->shop, fn () => Product::factory()->create(['shop_id' => $this->shop->id, 'image_path' => 'products/a.jpg']));
    $this->assistant->answers = [fn () => new AssistantDecision('აი ფოტო.', photos: [$product->id])];

    ($this->say)('ფოტო?');

    $this->get(route('settings.ai.test'))->assertInertia(fn (Assert $page) => $page->has('messages.1.photos', 1));
});

it('works before the owner has switched the assistant on', function () {
    $this->shop->update(['settings' => [...($this->shop->settings ?? []), 'ai_replies' => false]]);

    ($this->say)();

    expect($this->assistant->saw)->toHaveCount(1);
});

it('starts over when asked, without giving messages back', function () {
    ($this->say)();

    $this->delete(route('settings.ai.test.destroy'));

    $this->get(route('settings.ai.test'))->assertInertia(fn (Assert $page) => $page->has('messages', 0)->where('left', 19));
});

describe('the daily limit', function () {
    beforeEach(function () {
        config(['businessos.assistant.test_messages_per_day' => 3]);
        $this->shop->forceFill(['timezone' => 'Asia/Tbilisi'])->save();
        $this->travelTo('2026-12-17T08:00:00+00:00');
    });

    it('stops answering once it is used up', function () {
        foreach (range(1, 5) as $i) {
            ($this->say)();
        }

        expect($this->assistant->saw)->toHaveCount(3);
        $this->get(route('settings.ai.test'))->assertInertia(fn (Assert $page) => $page->has('messages', 6)->where('left', 0));
    });

    it('is per shop', function () {
        foreach (range(1, 3) as $i) {
            ($this->say)();
        }

        [$otherOwner] = ownerWithShop();

        $this->actingAs($otherOwner)->get(route('settings.ai.test'))->assertInertia(fn (Assert $page) => $page->where('left', 3)->has('messages', 0));
    });

    it('starts again at the shop’s own midnight', function () {
        foreach (range(1, 3) as $i) {
            ($this->say)();
        }

        $this->travelTo('2026-12-17T19:59:00+00:00');
        $this->get(route('settings.ai.test'))->assertInertia(fn (Assert $page) => $page->where('left', 0));

        $this->travelTo('2026-12-17T20:01:00+00:00');
        $this->get(route('settings.ai.test'))->assertInertia(fn (Assert $page) => $page->where('left', 3));
    });

    it('does not count a message the assistant failed to answer', function () {
        $this->assistant->answers = [fn () => throw new RuntimeException('boom')];

        ($this->say)();

        $this->get(route('settings.ai.test'))->assertInertia(fn (Assert $page) => $page->where('left', 3)->has('messages', 0));
    });
});

it('refuses an empty or very long message without using one up', function (string $text) {
    ($this->say)($text)->assertSessionHasErrors('text');

    expect($this->assistant->saw)->toBeEmpty();
})->with(['', str_repeat('ა', 1001)]);

it('is for the owner only', function () {
    $this->actingAs(staffOf($this->shop));

    $this->get(route('settings.ai.test'))->assertForbidden();
    ($this->say)()->assertForbidden();
    $this->delete(route('settings.ai.test.destroy'))->assertForbidden();
});

it('does not ask how it can help in front of an answer', function (string $reply, string $sent) {
    expect(AssistantMessage::withoutOfferToHelp($reply))->toBe($sent);
})->with([
    'Georgian with a greeting' => ['გამარჯობა! რით შემიძლია დაგეხმაროთ? BusinessOS არის აპი.', 'გამარჯობა! BusinessOS არის აპი.'],
    'Georgian without one' => ['რით შემიძლია დაგეხმაროთ? მიტანა 5 ₾-ია.', 'მიტანა 5 ₾-ია.'],
    'on two lines' => ["სალამი!\nროგორ შემიძლია დაგეხმაროთ? 😊\nკი, გვაქვს.", "სალამი!\nკი, გვაქვს."],
    'English' => ['Hi! How can I help you today? Delivery is 5 ₾.', 'Hi! Delivery is 5 ₾.'],
    'Russian' => ['Здравствуйте! Чем могу помочь? Доставка 5 ₾.', 'Здравствуйте! Доставка 5 ₾.'],
    'only a greeting back stays' => ['გამარჯობა! რით შემიძლია დაგეხმაროთ?', 'გამარჯობა! რით შემიძლია დაგეხმაროთ?'],
    'only a greeting back, with an emoji, stays' => ['Hi! How can I help? 😊', 'Hi! How can I help? 😊'],
    'an answer is untouched' => ['კი, გვაქვს შავი კაბა.', 'კი, გვაქვს შავი კაბა.'],
    'help mentioned later is untouched' => ['მიტანა 5 ₾-ია. კიდევ რით შემიძლია დაგეხმაროთ?', 'მიტანა 5 ₾-ია. კიდევ რით შემიძლია დაგეხმაროთ?'],
]);
