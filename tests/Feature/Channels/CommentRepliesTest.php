<?php

use App\Enums\HandoffReason;
use App\Jobs\ProcessMetaWebhook;
use App\Models\AccountPost;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\CommentTemplate;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Notifications\NewChatNotification;
use App\Services\Comments\CommentAnswer;
use App\Services\Comments\CommentReplies;
use App\Services\Comments\ReadyCommentTemplates;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Comments under an online shop's posts, answered with a direct message from the owner's templates.
*/

beforeEach(function () {
    Notification::fake();
    Http::preventStrayRequests();
    Http::fake([
        'graph.facebook.com/*/replies' => Http::response(['id' => 'reply-1']),
        'graph.facebook.com/*/messages' => Http::response(['recipient_id' => 'igsid-9', 'message_id' => 'm_out_1']),
        'graph.facebook.com/*' => Http::response(['id' => 'media-1', 'caption' => 'ახალი კოლექცია']),
        'graph.instagram.com/*' => Http::response(['id' => 'media-1']),
    ]);
    [$this->owner, $this->shop] = ownerWithShop();
    commentSettings(['on' => true]);
    $this->connection = ChannelConnection::factory()->create(['shop_id' => $this->shop->id, 'username' => 'my.shop']);
    $this->dress = shopProduct('შავი კაბა', 12000, ['S' => 2, 'M' => 0, 'L' => 1]);
    inShop($this->shop, fn () => app(ReadyCommentTemplates::class)->addMissing($this->shop->fresh()));
    postShows([$this->dress]);
});

function commentSettings(array $settings, array $shop = []): void
{
    test()->shop->update(['settings' => ['type' => 'clothing', 'payment_methods' => ['cod'], 'delivery_zones' => [['name' => 'თბილისი', 'fee' => 500]], ...$shop, 'comment_replies' => $settings]]);
}

/**
 * @param  array<string, int>  $sizes
 */
function shopProduct(string $name, int $price, array $sizes = ['' => 3]): Product
{
    return inShop(test()->shop, function () use ($name, $price, $sizes): Product {
        $product = Product::factory()->create(['shop_id' => test()->shop->id, 'name' => $name, 'sell_price' => $price, 'is_active' => true, 'description' => null]);

        foreach ($sizes as $size => $stock) {
            ProductVariant::factory()->create(['product_id' => $product->id, 'size' => $size === '' ? null : $size, 'color' => null, 'stock_qty' => $stock]);
        }

        return $product;
    });
}

/**
 * @param  list<Product>  $products
 */
function postShows(array $products): void
{
    inShop(test()->shop, function () use ($products): void {
        $post = AccountPost::query()->firstWhere('external_id', 'media-1')
            ?? AccountPost::factory()->create(['shop_id' => test()->shop->id, 'channel_connection_id' => test()->connection->id, 'external_id' => 'media-1']);
        $post->products()->sync(array_map(fn (Product $product): int => $product->id, $products));
    });
}

function commentOnPost(string $text, string $from = 'igsid-7', ?int $at = null, string $id = ''): void
{
    ProcessMetaWebhook::dispatchSync(['object' => 'instagram', 'entry' => [[
        'id' => test()->connection->external_id, 'time' => $at ?? now()->getTimestamp(),
        'changes' => [['field' => 'comments', 'value' => [
            'id' => $id !== '' ? $id : 'c-'.fake()->uuid(), 'text' => $text, 'from' => ['id' => $from, 'username' => 'nino.b_92'], 'media' => ['id' => 'media-1'],
        ]]],
    ]]]);
}

/**
 * The direct messages sent through a comment, in order.
 *
 * @return list<string>
 */
