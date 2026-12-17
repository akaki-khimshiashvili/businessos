<?php

use Anthropic\Client;
use App\Enums\HandoffReason;
use App\Jobs\ProcessMetaWebhook;
use App\Models\AccountPost;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Services\Channels\MetaWebhookParser;
use App\Services\Chat\ChatPresenter;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/*
| Questions about posts: the assistant answers about the business's own posts from their caption and what is written on
| their picture, and never about another page's post (that chat goes to an operator). Meta and Claude are faked.
*/

/**
 * Claude answers with these texts, in order. Returns the requests the app sent it.
 *
 * @param  list<string>  $answers
 */
function claudeSaysAboutPosts(array $answers): ArrayObject
{
    $requests = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler(array_map(fn (string $answer): Response => new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_'.uniqid(),
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-haiku-5-5',
        'content' => [['type' => 'text', 'text' => $answer]],
        'stop_reason' => 'end_turn',
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 2000, 'output_tokens' => 60],
    ])), $answers)));
    $stack->push(Middleware::history($requests));

    config(['services.anthropic.api_key' => 'test-key']);
    app()->instance(Client::class, new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]));

    return $requests;
}

function replyAboutPost(): string
{
    return json_encode(['language' => 'Georgian', 'reply' => 'აქცია კვირამდეა', 'handoff' => 'none', 'order' => ['items' => [], 'phone' => null, 'city' => null, 'address' => null, 'delivery' => null, 'payment' => null]], JSON_UNESCAPED_UNICODE);
}

function postPicture(): string
{
    $image = imagecreatetruecolor(120, 120);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/**
 * @return array{0: Shop, 1: ChannelConnection}
 */
function shopAnsweringAboutPosts(): array
{
    [, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true]]);

    return [$shop, ChannelConnection::factory()->create(['shop_id' => $shop->id])];
}

/**
 * @param  array<string, mixed>  $message
 */
function buyerWritesAboutPost(ChannelConnection $connection, array $message): void
{
    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => 'igsid-1'], 'recipient' => ['id' => $connection->external_id], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => 'm_'.fake()->uuid(), ...$message],
        ]]]],
    ]);
}

/**
 * @return array<string, mixed>
 */
function sharedPost(string $mediaId, string $text = 'როდემდეა?'): array
{
    return ['text' => $text, 'attachments' => [['type' => 'ig_post', 'payload' => ['url' => 'https://cdn.example.com/p.png', 'ig_post_media_id' => $mediaId]]]];
}

beforeEach(function () {
    Notification::fake();
    Storage::fake(config('filesystems.default'));
    config(['businessos.assistant.reply_delay' => 0, 'businessos.assistant.double_check' => false]);
});

it('answers about its own shared post, knowing the caption and what is written on the picture', function () {
    [$shop, $connection] = shopAnsweringAboutPosts();
    Http::fake([
        'cdn.example.com/*' => Http::response(postPicture(), 200, ['Content-Type' => 'image/png']),
        'graph.facebook.com/*/messages' => Http::response(['message_id' => 'm_out']),
        'graph.facebook.com/*/1801*' => Http::response(['caption' => 'საშემოდგომო აქცია', 'permalink' => 'https://www.instagram.com/p/OwnPost1/', 'media_type' => 'IMAGE', 'media_url' => 'https://cdn.example.com/p.png']),
        'graph.facebook.com/*' => Http::response([]),
    ]);
    // Read the picture, look for a catalog product in it, write the reply.
    $requests = claudeSaysAboutPosts([
        'A poster for an autumn sale. "-30% კვირამდე"',
        json_encode(['seen' => 'A sale poster.', 'items' => []]),
        replyAboutPost(),
    ]);

    buyerWritesAboutPost($connection, sharedPost('1801'));

    $context = inShop($shop, fn () => ChatConversation::sole()->messages[0]['context']);
    expect($context['own'])->toBeTrue()
        ->and($context['shows'])->toContain('-30% კვირამდე')
        ->and($context)->not->toHaveKey('foreign');

    $reply = (string) $requests[count($requests) - 1]['request']->getBody();
    $body = json_decode($reply, true);
    expect($body['messages'][0]['content'])
        ->toContain('[post share, our own post: "საშემოდგომო აქცია"]')
        ->toContain('[the picture of our own post: A poster for an autumn sale. "-30% კვირამდე"]')
        ->and($body['system'][0]['text'])->toContain('A note marked "our own post"');
});

