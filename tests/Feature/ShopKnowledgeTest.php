<?php

use App\Enums\ShopFact;
use App\Models\AssistantQuestion;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Services\Account\ShopData;
use Inertia\Testing\AssertableInertia as Assert;

/*
| What the owner tells the AI assistant on Shop details: the facts, the first message, and the answers to the
| questions it could not answer.
*/

/**
 * @return array<string, string>
 */
function everyShopFact(): array
{
    return collect(ShopFact::cases())->mapWithKeys(fn (ShopFact $fact): array => [$fact->value => "ტექსტი {$fact->value}"])->all();
}

it('saves every fact about the shop, shows it on the page and keeps it when a form leaves it out', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, ...everyShopFact(), 'ai_intro' => 'სალამი!'])->assertSessionHasNoErrors();

    $shop->refresh();
    foreach (ShopFact::cases() as $fact) {
        expect($shop->fact($fact))->toBe("ტექსტი {$fact->value}");
    }

    $this->get('/settings/shop')->assertInertia(fn (Assert $page) => $page
        ->where('details.facts.about', 'ტექსტი about')
        ->where('details.facts.discounts_note', 'ტექსტი discounts_note')
        ->where('details.aiIntro', 'სალამი!')
        ->where('limits.faqChars', 6000)
        ->where('limits.facts.size_guide', 1500)
        ->where('questions', []));

    $this->put('/settings/shop', ['name' => $shop->name])->assertSessionHasNoErrors();
    expect($shop->fresh()->fact(ShopFact::Warranty))->toBe('ტექსტი warranty')
        ->and($shop->fresh()->assistantIntro())->toBe('სალამი!');

    $this->put('/settings/shop', ['name' => $shop->name, 'warranty' => '  ', 'ai_intro' => ''])->assertSessionHasNoErrors();
    expect($shop->fresh()->fact(ShopFact::Warranty))->toBeNull()
        ->and($shop->fresh()->assistantIntro())->toBeNull()
        ->and($shop->fresh()->fact(ShopFact::About))->toBe('ტექსტი about');
});

it('keeps each fact within its length', function (ShopFact $fact) {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, $fact->value => str_repeat('ა', $fact->maxLength())])->assertSessionHasNoErrors();
    $this->put('/settings/shop', ['name' => $shop->name, $fact->value => str_repeat('ა', $fact->maxLength() + 1)])->assertSessionHasErrors($fact->value);
})->with(ShopFact::cases());

it('lets a shop keep up to 6000 characters of common questions', function () {
    [$owner, $shop] = ownerWithShop();
    $items = fn (int $count): array => array_fill(0, $count, ['question' => str_repeat('ა', 100), 'answer' => str_repeat('ბ', 900)]);

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'faq' => $items(6)])->assertSessionHasNoErrors();
    $this->put('/settings/shop', ['name' => $shop->name, 'faq' => $items(7)])->assertSessionHasErrors('faq');
});

it('gives a clinic only the first message: no shop facts, no questions', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['business_type' => 'clinic']);

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'ai_intro' => 'გამარჯობა, კლინიკა ვართ.', 'warranty' => 'არა'])->assertSessionHasNoErrors();

    expect($shop->fresh()->assistantIntro())->toBe('გამარჯობა, კლინიკა ვართ.')
        ->and($shop->fresh()->fact(ShopFact::Warranty))->toBeNull();
    $this->get('/settings/shop')->assertInertia(fn (Assert $page) => $page
        ->where('questions', [])
        ->where('limits.faqChars', 3000));

    $question = inShop($shop, fn () => AssistantQuestion::factory()->create(['shop_id' => $shop->id]));
    $this->post("/settings/shop/questions/{$question->id}", ['question' => 'რა?', 'answer' => 'ეს.'])->assertNotFound();
});