function sentForComments(): array
{
    return Http::recorded(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/messages') && isset($request['recipient']['comment_id']))
        ->map(fn (array $pair): string => $pair[0]['message']['text'])->values()->all();
}

function commentChat(): ChatConversation
{
    return inShop(test()->shop, fn () => ChatConversation::query()->firstOrFail());
}

describe('answering', function () {
    it('sends the price of the product in the post, and a note under the comment', function () {
        commentOnPost('ფასი?', id: 'c-1');

        expect(sentForComments())->toBe(["გამარჯობა! 😊\nშავი კაბა ღირს 120 ₾."]);
        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/c-1/replies') && $request['message'] === 'მოგწერეთ პირადში 💌');
        Notification::assertNothingSent();

        $chat = commentChat();
        expect($chat->pending_comment)->toBeNull()
            ->and(collect($chat->messages)->last())->toMatchArray(['fromShop' => true, 'byAssistant' => true, 'assistantTag' => CommentReplies::TAG]);
    });

    it('answers several questions in one message', function () {
        commentOnPost('ფასი, ზომები და მიტანა?');

        expect(sentForComments())->toBe(["გამარჯობა! 😊\nშავი კაბა ღირს 120 ₾.\nშავი კაბა გვაქვს ამ ზომებში: S, L. რომელი გნებავთ?\nმიტანის ფასი: თბილისი — 5 ₾."]);
    });

    it('understands it however it is written', function (string $comment, string $has) {
        commentOnPost($comment);

        expect(sentForComments())->toHaveCount(1)->and(sentForComments()[0])->toContain($has);
    })->with([
        ['fasi', '120'], ['price?', '120'], ['цена?', '120'], ['zoma?', 'S, L'], ['ბათუმში აგზავნით?', 'თბილისი — 5'], ['+', 'შესაკვეთად'], ['მინდა', 'შესაკვეთად'],
        ['ბარათით შეიძლება?', 'გადახდა'], ['@my.shop ფასი?', '120'],
    ]);

    it('leaves to the team what is no question for the shop', function (string $comment) {
        commentOnPost($comment);

        expect(sentForComments())->toBe([]);
        Notification::assertSentTo($this->owner, NewChatNotification::class);
    })->with([
        'praise' => 'რა ლამაზია 😍', 'lovely colors' => 'რა ლამაზი ფერებია აქ', 'a tagged friend' => '@mari.k ნახე ფასი', 'a complaint' => 'საშინელი მომსახურება, ფასი კი აიღეთ',
        'an order they have' => 'გუშინ შევუკვეთე, მიტანა როდის იქნება?', 'a return' => 'დაბრუნება მინდა', 'an offer' => 'გთავაზობთ რეკლამას დაბალ ფასად', 'too expensive' => 'ძალიან ძვირი ფასია',
    ]);

    it('uses the owner’s own words and text', function () {
        inShop($this->shop, fn () => CommentTemplate::factory()->create(['shop_id' => $this->shop->id, 'title' => 'სინჯი', 'topic' => null, 'keywords' => ['სინჯ', '925'], 'body' => 'ეს 925 სინჯის ვერცხლია, {name}!', 'position' => 0]));
        commentOnPost('რა სინჯია?');

        expect(sentForComments())->toBe(["გამარჯობა! 😊\nეს 925 სინჯის ვერცხლია!"]);
    });

    it('never answers with a gap: no price, sold out', function (array $change, string $comment) {
        inShop($this->shop, function () use ($change) {
            $this->dress->update($change);
            $this->dress->variants()->update(['stock_qty' => 0]);
        });
        commentOnPost($comment);

        expect(sentForComments())->toBe([]);
        Notification::assertSentTo($this->owner, NewChatNotification::class);
    })->with([[['sell_price' => 0], 'ფასი?'], [[], 'ზომები?']]);

    it('asks which item when the post shows several, or none it knows', function () {
        $shoes = shopProduct('თეთრი კეტები', 15000);
        postShows([$this->dress, $shoes]);
        commentOnPost('ფასი?');
        postShows([]);
        commentOnPost('ფასი?', 'igsid-8');

        expect(sentForComments()[0])->toContain('შავი კაბა — 120')->toContain('თეთრი კეტები — 150')
            ->and(sentForComments()[1])->toContain('რომელი ნივთი');
    });
});

describe('when it stays quiet', function () {
    it('does nothing until the owner turns it on', function () {
        commentSettings([]);
        commentOnPost('ფასი?');

        expect(sentForComments())->toBe([]);
        Notification::assertSentTo($this->owner, NewChatNotification::class);
    });

    it('does not answer comments from before it was turned on, or old ones', function (array $settings, int $hoursAgo) {
        commentSettings($settings);
        commentOnPost('ფასი?', at: now()->subHours($hoursAgo)->getTimestamp());

        expect(sentForComments())->toBe([]);
    })->with([
        'before' => fn () => [['on' => true, 'since' => now()->subHour()->toIso8601String()], 2],
        'old' => [['on' => true], 30],
    ]);

    it('keeps quiet for a template that is switched off', function () {
        inShop($this->shop, fn () => CommentTemplate::query()->where('topic', 'price')->update(['is_enabled' => false]));
        commentSettings(['on' => true], ['ai_replies' => true]);
        commentOnPost('ფასი?');

        expect(sentForComments())->toBe([]);
    });

    it('does not send the same answer twice', function () {
        commentOnPost('ფასი?');
        commentOnPost('fasi?');

        expect(sentForComments())->toHaveCount(1);
    });

    it('sends one person only a few a day', function () {
        foreach (['ფასი?', 'ზომები?', 'მიტანა?', 'ბარათით შეიძლება?'] as $comment) {
            commentOnPost($comment);
        }

        expect(sentForComments())->toHaveCount(3);
    });

    it('stays out when someone from the team is writing to them, or they are blocked', function (string $field) {
        commentOnPost('გამარჯობა');
        inShop($this->shop, function () use ($field) {
            $chat = ChatConversation::query()->firstOrFail();
            $chat->forceFill($field === 'blocked'
                ? ['ai_blocked_at' => now()]
                : ['messages' => [...$chat->messages, ['author' => 'Shop', 'fromShop' => true, 'text' => 'გისმენთ', 'time' => null, 'at' => now()->toIso8601String()]]])->save();
        });
        commentOnPost('ფასი?');

        expect(sentForComments())->toBe([]);
    })->with(['writing', 'blocked']);

    it('tells the team when Meta refuses the message', function () {
        Http::swap(new Factory);
        Http::fake(['*/messages' => Http::response(['error' => ['message' => 'no', 'code' => 10]], 400), '*' => Http::response(['id' => 'media-1'])]);
        commentOnPost('ფასი?');

        Notification::assertSentTo($this->owner, NewChatNotification::class);
        expect(commentChat()->pending_comment)->not->toBeNull();
    });
});

describe('with the AI assistant', function () {
    beforeEach(fn () => commentSettings(['on' => true], ['ai_replies' => true]));

    it('writes the answer when there is no template for it, and counts it', function () {
        inShop($this->shop, fn () => CommentTemplate::query()->where('topic', 'price')->delete());
        commentOnPost('ფასი?');

        expect(sentForComments())->toHaveCount(1)->and(sentForComments()[0])->toContain('120')
            ->and(collect(commentChat()->messages)->last())->not->toHaveKey('assistantTag')
            ->and(commentChat()->handler)->toBe(ChatConversation::HANDLER_AI);
    });

    it('leaves it to the team when the owner does not want the AI there', function () {
        commentSettings(['on' => true, 'ai' => false], ['ai_replies' => true]);
        inShop($this->shop, fn () => CommentTemplate::query()->where('topic', 'price')->delete());
        commentOnPost('ფასი?');

        expect(sentForComments())->toBe([])->and(commentChat()->handoff_reason)->toBe(HandoffReason::Comment);
    });

    it('hands the chat back to the assistant after a template', function () {
        commentOnPost('ფასი?');

        expect(commentChat()->handler)->toBe(ChatConversation::HANDLER_AI)->and(commentChat()->handoff_reason)->toBeNull();
    });
});

describe('the page', function () {
    beforeEach(function () {
        $this->shop->update(['settings' => ['type' => 'jewelry']]);
        inShop($this->shop, fn () => CommentTemplate::query()->delete());
        $this->actingAs($this->owner);
    });

    it('starts with ready answers for what the shop sells', function () {
        $this->get(route('settings.ai.comments'))->assertInertia(fn (Assert $page) => $page
            ->component('Settings/CommentReplies')
            ->where('settings.on', false)
            ->has('templates', 6)
            ->where('templates.2.title', 'სინჯი და მასალა')
            ->where('hasMoreReady', false));
    });

    it('saves, changes and deletes a template, and does not bring deleted ones back', function () {
        $this->post(route('settings.ai.comments.templates.store'), ['title' => 'ყუთი', 'keywords' => [' ყუთ ', 'BOX'], 'body' => 'ყუთი მოყვება, {სახელი}!', 'is_enabled' => true])->assertSessionHasNoErrors();
        $template = inShop($this->shop, fn () => CommentTemplate::query()->sole());
        expect($template->keywords)->toBe(['ყუთ', 'box']);

        $this->put(route('settings.ai.comments.templates.update', $template), ['title' => 'ყუთი', 'keywords' => ['ყუთ'], 'body' => 'კი', 'is_enabled' => false])->assertSessionHasNoErrors();
        expect(inShop($this->shop, fn () => $template->fresh())->is_enabled)->toBeFalse();

        $this->delete(route('settings.ai.comments.templates.destroy', $template));
        $this->get(route('settings.ai.comments'))->assertInertia(fn (Assert $page) => $page->has('templates', 0)->where('hasMoreReady', true));

        $this->post(route('settings.ai.comments.ready'));
        expect(inShop($this->shop, fn () => CommentTemplate::query()->count()))->toBe(6);
    });

    it('refuses a detail that does not exist, and an own template without words', function () {
        $this->post(route('settings.ai.comments.templates.store'), ['title' => 'x', 'keywords' => [], 'body' => '{ფასდაკლება}', 'is_enabled' => true])
            ->assertSessionHasErrors(['keywords', 'body']);
    });

    it('answers only comments written after it is turned on', function () {
        $this->put(route('settings.ai.comments.update'), ['on' => true])->assertSessionHasNoErrors();

        expect($this->shop->fresh()->commentReplies())->on->toBeTrue()->since->not->toBeNull();
        $this->put(route('settings.ai.comments.update'), ['greeting' => '{price}'])->assertSessionHasErrors('greeting');
    });

    it('shows what a comment would get', function () {
        inShop($this->shop, fn () => app(ReadyCommentTemplates::class)->addMissing($this->shop->fresh()));

        $this->postJson(route('settings.ai.comments.try'), ['comment' => 'ფასი?'])->assertJson(['kind' => 'template', 'text' => "გამარჯობა! 😊\nშავი კაბა ღირს 120 ₾."]);
        $this->postJson(route('settings.ai.comments.try'), ['comment' => 'ულამაზესია'])->assertJson(['kind' => 'team', 'text' => null]);
        expect(sentForComments())->toBe([]);
    });

    it('is only for the owner, and only their own templates', function () {
        [$stranger] = ownerWithShop();
        $template = inShop($this->shop, fn () => CommentTemplate::factory()->create(['shop_id' => $this->shop->id]));

        $this->actingAs($stranger)->delete(route('settings.ai.comments.templates.destroy', $template))->assertNotFound();
        $this->actingAs(staffOf($this->shop))->get(route('settings.ai.comments'))->assertForbidden();
    });
});

it('answers what is asked and nothing beside it', function (string $type, string $comment, array $titles) {
    commentSettings(['on' => true], ['type' => $type]);
    $answer = inShop($this->shop, function () use ($comment): ?CommentAnswer {
        CommentTemplate::query()->delete();
        app(ReadyCommentTemplates::class)->addMissing($this->shop->fresh());
        $this->dress->update(['description' => 'აღწერა']);

        return app(CommentReplies::class)->answer($this->shop->fresh(), $comment, [$this->dress->id], null);
    });

    expect($answer->titles ?? [])->toBe($titles);
})->with([
    'free delivery is no price question' => ['electronics', 'უფასო მიტანა გაქვთ?', ['მიწოდება']],
    'the price of the delivery' => ['clothing', 'ბათუმში მიტანა რა ღირს?', ['მიწოდება']],
    'price and delivery' => ['clothing', 'fasi da mitana telavshi?', ['ფასი', 'მიწოდება']],
    'how long the warranty is' => ['electronics', 'garantia ramdenia', ['გარანტია და მახასიათებლები']],
    'instalments' => ['electronics', 'ganvadeba gaqvt?', ['გადახდა']],
    'karat only' => ['jewelry', '585 aris?', ['სინჯი და მასალა']],
    'price and karat' => ['jewelry', 'ფასი და სინჯი მითხარით', ['ფასი', 'სინჯი და მასალა']],
    'a compliment about golden hands' => ['jewelry', 'ოქროს ხელები გაქვთ 👏', []],
    'something the shop may not sell' => ['food', 'უშაქროც გაქვთ?', []],
    'a shop to visit' => ['clothing', 'მაღაზია გაქვთ სადმე?', []],
    'cheaper elsewhere' => ['clothing', 'ეს ხომ ალიექსპრესზე 20 ლარი ღირს', []],
    'they bought it before' => ['clothing', 'M ზომა ვიყიდე და იდეალურია', []],
    'still available' => ['clothing', 'კიდევ გაქვთ?', ['ზომები და ვარიანტები']],
    'how to buy' => ['clothing', 'როგორ შევიძინო?', ['ყიდვა სურს']],
]);