it('reads a post’s picture once, however many times it is shared', function () {
    [$shop, $connection] = shopAnsweringAboutPosts();
    Http::fake([
        'cdn.example.com/*' => Http::response(postPicture(), 200, ['Content-Type' => 'image/png']),
        'graph.facebook.com/*/messages' => Http::response(['message_id' => 'm_out']),
        'graph.facebook.com/*/1801*' => Http::response(['caption' => 'აქცია', 'media_type' => 'IMAGE', 'media_url' => 'https://cdn.example.com/p.png']),
        'graph.facebook.com/*' => Http::response([]),
    ]);
    $seen = json_encode(['seen' => 'A sale poster.', 'items' => []]);
    $requests = claudeSaysAboutPosts(['A poster. "-30%"', $seen, replyAboutPost(), $seen, replyAboutPost()]);

    buyerWritesAboutPost($connection, sharedPost('1801'));
    buyerWritesAboutPost($connection, sharedPost('1801', 'სად ხართ?'));

    $reads = collect($requests)->filter(fn (array $call): bool => str_contains((string) $call['request']->getBody(), 'You read a picture a business published'));
    expect($reads)->toHaveCount(1);
});

it('understands a pasted link to its own post', function () {
    [$shop, $connection] = shopAnsweringAboutPosts();
    inShop($shop, fn () => AccountPost::factory()->create(['shop_id' => $shop->id, 'channel_connection_id' => $connection->id, 'external_id' => '1802', 'shortcode' => 'OwnPost2', 'permalink' => 'https://www.instagram.com/p/OwnPost2/', 'caption' => 'ვორქშოფი შაბათს', 'product_id' => null, 'product_source' => null]));
    Http::fake([
        'graph.facebook.com/*/messages' => Http::response(['message_id' => 'm_out']),
        'graph.facebook.com/*' => Http::response([]),
    ]);
    $requests = claudeSaysAboutPosts([replyAboutPost()]);

    buyerWritesAboutPost($connection, ['text' => 'როდისაა? https://www.instagram.com/p/OwnPost2/']);

    expect(inShop($shop, fn () => ChatConversation::sole()->messages[0]['context']))
        ->toMatchArray(['kind' => 'post_share', 'own' => true, 'caption' => 'ვორქშოფი შაბათს'])
        ->and((string) $requests[count($requests) - 1]['request']->getBody())->toContain('our own post');
});

it('recognises a post published after the last hourly sync as its own', function () {
    [$shop, $connection] = shopAnsweringAboutPosts();
    Http::fake([
        'graph.facebook.com/*/messages' => Http::response(['message_id' => 'm_out']),
        'graph.facebook.com/*/media*' => Http::response(['data' => [['id' => '1803', 'caption' => 'ახალი პოსტი', 'permalink' => 'https://www.instagram.com/p/FreshOne1/']]]),
        'graph.facebook.com/*' => Http::response([], 400),
        'cdn.example.com/*' => Http::response('', 404),
    ]);
    claudeSaysAboutPosts([replyAboutPost(), replyAboutPost()]);

    buyerWritesAboutPost($connection, sharedPost('1803'));

    expect(inShop($shop, fn () => ChatConversation::sole()->messages[0]['context']))
        ->toMatchArray(['own' => true, 'caption' => 'ახალი პოსტი'])
        ->not->toHaveKey('foreign');
});

