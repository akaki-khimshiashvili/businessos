<?php

use App\Enums\CommentTopic;
use App\Enums\HandoffReason;
use App\Enums\ShopType;
use App\Jobs\ProcessMetaWebhook;
use App\Models\AccountPost;
use App\Models\AssistantReply;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\CommentTemplate;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Notifications\NewChatNotification;
use App\Services\Assistant\AssistantAllowance;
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

        expect(sentForComments())->toBe(["გამარჯობა! 😊\nშავი კაბა ღირს 120 ₾.\nგვაქვს: S, L. რომელი გნებავთ?"]);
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
            ->and(commentChat()->handler)->toBe(ChatConversation::HANDLER_AI)
            ->and(inShop($this->shop, fn (): int => app(AssistantAllowance::class)->used($this->shop->fresh())))->toBe(1);
    });

    it('does not count a template answer', function () {
        commentOnPost('ფასი?');

        expect(sentForComments())->toHaveCount(1)
            ->and(inShop($this->shop, fn (): int => app(AssistantAllowance::class)->used($this->shop->fresh())))->toBe(0);
    });

    it('stops the AI but not the templates once the AI replies are used up', function () {
        commentSettings(['on' => true], ['ai_replies' => true, 'ai_replies_per_month' => 1]);
        inShop($this->shop, function () {
            CommentTemplate::query()->where('topic', 'price')->delete();
            AssistantReply::query()->create(['shop_id' => $this->shop->id, 'from_credit' => false, 'created_at' => now()]);
        });
        commentOnPost('ფასი?');
        expect(sentForComments())->toBe([]);

        commentOnPost('მიტანა?', from: 'igsid-8');
        expect(sentForComments())->toHaveCount(1)
            ->and(inShop($this->shop, fn (): int => app(AssistantAllowance::class)->used($this->shop->fresh())))->toBe(1);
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

        $this->postJson(route('settings.ai.comments.try'), ['comment' => 'ფასი?'])->assertJson(['kind' => 'template', 'text' => "გამარჯობა! 😊\nშავი კაბა ღირს 120 ₾.\nგვაქვს: S, L. რომელი გნებავთ?"]);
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

it('does not give the usual answer to a question it only looks like, and answers every question asked', function (string $type, string $comment, array $titles) {
    commentSettings(['on' => true], ['type' => $type]);
    $answer = inShop($this->shop, function () use ($comment): ?CommentAnswer {
        CommentTemplate::query()->delete();
        app(ReadyCommentTemplates::class)->addMissing($this->shop->fresh());
        $this->dress->update(['description' => 'აღწერა']);

        return app(CommentReplies::class)->answer($this->shop->fresh(), $comment, [$this->dress->id], null);
    });

    expect($answer->titles ?? [])->toBe($titles);
})->with([
    'price and delivery' => ['clothing', 'რა ღირს და მიტანა რამდენია?', ['ფასი', 'მიწოდება']],
    'price and delivery in Latin letters' => ['food', 'ra girs da mitana ramdenia?', ['ფასი', 'მიწოდება']],
    'price and delivery in English' => ['home', 'how much is it and do you deliver?', ['ფასი', 'მიწოდება']],
    'price and whether they send' => ['shoes', 'რა ღირს აგზავნით ბათუმში?', ['ფასი', 'მიწოდება']],
    'price, then delivery, with no word between' => ['clothing', 'ფასი მიტანა', ['ფასი', 'მიწოდება']],
    'only the delivery price' => ['clothing', 'მიტანის ფასი?', ['მიწოდება']],
    'what sending costs' => ['clothing', 'რა ფასად აგზავნით ბათუმში?', ['მიწოდება']],
    'delivery to two cities' => ['clothing', 'თბილისში და რუსთავში მიტანა რა ღირს?', ['მიწოდება']],
    'delivery included in the price' => ['clothing', 'მიტანა შედის ფასში?', ['მიწოდება']],
    'assembly included in the price' => ['home', 'აწყობა შედის ფასში?', ['მასალა და აწყობა']],
    'when it comes' => ['clothing', 'მიტანა რამდენ დღეში ხდება?', []],
    'whether it comes today' => ['food', 'დღეს მოიტანთ?', []],
    'what it costs today' => ['food', 'დღეს რა ღირს მიტანა?', ['მიწოდება']],
    'abroad' => ['jewelry', 'საზღვარგარეთ აგზავნით?', []],
    'to a country' => ['cosmetics', 'გერმანიაში აგზავნით?', []],
    'wholesale' => ['cosmetics', 'საბითუმო ფასი?', []],
    'a discount' => ['clothing', 'ფასდაკლება გაქვთ?', []],
    'the price with the discount' => ['clothing', 'ფასდაკლებით რა ღირს?', ['ფასი']],
    'another color' => ['clothing', 'სხვა ფერი გაქვთ?', []],
    'a giveaway' => ['cosmetics', 'მინდა მოვიგო 🙏', []],
    'thanks' => ['food', 'მინდა მადლობა გითხრათ', []],
    'wants to know the price' => ['electronics', 'მინდა გავიგო ფასი', ['ფასი']],
    'a good price' => ['electronics', 'კარგი ფასია 👍', []],
    'not worth it' => ['electronics', 'არ ღირს ამ ფასად', []],
    'how many lari' => ['other', 'რამდენი ლარია?', ['ფასი']],
    'only how much' => ['jewelry', 'ramdeni?', ['ფასი']],
    'a shoe number alone' => ['shoes', '40?', ['ზომები და ვარიანტები']],
    'by transfer' => ['home', 'გადარიცხვით შეიძლება?', ['გადახდა']],
    'capital Georgian letters' => ['clothing', 'ᲤᲐᲡᲘ?', ['ფასი']],
]);

it('uses the owner’s own answer about sending abroad or bulk prices', function () {
    inShop($this->shop, fn () => CommentTemplate::factory()->create(['shop_id' => $this->shop->id, 'title' => 'საბითუმო', 'topic' => null, 'keywords' => ['საბითუმო'], 'body' => '10 ცალიდან მოგვწერეთ', 'position' => 0]));
    commentOnPost('საბითუმოდ ყიდით?');

    expect(sentForComments())->toBe(["გამარჯობა! 😊\n10 ცალიდან მოგვწერეთ"]);
});

it('names the usual delivery price next to the places that cost something else', function (array $settings, string $says) {
    commentSettings(['on' => true], $settings);
    commentOnPost('მიტანა გაქვთ?');

    expect(sentForComments())->toBe(["გამარჯობა! 😊\nმიტანის ფასი: {$says}.\nგსურთ შეკვეთა?"]);
})->with([
    'both' => [['delivery_fee' => 500, 'delivery_zones' => [['name' => 'რეგიონები', 'fee' => 1200]]], 'ჩვეულებრივ 5 ₾, რეგიონები — 12 ₾'],
    'free as usual' => [['delivery_fee' => 0, 'delivery_zones' => [['name' => 'რეგიონები', 'fee' => 1200]]], 'ჩვეულებრივ უფასო, რეგიონები — 12 ₾'],
    'the same everywhere' => [['delivery_fee' => 500, 'delivery_zones' => [['name' => 'რეგიონები', 'fee' => 500]]], '5 ₾'],
]);

it('answers in English when the comment is not in Georgian, with the ready answers only', function () {
    inShop($this->shop, fn () => $this->dress->update(['name_en' => 'Black dress']));
    commentOnPost('how much is it?', 'igsid-1');
    commentOnPost('ra girs?', 'igsid-2');

    expect(sentForComments())->toBe(["Hello! 😊\nBlack dress costs 120 ₾.\nWe have: S, L. Which one would you like?", "გამარჯობა! 😊\nშავი კაბა ღირს 120 ₾.\nგვაქვს: S, L. რომელი გნებავთ?"]);

    inShop($this->shop, fn () => CommentTemplate::query()->where('topic', 'price')->update(['body' => 'ჩვენთან {ფასი}']));
    commentOnPost('price please', 'igsid-3');

    expect(sentForComments()[2])->toBe("გამარჯობა! 😊\nჩვენთან 120 ₾");
});

it('answers only simple questions: any other word leaves the comment to the team, also with the AI on', function (string $comment) {
    commentSettings(['on' => true], ['ai_replies' => true]);
    $answer = inShop($this->shop, fn (): ?CommentAnswer => app(CommentReplies::class)->answer($this->shop->fresh(), $comment, [$this->dress->id], null));

    expect($answer)->toBeNull();
})->with([
    'another item' => ['ჩანთა რა ღირს?'],
    'another item in Latin letters' => ['chanta ra girs?'],
    'another item in English' => ['how much are the shoes?'],
    'a joke about the price' => ['ხო არ გაგიჟდით ამ ფასად'],
    'anger about the price' => ['ეს ფასი სად გაგონილა'],
    'laughing at the price' => ['ფასი 😂😂'],
    'someone else’s ad' => ['ჩემს გვერდზე უფრო იაფად ნახავთ ფასები დაბალია'],
    'expensive, misspelled' => ['დვირი ფასი გაქვთ'],
    'a gift by tomorrow' => ['საჩუქრად მინდა, ხვალ მომასწრებთ?'],
    'the price of two' => ['2 ცალი რა ღირს?'],
    'wants two' => ['2 მინდა'],
    'a size that is not sold' => ['45 რა ღირს?'],
    'a color' => ['წითელი M გაქვთ?'],
    'another photo' => ['მეორე ფოტოზე რა ღირს?'],
    'why it costs that' => ['ფასი რატომ გაიზარდა?'],
    'abroad' => ['გერმანიაში აგზავნით?'],
    'when it comes' => ['მიტანა რამდენ დღეში ხდება?'],
    'where the shop is' => ['სად მდებარეობთ?'],
]);

it('tells the team about a comment that is not simple', function () {
    commentSettings(['on' => true], ['ai_replies' => true]);
    commentOnPost('ჩანთა რა ღირს?');

    expect(sentForComments())->toBe([]);
    Notification::assertSentTo($this->owner, NewChatNotification::class);
});

it('gives the AI only a simple question that has no template', function (string $comment) {
    commentSettings(['on' => true], ['ai_replies' => true]);

    expect(inShop($this->shop, fn (): ?CommentAnswer => app(CommentReplies::class)->answer($this->shop->fresh(), $comment, [$this->dress->id], null))?->kind)->toBe(CommentAnswer::AI);
})->with(['რა მასალაა?', 'ფასი და მასალა?']);

it('still answers at once around a greeting, thanks, hearts and the name of the product', function (string $comment, array $titles) {
    $answer = inShop($this->shop, fn (): ?CommentAnswer => app(CommentReplies::class)->answer($this->shop->fresh(), $comment, [$this->dress->id], null));

    expect($answer->titles ?? [])->toBe($titles);
})->with([
    ['გამარჯობა, ფასი მითხარით გთხოვთ 🙏', ['ფასი']], ['ძალიან ლამაზია ❤️ რა ღირს?', ['ფასი']], ['ფასიიი???', ['ფასი']], ['pasi momweret piradshi', ['ფასი']],
    ['კაბა რა ღირს?', ['ფასი']], ['am kabis fasi?', ['ფასი']], ['hi, how much does it cost?', ['ფასი']], ['Здравствуйте, сколько стоит?', ['ფასი']],
    ['do you deliver to Kutaisi?', ['მიწოდება']], ['L ზომა რა ღირს?', ['ფასი', 'ზომები და ვარიანტები']], ['მინდა შევუკვეთო', ['ყიდვა სურს']],
]);

it('answers every example the settings page gives for a ready answer', function (ShopType $type) {
    commentSettings(['on' => true], ['type' => $type->value]);
    $wrong = inShop($this->shop, function () use ($type): array {
        CommentTemplate::query()->delete();
        app(ReadyCommentTemplates::class)->addMissing($this->shop->fresh());
        $topics = CommentTemplate::query()->whereNotNull('topic')->get()->pluck('title', 'topic.value');

        return collect(CommentTopic::cases())->filter(fn (CommentTopic $topic): bool => isset($topics[$topic->value]))
            ->flatMap(fn (CommentTopic $topic): array => array_filter($topic->examples($type), fn (string $example): bool => ! in_array($topics[$topic->value],
                app(CommentReplies::class)->answer($this->shop->fresh(), $example, [$this->dress->id], null)->titles ?? [], true)))->values()->all();
    });

    expect($wrong)->toBe([]);
})->with(ShopType::cases());

it('ends with a question only where one fits', function (array $stock, string $comment, ?string $ends) {
    $item = shopProduct('ქამარი', 4900, $stock);
    $text = inShop($this->shop, fn (): ?string => app(CommentReplies::class)->answer($this->shop->fresh(), $comment, [$item->id], null)?->text);

    $ends === null ? expect($text)->toBeNull() : expect($text)->toEndWith($ends);
})->with([
    'nothing to choose' => [['' => 3], 'ფასი?', 'გსურთ შეკვეთა?'],
    'sold out: only the price' => [['' => 0], 'ფასი?', 'ქამარი ღირს 49 ₾.'],
    'one question at a time' => [['S' => 1, 'M' => 1], 'ფასი და ზომები?', 'ზომებში: S, M. რომელი გნებავთ?'],
    'sold out: no request for an address' => [['' => 0], 'მინდა', null],
]);

it('adds no question to an answer in the owner’s own words', function () {
    inShop($this->shop, fn () => CommentTemplate::query()->where('topic', 'price')->update(['body' => 'მხოლოდ {ფასი}!']));
    commentOnPost('ფასი?');

    expect(sentForComments())->toBe(["გამარჯობა! 😊\nმხოლოდ 120 ₾!"]);
});

it('tells the team about every comment nobody answers, also from someone whose chat is already open', function () {
    commentSettings(['on' => false]);
    commentOnPost('ფასი?');
    commentOnPost('და ზომები?');

    Notification::assertSentToTimes($this->owner, NewChatNotification::class, 2);
    Notification::assertSentTo($this->owner, NewChatNotification::class, function (NewChatNotification $notification): bool {
        $data = $notification->toArray($this->owner);

        return $data['comment'] && $data['preview'] === 'და ზომები?' && $data['post'] === ['id' => 'media-1', 'account' => $this->connection->id, 'caption' => 'ახალი კოლექცია'];
    });
});

it('stays quiet about comments of someone blocked', function () {
    commentSettings(['on' => false]);
    commentOnPost('ფასი?');
    inShop($this->shop, fn () => commentChat()->forceFill(['ai_blocked_at' => now()])->save());
    commentOnPost('კიდევ ერთი');

    Notification::assertSentToTimes($this->owner, NewChatNotification::class, 1);
});
