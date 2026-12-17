<?php

use App\Enums\ChannelProvider;
use App\Enums\HandoffReason;
use App\Models\AccountPost;
use App\Models\AiUsage;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Product;
use App\Services\Assistant\AssistantDecision;
use App\Services\Assistant\AssistantMessage;
use App\Services\Assistant\ChatAssistant;
use App\Services\Booking\ClinicNotifier;
use App\Services\Booking\SilentClinicNotifier;
use App\Services\Catalog\ProductPhotoMatcher;
use App\Services\Catalog\ProductPhotoReader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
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

describe('photos and shared posts', function () {
    beforeEach(function () {
        Storage::fake(config('filesystems.default'));
        $this->product = inShop($this->shop, fn () => Product::factory()->create(['shop_id' => $this->shop->id, 'name' => 'შავი ჰუდი']));
        $this->send = fn (array $data) => $this->post(route('settings.ai.test.store'), $data);
    });

    it('looks at a buyer’s photo like a real message and tells the assistant what it is', function () {
        $reader = Mockery::mock(ProductPhotoReader::class, [app(ProductPhotoMatcher::class)])->makePartial();
        $reader->shouldReceive('read')->once()->andReturn(['productIds' => [$this->product->id], 'seen' => 'A black hoodie.', 'items' => []]);
        app()->instance(ProductPhotoReader::class, $reader);

        ($this->send)(['text' => 'ეს გაქვთ?', 'photos' => [UploadedFile::fake()->image('hoodie.jpg', 400, 500)]])->assertSessionHasNoErrors();

        expect($this->assistant->saw[0][0])->toMatchArray(['attachment' => 'image', 'productIds' => [$this->product->id], 'matchedBy' => 'photo', 'seen' => 'A black hoodie.']);
        $this->get(route('settings.ai.test'))->assertInertia(fn (Assert $page) => $page
            ->has('messages.0.photos', 1)
            ->where('messages.1.debug.recognised.products', ['შავი ჰუდი'])
            ->where('messages.1.debug.recognised.seen', 'A black hoodie.'));
    });

    it('takes a photo without any words', function () {
        ($this->send)(['photos' => [UploadedFile::fake()->image('a.png', 300, 300)]])->assertSessionHasNoErrors();

        expect($this->assistant->saw)->toHaveCount(1)
            ->and($this->assistant->saw[0][0]['text'])->toBe('');
    });

    it('shares one of the business’s posts, with its caption and the product on it', function () {
        [$connection, $postId] = inShop($this->shop, function () {
            $connection = ChannelConnection::factory()->create(['shop_id' => $this->shop->id, 'provider' => ChannelProvider::Instagram, 'is_demo' => true]);
            Storage::disk(config('filesystems.default'))->put('posts/hoodie.jpg', UploadedFile::fake()->image('p.jpg', 400, 500)->getContent());
            $post = Post::factory()->create(['shop_id' => $this->shop->id, 'caption' => 'ახალი ჰუდი, 95 ₾', 'media' => [['path' => 'posts/hoodie.jpg', 'width' => 400, 'height' => 500, 'productIds' => [$this->product->id]]]]);
            PostTarget::factory()->create(['post_id' => $post->id, 'channel_connection_id' => $connection->id, 'provider' => ChannelProvider::Instagram, 'status' => PostTarget::PUBLISHED, 'external_id' => 'demo-hoodie', 'published_at' => now()]);

            return [$connection, 'demo-hoodie'];
        });

        ($this->send)(['text' => 'რა ღირს?', 'post' => $postId, 'account' => $connection->id])->assertSessionHasNoErrors();

        $message = $this->assistant->saw[0][0];

        expect($message)->toMatchArray(['productIds' => [$this->product->id], 'matchedBy' => 'post'])
            ->and($message['context'])->toMatchArray(['kind' => 'post_share', 'own' => true, 'caption' => 'ახალი ჰუდი, 95 ₾'])
            ->and(AccountPost::withoutGlobalScopes()->count())->toBe(0);
        $this->get(route('settings.ai.test'))->assertInertia(fn (Assert $page) => $page
            ->has('messages.0.photos', 1)
            ->where('messages.0.post.caption', 'ახალი ჰუდი, 95 ₾')
            ->where('messages.1.debug.recognised.products', ['შავი ჰუდი']));
    });

    it('cannot share a post from another business’s account', function () {
        [, $otherShop] = ownerWithShop();
        $connection = inShop($otherShop, fn () => ChannelConnection::factory()->create(['shop_id' => $otherShop->id, 'is_demo' => true]));

        ($this->send)(['post' => 'x', 'account' => $connection->id])->assertNotFound();

        expect($this->assistant->saw)->toBeEmpty();
    });

    it('refuses a file that is not a photo, and more than three photos', function () {
        ($this->send)(['photos' => [UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')]])->assertSessionHasErrors('photos.0');
        ($this->send)(['photos' => array_map(fn (int $i) => UploadedFile::fake()->image("{$i}.jpg"), range(1, 4))])->assertSessionHasErrors('photos');

        expect($this->assistant->saw)->toBeEmpty();
    });

    it('shows a test photo only to its owner, and deletes it when starting over', function () {
        ($this->send)(['photos' => [UploadedFile::fake()->image('a.jpg', 300, 300)]]);
        $disk = Storage::disk(config('filesystems.default'));
        $files = $disk->files("test-bot/{$this->shop->id}/{$this->owner->id}");
        $url = route('settings.ai.test.photo', ['file' => basename($files[0])]);

        expect($files)->toHaveCount(1)
            ->and($disk->allFiles("chat-media/{$this->shop->id}"))->toBeEmpty();
        $this->get($url)->assertOk();

        [$otherOwner] = ownerWithShop();
        $this->actingAs($otherOwner)->get($url)->assertNotFound();

        $this->actingAs($this->owner)->delete(route('settings.ai.test.destroy'));

        expect($disk->allFiles('test-bot'))->toBeEmpty();
    });
});