it('lists the unanswered questions and turns an answer into a common question', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['faq' => [['question' => 'Gift wrapping?', 'answer' => 'Free.']]]]);
    [$chat, $question] = inShop($shop, function () use ($shop) {
        $chat = ChatConversation::factory()->create(['shop_id' => $shop->id]);

        return [$chat, AssistantQuestion::factory()->create(['shop_id' => $shop->id, 'chat_conversation_id' => $chat->id, 'question' => 'ბათუმში აგზავნით?'])];
    });

    $this->actingAs($owner)->get('/settings/shop')->assertInertia(fn (Assert $page) => $page
        ->has('questions', 1)
        ->where('questions.0.question', 'ბათუმში აგზავნით?')
        ->where('questions.0.chatId', $chat->id));

    $this->post("/settings/shop/questions/{$question->id}", ['question' => 'ბათუმში აგზავნით?', 'answer' => ''])->assertSessionHasErrors('answer');
    $this->post("/settings/shop/questions/{$question->id}", ['question' => 'აგზავნით ბათუმში?', 'answer' => 'დიახ, 2 დღეში.'])->assertSessionHasNoErrors();

    expect($shop->fresh()->faqItems())->toBe([
        ['question' => 'Gift wrapping?', 'answer' => 'Free.'],
        ['question' => 'აგზავნით ბათუმში?', 'answer' => 'დიახ, 2 დღეში.'],
    ])->and(inShop($shop, fn () => AssistantQuestion::count()))->toBe(0);
});

it('does not save an answer that would not fit among the common questions', function (array $faq) {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['faq' => $faq]]);
    $question = inShop($shop, fn () => AssistantQuestion::factory()->create(['shop_id' => $shop->id]));

    $this->actingAs($owner)->post("/settings/shop/questions/{$question->id}", ['question' => 'რა?', 'answer' => str_repeat('ა', 1000)])->assertSessionHasErrors('answer');

    expect($shop->fresh()->faqItems())->toHaveCount(count($faq))
        ->and(inShop($shop, fn () => AssistantQuestion::count()))->toBe(1);
})->with([
    'too many characters' => [array_fill(0, 6, ['question' => 'q', 'answer' => str_repeat('ბ', 990)])],
    'too many questions' => [array_fill(0, 40, ['question' => 'q', 'answer' => 'a'])],
]);

it('dismisses a question', function () {
    [$owner, $shop] = ownerWithShop();
    $question = inShop($shop, fn () => AssistantQuestion::factory()->create(['shop_id' => $shop->id]));

    $this->actingAs($owner)->delete("/settings/shop/questions/{$question->id}")->assertRedirect();

    expect(inShop($shop, fn () => AssistantQuestion::count()))->toBe(0)
        ->and($shop->fresh()->faqItems())->toBe([]);
});

it('lets only the shop’s owner answer or dismiss its questions', function () {
    [$owner, $shop] = ownerWithShop();
    [$otherOwner] = ownerWithShop();
    $question = inShop($shop, fn () => AssistantQuestion::factory()->create(['shop_id' => $shop->id]));
    $url = "/settings/shop/questions/{$question->id}";
    $answer = ['question' => 'რა?', 'answer' => 'ეს.'];

    $this->actingAs(staffOf($shop))->post($url, $answer)->assertForbidden();
    $this->delete($url)->assertForbidden();
    $this->actingAs($otherOwner)->post($url, $answer)->assertNotFound();
    $this->delete($url)->assertNotFound();
    $this->get('/settings/shop')->assertInertia(fn (Assert $page) => $page->where('questions', []));

    expect(inShop($shop, fn () => AssistantQuestion::count()))->toBe(1);
});

it('keeps questions in the export, removes them with the shop and prunes old ones', function () {
    [, $shop] = ownerWithShop();
    $chat = inShop($shop, fn () => ChatConversation::factory()->create(['shop_id' => $shop->id]));
    inShop($shop, function () use ($shop, $chat): void {
        AssistantQuestion::factory()->create(['shop_id' => $shop->id, 'chat_conversation_id' => $chat->id, 'question' => 'ახალი?']);
        AssistantQuestion::factory()->create(['shop_id' => $shop->id, 'question' => 'ძველი?', 'created_at' => now()->subMonths((int) config('businessos.legal.retention.chat_months') + 1)]);
    });

    $this->artisan('model:prune', ['--model' => [AssistantQuestion::class]])->assertSuccessful();
    inShop($shop, fn () => $chat->delete());

    $export = app(ShopData::class)->export($shop);
    expect($export['assistant_questions'])->toHaveCount(1)
        ->and($export['assistant_questions'][0]['question'])->toBe('ახალი?')
        ->and($export['assistant_questions'][0]['chat_conversation_id'])->toBeNull();

    app(ShopData::class)->erase($shop);

    expect(AssistantQuestion::withoutGlobalScopes()->count())->toBe(0)
        ->and(Shop::query()->find($shop->id))->toBeNull();
});
