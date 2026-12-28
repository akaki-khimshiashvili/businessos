<?php

use App\Jobs\AnswerChatAutomatically;
use App\Jobs\ProcessMetaWebhook;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\CommentMessage;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/*
| Direct messages to commenters from a post on the Posts page, and the mark of who already got one.
*/

beforeEach(function () {
    Notification::fake();
    Http::preventStrayRequests();
    [$this->owner, $this->shop] = ownerWithShop();
    $this->account = ChannelConnection::factory()->create(['shop_id' => $this->shop->id, 'external_id' => 'ig-1', 'username' => 'ninos']);
    $this->target = ['account' => $this->account->id, 'post' => 'm-1'];
    $this->time = now()->subHour();
    Http::fake([
        'graph.facebook.com/*/messages' => Http::response(['recipient_id' => 'igsid-9', 'message_id' => 'm_out_1']),
        'graph.facebook.com/*/replies' => Http::response(['id' => 'r-1']),
        'graph.facebook.com/*/m-1/comments*' => fn () => Http::response(['data' => [
            ['id' => '11', 'text' => 'ფასი?', 'username' => 'buyer', 'timestamp' => $this->time->toIso8601String(), 'replies' => ['data' => [['id' => '12', 'text' => 'გამარჯობა', 'username' => 'ninos']]]],
            ['id' => '21', 'text' => 'ლამაზია', 'username' => 'old', 'timestamp' => now()->subDays(20)->toIso8601String()],
        ]]),
        'graph.facebook.com/*/11?*' => fn () => Http::response(['id' => '11', 'text' => 'ფასი?', 'timestamp' => $this->time->toIso8601String(), 'from' => ['id' => 'igsid-7', 'username' => 'buyer']]),
        'graph.facebook.com/*' => Http::response(['id' => 'm-1', 'media_type' => 'IMAGE', 'caption' => 'კაბა']),
    ]);
});

function commentArrives(): void
{
    ProcessMetaWebhook::dispatchSync(['object' => 'instagram', 'entry' => [[
        'id' => 'ig-1', 'time' => test()->time->getTimestamp(),
        'changes' => [['field' => 'comments', 'value' => ['id' => '11', 'text' => 'ფასი?', 'from' => ['id' => 'igsid-7', 'username' => 'buyer'], 'media' => ['id' => 'm-1']]]],
    ]]]);
}

function privateReplies(): int
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/messages'))->count();
}

it('shows who was not written to yet, who no longer can be, and nothing on the shop’s own replies', function () {
    commentArrives();

    $this->actingAs($this->owner)->getJson('/posts/feed/post?'.http_build_query($this->target))->assertOk()
        ->assertJsonPath('comments.0.dm.state', 'open')
        ->assertJsonPath('comments.0.replies.0.dm', null)
        ->assertJsonPath('comments.1.dm.state', 'late');
});

it('writes to a commenter from the post and marks the comment', function () {
    commentArrives();
    $chat = inShop($this->shop, fn () => ChatConversation::query()->sole());

    $this->actingAs($this->owner)->postJson('/posts/feed/comments/message', $this->target + ['comment' => '11', 'message' => '120 ₾'])->assertOk()
        ->assertJsonPath('comments.0.dm.state', 'sent')
        ->assertJsonPath('comments.0.dm.automatic', false)
        ->assertJsonPath('comments.0.dm.chat', $chat->id);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/messages') && $request['recipient'] === ['comment_id' => '11'] && $request['message']['text'] === '120 ₾');
    expect($chat->fresh())->pending_comment->toBeNull()->and(collect($chat->fresh()->messages)->last()['text'])->toBe('120 ₾');
});

it('writes to someone whose comment never reached the app, without waking the assistant or the team', function () {
    Queue::fake([AnswerChatAutomatically::class]);

    $this->actingAs($this->owner)->postJson('/posts/feed/comments/message', $this->target + ['comment' => '11', 'message' => 'გამარჯობა'])->assertOk()
        ->assertJsonPath('comments.0.dm.state', 'sent');

    $chat = inShop($this->shop, fn () => ChatConversation::query()->sole());
    expect(array_column($chat->messages, 'text'))->toBe(['ფასი?', 'გამარჯობა'])->and($chat->buyer_name)->toBe('buyer');
    Queue::assertNothingPushed();
    Notification::assertNothingSent();
});