it('gives the chat to an operator, without asking Claude for a reply, for another page’s post', function (array $message) {
    [$shop, $connection] = shopAnsweringAboutPosts();
    Http::fake([
        'cdn.example.com/*' => Http::response('', 404),
        'graph.facebook.com/*/messages' => Http::response(['message_id' => 'm_out']),
        'graph.facebook.com/*' => Http::response([], 400),
    ]);
    $requests = claudeSaysAboutPosts([]);

    buyerWritesAboutPost($connection, $message);

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat->messages[0]['context']['foreign'])->toBeTrue()
        ->and($chat->handoff_reason)->toBe(HandoffReason::Unsure)
        ->and($requests)->toHaveCount(0);
})->with([
    'a shared post' => [sharedPost('9999')],
    'a shared reel' => [['text' => 'ფასი?', 'attachments' => [['type' => 'ig_reel', 'payload' => ['url' => 'https://cdn.example.com/r.mp4', 'reel_video_id' => '9998']]]]],
    'a pasted link' => [['text' => 'ეს რა ღირს? https://www.instagram.com/p/SomebodyElse/']],
    'a story mention' => [['attachments' => [['type' => 'story_mention', 'payload' => ['url' => 'https://cdn.example.com/s.png']]]]],
]);

it('tells the assistant which earlier message the buyer replied to, and shows it in the chat', function () {
    [$shop, $connection] = shopAnsweringAboutPosts();
    Http::fake([
        'graph.facebook.com/*/messages' => Http::sequence()->push(['message_id' => 'm_first'])->push(['message_id' => 'm_second']),
        'graph.facebook.com/*' => Http::response([]),
    ]);
    $requests = claudeSaysAboutPosts([replyAboutPost(), replyAboutPost()]);

    buyerWritesAboutPost($connection, ['text' => 'როდემდე გაქვთ აქცია?']);
    buyerWritesAboutPost($connection, ['text' => 'ზუსტად?', 'reply_to' => ['mid' => 'm_first']]);

    $body = json_decode((string) $requests[count($requests) - 1]['request']->getBody(), true);
    $latest = collect($body['messages'])->where('role', 'user')->last()['content'];
    expect($latest)->toContain('[replying to our earlier message: "')->toContain('აქცია კვირამდეა')->toContain('ზუსტად?');

    $chat = inShop($shop, fn () => ChatConversation::sole());
    $shown = inShop($shop, fn () => collect(app(ChatPresenter::class)->detail($chat)['messages'])->firstWhere('text', 'ზუსტად?'));
    expect($shown['quote']['fromShop'])->toBeTrue()
        ->and($shown['quote']['text'])->toContain('აქცია კვირამდეა')
        ->and($shown)->not->toHaveKey('replyTo');
});

it('keeps a reply to a message the chat does not have', function () {
    [$shop, $connection] = shopAnsweringAboutPosts();
    Http::fake([
        'graph.facebook.com/*/messages' => Http::response(['message_id' => 'm_out']),
        'graph.facebook.com/*' => Http::response([]),
    ]);
    $requests = claudeSaysAboutPosts([replyAboutPost()]);

    buyerWritesAboutPost($connection, ['text' => 'ეს?', 'reply_to' => ['mid' => 'm_from_last_year']]);

    $body = json_decode((string) $requests[0]['request']->getBody(), true);
    expect($body['messages'][0]['content'])->toContain('[replying to an earlier message that cannot be seen here]');
});

it('reads which message a WhatsApp message replies to', function () {
    $messages = app(MetaWebhookParser::class)->parse(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
        'metadata' => ['phone_number_id' => '100'],
        'messages' => [['id' => 'wamid.2', 'from' => '995555123456', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'ეს'], 'context' => ['id' => 'wamid.1']]],
    ]]]]]]);

    expect($messages[0]->replyToMid)->toBe('wamid.1');
});

it('tells the team that an operator is needed', function () {
    expect(__(HandoffReason::Unsure->label(), [], 'ka'))->toBe('ჩატს ოპერატორი სჭირდება')
        ->and(HandoffReason::Unsure->label())->toBe('Operator needed for this chat');
});
