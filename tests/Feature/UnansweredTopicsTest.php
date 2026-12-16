<?php

use Anthropic\Client;
use App\Jobs\GroupUnansweredQuestion;
use App\Models\AssistantQuestion;
use App\Models\AssistantQuestionTopic;
use App\Models\ChatConversation;
use App\Models\KnowledgeEntry;
use App\Models\Shop;
use App\Models\User;
use App\Services\Assistant\QuestionTopics;
use App\Support\Tenancy\CurrentShop;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Questions a clinic's or AI responder's assistant could not answer, grouped by topic with how often each was asked, for
| the owner to answer as AI knowledge. Claude is faked.
*/

/**
 * @return array{0: User, 1: Shop}
 */
function topicsOwner(): array
{
    $shop = Shop::factory()->responder()->create();

    return [User::factory()->owner($shop)->create(), $shop];
}

function topicsClaudeSays(bool $keep, int $topicId, string $title): void
{
    $body = json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'stop_reason' => 'end_turn',
        'content' => [['type' => 'text', 'text' => json_encode(['keep' => $keep, 'topic_id' => $topicId, 'title' => $title])]],
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ]);
    $http = new GuzzleClient(['handler' => HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], $body)]))]);
    app()->instance(Client::class, new Client(apiKey: 'test', requestOptions: ['transporter' => $http, 'maxRetries' => 0]));
}

function topicsAsk(Shop $shop, string $text): ChatConversation
{
    $chat = inShop($shop, fn () => ChatConversation::factory()->create(['shop_id' => $shop->id, 'messages' => [['author' => 'nino', 'fromShop' => false, 'text' => $text, 'time' => null]]]));
    (new GroupUnansweredQuestion($chat->id, $shop->id))->handle(app(QuestionTopics::class), app(CurrentShop::class));

    return $chat;
}

it('starts a topic for a new question and counts the same question asked in other words', function () {
    [, $shop] = topicsOwner();

    topicsClaudeSays(true, 0, 'Yearly discount');
    topicsAsk($shop, 'წლიურად ფასდაკლება არის?');
    $topic = inShop($shop, fn () => AssistantQuestionTopic::sole());

    topicsClaudeSays(true, $topic->id, '');
    topicsAsk($shop, 'any discount if I pay for a year?');

    inShop($shop, function () use ($topic) {
        expect(AssistantQuestionTopic::count())->toBe(1)
            ->and($topic->questions()->orderBy('id')->pluck('question')->all())->toBe(['წლიურად ფასდაკლება არის?', 'any discount if I pay for a year?']);
    });
});

it('keeps nothing for a message there is no answer to write for', function () {
    [, $shop] = topicsOwner();

    topicsClaudeSays(false, 0, '');
    topicsAsk($shop, 'სამი დღეა არ მპასუხობთ!!');

    expect(inShop($shop, fn () => AssistantQuestion::count() + AssistantQuestionTopic::count()))->toBe(0);
});

it('never files a question under another business’s topic', function () {
    [, $shop] = topicsOwner();
    [, $other] = topicsOwner();
    $foreign = inShop($other, fn () => AssistantQuestionTopic::factory()->for($other)->create());

    topicsClaudeSays(true, $foreign->id, 'Refunds');
    topicsAsk($shop, 'თანხას დამიბრუნებთ?');

    expect(inShop($shop, fn () => AssistantQuestionTopic::sole()->title))->toBe('Refunds')
        ->and(inShop($other, fn () => $foreign->questions()->count()))->toBe(0);
});

it('shows the owner the topics, most asked first, with what customers wrote', function () {
    [$owner, $shop] = topicsOwner();
    inShop($shop, function () use ($shop) {
        foreach (['Refunds' => 1, 'Yearly discount' => 3, 'Empty' => 0] as $title => $times) {
            $topic = AssistantQuestionTopic::factory()->for($shop)->create(['title' => $title]);

            for ($asked = 0; $asked < $times; $asked++) {
                AssistantQuestion::factory()->for($shop)->create(['assistant_question_topic_id' => $topic->id]);
            }
        }
    });

    $this->actingAs($owner)->get(route('knowledge.questions.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Knowledge/Questions')
        ->has('topics', 2)
        ->where('topics.0.title', 'Yearly discount')
        ->where('topics.0.count', 3)
        ->has('topics.0.examples', 3)
        ->where('topics.1.count', 1));
});

it('saves the owner’s answer as AI knowledge and takes the topic off the list', function () {
    [$owner, $shop] = topicsOwner();
    $topic = inShop($shop, fn () => AssistantQuestionTopic::factory()->for($shop)->create());
    inShop($shop, fn () => AssistantQuestion::factory()->for($shop)->create(['assistant_question_topic_id' => $topic->id]));

    $this->actingAs($owner)->post(route('knowledge.questions.answer', $topic->id), ['title' => 'Refunds', 'body' => 'Within 14 days.'])->assertSessionHasNoErrors();

    inShop($shop, function () {
        expect(KnowledgeEntry::sole()->body)->toBe('Within 14 days.')
            ->and(AssistantQuestionTopic::count())->toBe(0)
            ->and(AssistantQuestion::count())->toBe(0);
    });
});

it('keeps the topic when the answer is missing', function () {
    [$owner, $shop] = topicsOwner();
    $topic = inShop($shop, fn () => AssistantQuestionTopic::factory()->for($shop)->create());

    $this->actingAs($owner)->post(route('knowledge.questions.answer', $topic->id), ['title' => 'Refunds', 'body' => ''])->assertSessionHasErrors('body');

    expect(inShop($shop, fn () => AssistantQuestionTopic::count()))->toBe(1);
});

it('lets the owner dismiss a topic', function () {
    [$owner, $shop] = topicsOwner();
    $topic = inShop($shop, fn () => AssistantQuestionTopic::factory()->for($shop)->create());

    $this->actingAs($owner)->delete(route('knowledge.questions.destroy', $topic->id))->assertRedirect();

    expect(inShop($shop, fn () => AssistantQuestionTopic::count()))->toBe(0);
});

it('is for the owner only', function () {
    [, $shop] = topicsOwner();
    $topic = inShop($shop, fn () => AssistantQuestionTopic::factory()->for($shop)->create());
    $this->actingAs(staffOf($shop));

    $this->get(route('knowledge.questions.index'))->assertForbidden();
    $this->post(route('knowledge.questions.answer', $topic->id), ['title' => 'x', 'body' => 'y'])->assertForbidden();
    $this->delete(route('knowledge.questions.destroy', $topic->id))->assertForbidden();
});

it('does not reach another business’s topics', function () {
    [$owner] = topicsOwner();
    [, $other] = topicsOwner();
    $foreign = inShop($other, fn () => AssistantQuestionTopic::factory()->for($other)->create());

    $this->actingAs($owner)->delete(route('knowledge.questions.destroy', $foreign->id))->assertNotFound();
});