it('does not write twice for one comment', function () {
    commentArrives();
    $send = fn () => $this->actingAs($this->owner)->postJson('/posts/feed/comments/message', $this->target + ['comment' => '11', 'message' => '120 ₾']);

    $send()->assertOk();
    $send()->assertUnprocessable()->assertJsonValidationErrors('message');
    expect(privateReplies())->toBe(1);

    // Also not once the chat is deleted.
    inShop($this->shop, fn () => ChatConversation::query()->sole()->delete());
    $send()->assertUnprocessable();
    expect(privateReplies())->toBe(1);
});

it('refuses a comment older than 7 days without making a chat', function () {
    $this->time = now()->subDays(8);

    $this->actingAs($this->owner)->postJson('/posts/feed/comments/message', $this->target + ['comment' => '11', 'message' => '120 ₾'])->assertUnprocessable();

    expect(privateReplies())->toBe(0)->and(inShop($this->shop, fn () => ChatConversation::query()->count()))->toBe(0);
});

it('leaves the comment unmarked when Meta refuses the message', function () {
    commentArrives();
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['error' => ['message' => 'Already replied', 'code' => 10900]], 400)]);

    $this->actingAs($this->owner)->postJson('/posts/feed/comments/message', $this->target + ['comment' => '11', 'message' => '120 ₾'])->assertStatus(502);

    expect(inShop($this->shop, fn () => CommentMessage::query()->sole()->messaged_at))->toBeNull();
});

it('marks a commenter answered in the Instagram app', function () {
    commentArrives();
    ProcessMetaWebhook::dispatchSync(['object' => 'instagram', 'entry' => [['id' => 'ig-1', 'time' => now()->getTimestampMs(), 'messaging' => [[
        'sender' => ['id' => 'ig-1'], 'recipient' => ['id' => 'igsid-7'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'm_app', 'text' => 'გამარჯობა', 'is_echo' => true],
    ]]]]]);

    $this->actingAs($this->owner)->getJson('/posts/feed/post?'.http_build_query($this->target))->assertJsonPath('comments.0.dm.state', 'sent');
});

it('keeps another shop’s comments and accounts out of reach', function () {
    commentArrives();
    [$stranger] = ownerWithShop();

    $this->actingAs($stranger)->postJson('/posts/feed/comments/message', $this->target + ['comment' => '11', 'message' => 'x'])->assertNotFound();
    expect(privateReplies())->toBe(0);
});

it('can be tried on a demo post without calling Meta', function () {
    $this->account->update(['is_demo' => true]);
    $first = $this->actingAs($this->owner)->getJson('/posts/feed/post?'.http_build_query($this->target))->assertOk()->assertJsonPath('comments.0.dm.state', 'open')->json('comments.0.id');

    $this->postJson('/posts/feed/comments/message', $this->target + ['comment' => $first, 'message' => '45₾'])->assertOk()
        ->assertJsonPath('comments.0.dm.state', 'sent')->assertJsonPath('comments.1.dm.state', 'open');

    expect(privateReplies())->toBe(0);
});

it('keeps a demo post’s sample comments recent enough to write to', function () {
    $this->account->update(['is_demo' => true]);
    $open = fn () => $this->actingAs($this->owner)->getJson('/posts/feed/post?'.http_build_query($this->target))->assertOk();
    $first = $open()->json('comments.0.id');

    $this->travel(11)->days();

    $open()->assertJsonPath('comments.0.id', $first)->assertJsonPath('comments.0.dm.state', 'open')->assertJsonPath('comments.1.dm.state', 'open');
    $this->postJson('/posts/feed/comments/message', $this->target + ['comment' => $first, 'message' => '45₾'])->assertOk()->assertJsonPath('comments.0.dm.state', 'sent');
});
