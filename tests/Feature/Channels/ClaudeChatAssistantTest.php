<?php

use Anthropic\Client;
use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\ChatStatus;
use App\Enums\HandoffReason;
use App\Enums\LeadLevel;
use App\Enums\PromotionType;
use App\Http\Controllers\ChatPhotoController;
use App\Jobs\AnswerChatAutomatically;
use App\Jobs\ProcessMetaWebhook;
use App\Models\Appointment;
use App\Models\AssistantQuestion;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Doctor;
use App\Models\KnowledgeEntry;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductPhoto;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Service;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\ChatHandoffNotification;
use App\Notifications\LeadNotification;
use App\Services\Assistant\AssistantMessage;
use App\Services\Assistant\BuyerGreeting;
use App\Services\Assistant\ChatAssistant;
use App\Services\Assistant\GeorgianEditor;
use App\Services\Assistant\OrderCheck;
use App\Services\Assistant\ReplyGuard;
use App\Services\Assistant\SignOffReplies;
use App\Services\Booking\ClinicTime;
use App\Services\Channels\MetaClient;
use App\Services\Chat\ChatPresenter;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

/*
| With an Anthropic API key set, Claude writes the assistant's answers. Claude's API is faked here: each test
| decides what Claude answers and checks what the app sent it.
*/

/**
 * Claude answers with the given decisions, in order. Returns the requests the app sent to Claude.
 *
 * @param  list<array{reply: string, handoff: string}|Response>  $answers
 */
function claudeAnswers(array $answers): ArrayObject
{
    $requests = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler(array_map(fn (array|Response $answer): Response => $answer instanceof Response ? $answer : new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_'.uniqid(),
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-haiku-5-5',
        'content' => [['type' => 'text', 'text' => json_encode($answer, JSON_UNESCAPED_UNICODE)]],
        'stop_reason' => 'end_turn',
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 900, 'output_tokens' => 40],
    ])), $answers)));
    $stack->push(Middleware::history($requests));

    config(['services.anthropic.api_key' => 'test-key']);
    app()->instance(Client::class, new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]));

    return $requests;
}

/**
 * @return array<string, mixed>
 */
function claudeRequest(ArrayObject $requests, int $index = 0): array
{
    return json_decode((string) $requests[$index]['request']->getBody(), true);
}

/**
 * @return array{0: Shop, 1: ChannelConnection}
 */
function shopForClaude(): array
{
    [, $shop] = ownerWithShop();
    $shop->update(['name' => 'ნინოს ბუტიკი', 'settings' => ['type' => 'clothing', 'ai_replies' => true, 'delivery_fee' => 500, 'payment_methods' => ['bank_transfer', 'cod'], 'payment_details' => 'TBC: GE00TB0000000000000000']]);
    $connection = ChannelConnection::factory()->create(['shop_id' => $shop->id]);

    inShop($shop, function () use ($shop): void {
        $dress = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი საღამოს კაბა', 'sell_price' => 12000]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $dress->id, 'size' => 'M', 'color' => null, 'stock_qty' => 4]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $dress->id, 'size' => 'L', 'color' => null, 'stock_qty' => 0]);
    });

    return [$shop, $connection];
}

function buyerSends(ChannelConnection $connection, string $text): void
{
    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => 'igsid-1'], 'recipient' => ['id' => $connection->external_id], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => 'm_'.fake()->uuid(), 'text' => $text],
        ]]]],
    ]);
}

/**
 * @return list<string>
 */
function repliesSent(): array
{
    return Http::recorded(fn ($request) => str_ends_with($request->url(), '/messages'))->map(fn ($pair) => $pair[0]['message']['text'])->values()->all();
}

beforeEach(function () {
    Notification::fake();
    config(['businessos.assistant.reply_delay' => 0]);
    Http::fake([
        // A test may set $this->sentMid to choose the id Meta answers a sent message with.
        'graph.facebook.com/*/messages' => fn () => Http::response(['recipient_id' => 'igsid-1', 'message_id' => $this->sentMid ?? 'm_'.uniqid()]),
        'graph.facebook.com/*' => Http::response(['name' => 'Nino', 'username' => 'nino.b_92']),
    ]);
});

it('sends Claude’s answer to the buyer, with the shop’s live catalog and the chat as context', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['settings' => [...$shop->settings, 'ai_intro' => 'გამარჯობა! გწერთ მაღაზია „ნინოს ბუტიკი“-ის ავტომატური ასისტენტი. ადამიანთან სასაუბროდ დაწერეთ „ოპერატორი“.']]);
    $requests = claudeAnswers([['reply' => 'შავი საღამოს კაბა 120 ₾ ღირს, M ზომა გვაქვს 😊', 'handoff' => 'none']]);

    buyerSends($connection, 'შავი კაბა რა ღირს?');

    $sent = repliesSent();
    expect($sent)->toHaveCount(1)
        ->and($sent[0])->toContain('ოპერატორი')
        ->and($sent[0])->toContain('120 ₾ ღირს');

    $request = claudeRequest($requests);
    expect($request['model'])->toBe('claude-haiku-5-5')
        ->and($request['output_config']['effort'])->toBe('low')
        ->and($request['output_config']['format']['type'])->toBe('json_schema')
        ->and($request['system'][0]['text'])->toContain('ნინოს ბუტიკი')
        ->toContain('- შავი საღამოს კაბა: 120 ₾ — Size M in stock, Size L sold out')
        ->toContain('5 ₾')
        ->toContain('[bank_transfer]: give these accounts exactly as written')
        ->toContain('TBC: GE00TB0000000000000000')
        ->toContain('[cod]: courier delivery only')
        ->toContain('the delivery fee is 5 ₾ and is added to every courier order')
        ->toContain('Collecting in person is not offered')
        ->toContain('Never write the name of anything that is not in the catalog')
        ->not->toContain('[prepaid_link]')
        ->and($request['output_config']['format']['schema']['properties']['order']['properties']['payment']['anyOf'][0]['enum'])->toBe(['bank_transfer', 'cod'])
        ->and($request['messages'])->toBe([
            ['role' => 'user', 'content' => 'შავი კაბა რა ღირს?'],
            ['role' => 'system', 'content' => "Write the reply in Georgian (Georgian letters only, no Latin letters inside words).\n\nCatalog products the buyer's words seem to point to (check these first; their stock here is exact, trust it over anything said earlier in the chat) (\"sold out\" means it cannot be ordered now):\n- შავი საღამოს კაბა: 120 ₾ — Size M in stock, Size L sold out (no Color to choose: never ask which Color)"],
        ]);

    expect(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBeNull();
});

it('sends the whole conversation on the next message, the shop’s replies as Claude’s own', function () {
    [, $connection] = shopForClaude();
    $requests = claudeAnswers([
        ['reply' => '120 ₾ ღირს.', 'handoff' => 'none'],
        ['reply' => 'M ზომა გვაქვს.', 'handoff' => 'none'],
    ]);

    buyerSends($connection, 'რა ღირს შავი კაბა?');
    buyerSends($connection, 'M ზომა გაქვთ?');

    $messages = claudeRequest($requests, 1)['messages'];
    expect(array_column($messages, 'role'))->toBe(['user', 'assistant', 'user', 'system'])
        ->and($messages[2]['content'])->toBe('M ზომა გაქვთ?');
});

it('shows Claude the question without the greeting in front of it', function (string $text, string $read) {
    [, $connection] = shopForClaude();
    config(['businessos.assistant.double_check' => false]);
    $requests = claudeAnswers([['reply' => 'გვაქვს კაბები.', 'handoff' => 'none'], ['reply' => 'გვაქვს კაბები.', 'handoff' => 'none']]);

    buyerSends($connection, $text);

    expect(claudeRequest($requests)['messages'][0]['content'])->toBe($read);
})->with([
    'Georgian' => ['გამარჯობა! რას ყიდით?', 'რას ყიდით?'],
    'no punctuation' => ['გამარჯობა რა გაქვთ', 'რა გაქვთ'],
    'Latin letters' => ['gamarjoba ras yidit', 'ras yidit'],
    'English' => ['Hi! What do you sell?', 'What do you sell?'],
    'only a greeting' => ['გამარჯობა', 'გამარჯობა'],
    'a word that starts like one' => ['history of my order?', 'history of my order?'],
]);

it('asks once more when Claude only greets back to a buyer who already asked something', function () {
    [, $connection] = shopForClaude();
    config(['businessos.assistant.double_check' => false]);
    $requests = claudeAnswers([['reply' => 'გამარჯობა! რით შემიძლია დაგეხმაროთ?', 'handoff' => 'none'], ['reply' => 'ვყიდით კაბებს.', 'handoff' => 'none'], ['reply' => 'ვყიდით კაბებს.', 'handoff' => 'none']]);

    buyerSends($connection, 'გამარჯობა რა გაქვთ');

    expect(json_encode(claudeRequest($requests, 1), JSON_UNESCAPED_UNICODE))->toContain('Do not reply with only a greeting')
        ->and(implode("\n", repliesSent()))->toContain('ვყიდით კაბებს.')->not->toContain('დაგეხმაროთ');
});

it('tells a reply that left the question unanswered from one that rightly only greets', function (string $reply, string $buyer, bool $unanswered) {
    expect(BuyerGreeting::leftUnanswered($reply, $buyer))->toBe($unanswered);
})->with([
    'question after a greeting' => ['გამარჯობა! რით შემიძლია დაგეხმაროთ?', 'გამარჯობა! რას ყიდით?', true],
    'question in a second message' => ['Hi! How can I help? 😊', "hi\nwhat do you sell", true],
    'only a greeting' => ['გამარჯობა! რით შემიძლია დაგეხმაროთ?', 'გამარჯობა', false],
    'two greetings' => ['გამარჯობა! რით შემიძლია დაგეხმაროთ?', "gamarjoba\nსალამი", false],
    'how are you' => ['გამარჯობა! რით შემიძლია დაგეხმაროთ?', 'გამარჯობა, როგორ ხართ?', false],
    'a real answer' => ['გვაქვს კაბები. კიდევ რით შემიძლია დაგეხმაროთ?', 'გამარჯობა რა გაქვთ', false],
]);

it('asks for the reply in the buyer’s language', function (string $text, string $language) {
    [, $connection] = shopForClaude();
    $requests = claudeAnswers([['reply' => '…', 'handoff' => 'none']]);

    buyerSends($connection, $text);

    // Latin-letter Georgian names the dress too ("kaba"), so the note may go on with the product it points to.
    $note = collect(claudeRequest($requests)['messages'])->last();

    expect($note['role'])->toBe('system')
        ->and($note['content'])->toStartWith("Write the reply in {$language}.")
        ->and(claudeRequest($requests)['output_config']['format']['schema']['required'][0])->toBe('language');
})->with([
    'russian' => ['Сколько стоит черное платье?', "the language of the buyer's latest message, the same language they wrote in (English only if they wrote English)"],
    'turkish, with words that look like Georgian in Latin letters' => ['Siyah elbise var mı ki, fiyatı ne kadar?', "the language of the buyer's latest message, the same language they wrote in (English only if they wrote English)"],
    'armenian' => ['Սև զգեստը ինչ արժե՞', "the language of the buyer's latest message, the same language they wrote in (English only if they wrote English)"],
    'georgian in latin letters' => ['gamarjoba, shavi kaba ra girs?', 'Georgian (Georgian letters only, no Latin letters inside words)'],
]);

it('answers in the language of the latest message, whatever the chat was in before', function (array $texts, string $language) {
    [, $connection] = shopForClaude();
    $requests = claudeAnswers(array_fill(0, 6, ['reply' => '…', 'handoff' => 'none']));

    foreach ($texts as $text) {
        buyerSends($connection, $text);
    }

    $last = claudeRequest($requests, count($requests) - 1);
    $note = collect($last['messages'])->last();

    expect($note['content'])->toStartWith("Write the reply in {$language}");
})->with([
    'english' => [['Do you deliver to Batumi?'], 'English.'],
    'english after georgian' => [['გამარჯობა, შავი კაბა რა ღირს?', 'sorry, can you write in english?'], 'English.'],
    'georgian after english' => [['how much is the black dress?', 'M ზომა გაქვთ?'], 'Georgian (Georgian letters only'],
    'latin-letter georgian after english' => [['how much is the black dress?', 'M zoma gaqvt?'], 'Georgian (Georgian letters only'],
    'english greeting before latin-letter georgian' => [['hello, shavi kaba ra girs?'], 'Georgian (Georgian letters only'],
    'a bare size keeps english' => [['do you have the black dress?', 'M'], 'English.'],
    'a bare size keeps georgian' => [['შავი კაბა გაქვთ?', 'M'], 'Georgian (Georgian letters only'],
]);

it('sends an English reply to an English message in a chat that started in Georgian, without asking again', function () {
    [$shop, $connection] = shopForClaude();
    $requests = claudeAnswers([
        ['language' => 'Georgian', 'reply' => '120 ₾ ღირს.', 'handoff' => 'none', 'order' => null],
        ['language' => 'English', 'reply' => 'Yes, we deliver to Batumi.', 'handoff' => 'none', 'order' => null],
    ]);

    buyerSends($connection, 'გამარჯობა, შავი კაბა რა ღირს?');
    buyerSends($connection, 'Do you deliver to Batumi?');

    $chat = inShop($shop, fn () => ChatConversation::sole());

    expect($requests)->toHaveCount(2)
        ->and($chat->handoff_reason)->toBeNull()
        ->and($chat->buyerLocale())->toBe('en')
        ->and(collect(repliesSent())->last())->toContain('Yes, we deliver to Batumi.');
});

it('asks once more when a buyer writing in another alphabet gets a reply in English', function () {
    [, $connection] = shopForClaude();
    $requests = claudeAnswers([
        ['language' => 'English', 'reply' => 'The black dress costs 120 ₾.', 'handoff' => 'none', 'order' => null],
        ['language' => 'Armenian', 'reply' => 'Սև զգեստն արժե 120 ₾։', 'handoff' => 'none', 'order' => null],
    ]);

    buyerSends($connection, 'Սև զգեստը ինչ արժե՞');

    expect($requests)->toHaveCount(2)
        ->and(repliesSent()[0])->toEndWith('Սև զգեստն արժե 120 ₾։')->not->toContain('The black dress');
});

it('adds the total in the buyer’s language when it is neither Georgian nor English', function () {
    [, $connection] = shopForClaude();
    claudeAnswers([['language' => 'Russian', ...finishedDressOrder('Черное вечернее платье, M, 1 шт.')]]);

    buyerSends($connection, 'Черное платье M, 592159966, Тбилиси, Чавчавадзе 12, переводом');

    expect(repliesSent()[0])->toContain("Черное вечернее платье, M, 1 шт.\nИтого к оплате: 125 ₾");
});

it('only records a way to pay that the shop accepts', function () {
    [$shop, $connection] = shopForClaude();
    $dress = inShop($shop, fn () => Product::query()->where('name', 'შავი საღამოს კაბა')->sole());
    claudeAnswers([[
        'reply' => 'ონლაინ გადახდა არ გვაქვს, გადმორიცხვა ან ნაღდი კურიერთან?',
        'handoff' => 'none',
        'order' => ['items' => [['product' => 'შავი საღამოს კაბა', 'size' => 'M', 'color' => null, 'quantity' => 1]], 'phone' => null, 'city' => null, 'address' => null, 'payment' => 'prepaid_link'],
    ]]);

    buyerSends($connection, 'ონლაინ გადავიხდი');

    expect(inShop($shop, fn () => ChatConversation::sole())->extracted['payment'])->toBeNull();
});

it('lets buyers collect the order in person, without the delivery fee, when the shop takes cash at pickup', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['address' => 'ჭავჭავაძის 1', 'city' => 'თბილისი', 'settings' => [...$shop->settings, 'payment_methods' => ['cod', 'cash']]]);
    $requests = claudeAnswers([['reply' => '…', 'handoff' => 'none', 'order' => ['items' => [], 'phone' => null, 'city' => null, 'address' => null, 'delivery' => 'pickup', 'payment' => 'cash']]]);

    buyerSends($connection, 'თვითონ გამოვიტან');

    $request = claudeRequest($requests);
    expect($request['system'][0]['text'])->toContain('- Collect it in person [pickup] at ჭავჭავაძის 1, თბილისი: no delivery fee and no address needed.')
        ->and($request['output_config']['format']['schema']['properties']['order']['properties']['delivery']['anyOf'][0]['enum'])->toBe(['courier', 'pickup'])
        ->and(inShop($shop, fn () => ChatConversation::sole())->extracted)->toMatchArray(['delivery' => 'pickup', 'payment' => 'cash']);
});

it('sends Claude only the latest messages, with the order worked out so far as its memory', function () {
    [$shop, $connection] = shopForClaude();
    $dress = inShop($shop, fn () => Product::query()->where('name', 'შავი საღამოს კაბა')->sole());
    $order = ['items' => [['product' => 'შავი საღამოს კაბა', 'size' => 'M', 'color' => null, 'quantity' => 1]], 'phone' => '592159966', 'city' => 'თბილისი', 'address' => 'ჭავჭავაძის 12', 'delivery' => 'courier', 'payment' => null];
    $requests = claudeAnswers(array_fill(0, 10, ['reply' => 'კარგი!', 'handoff' => 'none', 'order' => $order]));

    foreach (range(1, 10) as $turn) {
        buyerSends($connection, "შეტყობინება {$turn}");
    }

    $last = claudeRequest($requests, 9)['messages'];
    $note = end($last)['content'];
    expect(count($last))->toBeLessThanOrEqual(13)
        ->and($last[0]['role'])->toBe('user')
        ->and(collect($last)->pluck('content')->implode(' '))->not->toContain('შეტყობინება 1 ')->toContain('შეტყობინება 10')
        ->and($note)->toContain('Order so far')
        ->toContain('შავი საღამოს კაბა, size M × 1')
        ->toContain('- phone: +995592159966')
        ->toContain('- delivery: courier')
        ->not->toContain('- payment:');
});

it('finds the product by the name Claude gives, and never guesses between similar names', function () {
    [$shop, $connection] = shopForClaude();
    [$jeans] = inShop($shop, fn () => [
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'მაღალწელიანი ჯინსი', 'sell_price' => 8900]),
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'ბავშვის კომბინეზონი', 'sell_price' => 4500]),
        Product::factory()->create(['shop_id' => $shop->id, 'name' => 'ლინის კაბა', 'sell_price' => 9900]),
    ]);
    claudeAnswers([['reply' => '…', 'handoff' => 'none', 'order' => ['items' => [
        ['product' => 'ჯინსი', 'size' => '32', 'color' => 'ლურჯი', 'quantity' => 1],
        ['product' => 'კაბა', 'size' => null, 'color' => null, 'quantity' => 1],
    ], 'phone' => null, 'city' => null, 'address' => null, 'delivery' => null, 'payment' => null]]]);

    buyerSends($connection, 'ჯინსები თუ გაქვთ, 32');

    expect(inShop($shop, fn () => ChatConversation::sole())->extracted['items'])->toBe([
        ['productId' => $jeans->id, 'name' => 'მაღალწელიანი ჯინსი', 'size' => '32', 'color' => 'ლურჯი', 'quantity' => 1],
    ]);
});

it('keeps catalog numbers out of the reply', function () {
    [, $connection] = shopForClaude();
    claudeAnswers([['reply' => 'შავი საღამოს კაბა (#18) 120 ₾ ღირს.', 'handoff' => 'none']]);

    buyerSends($connection, 'შავი კაბა რა ღირს?');

    expect(repliesSent()[0])->toContain('შავი საღამოს კაბა 120 ₾ ღირს.')->not->toContain('#18');
});

it('passes a complete order to a person with Claude’s summary', function () {
    [$shop, $connection] = shopForClaude();
    claudeAnswers([['reply' => 'შავი საღამოს კაბა, M — 120 ₾ + მიტანა 5 ₾.', 'handoff' => 'order_ready']]);

    buyerSends($connection, 'შავი კაბა M ზომა მინდა, 599123456, თბილისი, ვაჟა-ფშაველას 12');

    expect(repliesSent()[0])->toContain('120 ₾ + მიტანა 5 ₾')
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::OrderReady);
});

it('shows the team the order as Claude understood it, not the keyword guess', function () {
    [$shop, $connection] = shopForClaude();
    $glasses = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი მზის სათვალე', 'sell_price' => 4500]));
    $dress = inShop($shop, fn () => Product::query()->where('name', 'შავი საღამოს კაბა')->sole());
    claudeAnswers([[
        'reply' => 'შავი საღამოს კაბა, M — 120 ₾ + მიტანა 5 ₾ = 125 ₾.',
        'handoff' => 'order_ready',
        'order' => [
            'items' => [['product' => 'შავი საღამოს კაბა', 'size' => 'M', 'color' => null, 'quantity' => 1]],
            'phone' => '592159966',
            'city' => 'თბილისი',
            'address' => 'ალექსანდრე ყაზბეგის გამზირი 11ა',
            'delivery' => 'courier',
            'payment' => 'bank_transfer',
        ],
    ], ['reply' => 'მადლობა თქვენ! 😊', 'handoff' => 'none']]);

    buyerSends($connection, 'შავი მინდა M ზომა, 592159966, თბილისი, ალექსანდრე ყაზბეგის გამზირი 11ა');

    $expected = [
        'phone' => '+995592159966',
        'city' => 'თბილისი',
        'address' => 'ალექსანდრე ყაზბეგის გამზირი 11ა',
        'items' => [['productId' => $dress->id, 'name' => 'შავი საღამოს კაბა', 'size' => 'M', 'color' => null, 'quantity' => 1]],
        'delivery' => 'courier',
        'payment' => 'bank_transfer',
        'source' => 'assistant',
    ];
    expect(inShop($shop, fn () => ChatConversation::sole())->extracted)->toBe($expected);

    // The chat is with a person now; the buyer's "thanks, black" must not swap the order for the sunglasses.
    buyerSends($connection, 'მადლობა, შავი');

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat->extracted)->toBe($expected)
        ->and(array_column($chat->extracted['items'], 'productId'))->not->toContain($glasses->id);
});

/**
 * A chat handed to the team a moment ago, with the order the AI assistant worked out.
 *
 * @param  list<array{productId: int, name: string, size: string|null, color: string|null, quantity: int}>  $items
 */
function chatWithAssistantOrder(Shop $shop, ChannelConnection $connection, array $items): void
{
    inShop($shop, fn () => ChatConversation::factory()->create([
        'shop_id' => $shop->id,
        'channel_connection_id' => $connection->id,
        'external_thread_id' => 'igsid-1',
        'status' => ChatStatus::Open,
        'handler' => ChatConversation::HANDLER_PERSON,
        'handoff_reason' => HandoffReason::OrderReady,
        'handoff_at' => now()->subMinutes(5),
        'request_started_at' => now()->subMinutes(10),
        'last_message_at' => now()->subMinutes(5),
        'last_buyer_message_at' => now()->subMinutes(5),
        'messages' => [['author' => 'Nino', 'fromShop' => false, 'text' => 'გამარჯობა', 'time' => null, 'mid' => 'm_old', 'at' => now()->subMinutes(10)->toIso8601String()]],
        'extracted' => ['phone' => null, 'city' => null, 'address' => null, 'items' => $items, 'delivery' => null, 'payment' => null, 'source' => 'assistant'],
    ]));
}

it('does not fill the assistant’s empty order with the keyword guess', function () {
    [$shop, $connection] = shopForClaude();
    chatWithAssistantOrder($shop, $connection, []);

    buyerSends($connection, 'შავი საღამოს კაბა გაქვთ?');

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat->extracted['items'])->toBe([])
        ->and($chat->extracted['source'])->toBe('assistant');
});

it('keeps the assistant’s product when the buyer’s new words name another one', function () {
    [$shop, $connection] = shopForClaude();
    inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'ტყავის ჩანთა', 'sell_price' => 9000]));
    $dress = inShop($shop, fn () => Product::query()->where('name', 'შავი საღამოს კაბა')->sole());
    $items = [['productId' => $dress->id, 'name' => 'შავი საღამოს კაბა', 'size' => 'M', 'color' => null, 'quantity' => 1]];
    chatWithAssistantOrder($shop, $connection, $items);

    buyerSends($connection, 'ტყავის ჩანთაც გაქვთ?');

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat->extracted['items'])->toBe($items)
        ->and($chat->extracted['source'])->toBe('assistant');
});

it('saves the assistant’s reply once when Meta echoes it back under another id', function () {
    [$shop, $connection] = shopForClaude();
    claudeAnswers([['reply' => '120 ₾ ღირს.', 'handoff' => 'none']]);
    $number = '33122999922798011762194706690211840';
    $encode = fn (string $id): string => str_replace(['Z', '='], ['ZA', 'ZD'], base64_encode($id));
    $this->sentMid = $encode("ig_dm_item:1:IGMessageID:{$connection->external_id}:3402823:{$number}");

    buyerSends($connection, 'შავი კაბა რა ღირს?');
    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => $connection->external_id], 'recipient' => ['id' => 'igsid-1'], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => $encode("new_ig_dm_item:1:IGMessageID:{$connection->external_id}:3402823:{$number}"), 'text' => 'echo', 'is_echo' => true],
        ]]]],
    ]);

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat->messages)->toHaveCount(2)
        ->and($chat->handoff_reason)->toBeNull();
});

it('keeps answering after handing a finished order to the team, until someone from the team writes', function () {
    [$shop, $connection] = shopForClaude();
    $requests = claudeAnswers([
        ['reply' => 'შავი საღამოს კაბა, M — 120 ₾.', 'handoff' => 'order_ready'],
        ['reply' => 'გამარჯობა! თქვენი შეკვეთა გუნდთანაა. კიდევ რამე ხომ არ გაინტერესებთ?', 'handoff' => 'none'],
    ]);

    buyerSends($connection, 'შავი კაბა M, 592159966, თბილისი, ჭავჭავაძის 1');
    Notification::assertSentTimes(ChatHandoffNotification::class, 1);

    buyerSends($connection, 'გამარჯობა');

    $sent = repliesSent();
    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($sent)->toHaveCount(2)
        ->and($sent[1])->toBe('გამარჯობა! თქვენი შეკვეთა გუნდთანაა. კიდევ რამე ხომ არ გაინტერესებთ?')
        ->and(collect(claudeRequest($requests, 1)['messages'])->last()['content'])->toContain('already with the team')
        ->and($chat->handoff_reason)->toBe(HandoffReason::OrderReady)
        ->and($chat->section(true))->toBe('person');
    Notification::assertSentTimes(ChatHandoffNotification::class, 1);

    // Someone from the team writes: from now on the assistant leaves the chat to them.
    $owner = $shop->recipients()->firstOrFail();
    $this->actingAs($owner)->post("/inbox/{$chat->id}/reply", ['text' => 'დავადასტურეთ, ხვალ მოგიტანთ!'])->assertSessionHasNoErrors();
    buyerSends($connection, 'მადლობა!');

    expect($requests)->toHaveCount(2)
        ->and(repliesSent())->toHaveCount(3);
});

it('passes the chat on with the new reason when the buyer of a handed-over order asks for a person', function () {
    [$shop, $connection] = shopForClaude();
    claudeAnswers([
        ['reply' => 'შავი საღამოს კაბა, M — 120 ₾.', 'handoff' => 'order_ready'],
        ['reply' => '', 'handoff' => 'return'],
    ]);

    buyerSends($connection, 'შავი კაბა M, 592159966, თბილისი, ჭავჭავაძის 1');
    buyerSends($connection, 'მოიცა, ერთი ძველი შეკვეთა დაზიანებული მომივიდა');

    expect(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Return);
    Notification::assertSentTimes(ChatHandoffNotification::class, 2);
});

it('hands over when Claude is not sure, without a reply of its own', function () {
    [$shop, $connection] = shopForClaude();
    claudeAnswers(array_fill(0, 2, ['reply' => '', 'handoff' => 'unsure']));

    buyerSends($connection, 'ფასდაკლება გაქვთ?');

    expect(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Unsure);
});

it('does not ask Claude when the buyer wants a person', function () {
    [$shop, $connection] = shopForClaude();
    $requests = claudeAnswers([]);

    buyerSends($connection, 'ოპერატორთან დამაკავშირეთ');

    expect($requests)->toHaveCount(0)
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Requested);
});

it('falls back to the rule-based answer when Claude’s API fails', function () {
    [$shop, $connection] = shopForClaude();
    claudeAnswers([new Response(529, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']]))]);

    buyerSends($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(repliesSent())->toHaveCount(1)
        ->and(repliesSent()[0])->toContain('120');
});

it('keeps using the rule-based assistant while no API key is set', function () {
    [, $connection] = shopForClaude();
    config(['services.anthropic.api_key' => null]);
    app()->instance(Client::class, Mockery::mock(Client::class)->shouldNotReceive('messages')->getMock());

    buyerSends($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(repliesSent()[0])->toContain('120');
});

/**
 * Claude's answer for a complete order of the black dress (size M, courier, bank transfer) with the given reply.
 *
 * @return array{reply: string, handoff: string, order: array<string, mixed>}
 */
function finishedDressOrder(string $reply, string $size = 'M', string $handoff = 'order_ready'): array
{
    return ['reply' => $reply, 'handoff' => $handoff, 'order' => [
        'items' => [['product' => 'შავი საღამოს კაბა', 'size' => $size, 'color' => null, 'quantity' => 1]],
        'phone' => '592159966', 'city' => 'თბილისი', 'address' => 'ჭავჭავაძის 12', 'delivery' => 'courier', 'payment' => 'bank_transfer',
    ]];
}

it('sends a finished order that passes the free checks without asking again, adding the total when the reply leaves it out', function () {
    [$shop, $connection] = shopForClaude();
    $requests = claudeAnswers([finishedDressOrder('შავი საღამოს კაბა, M, 1 ცალი.')]);

    buyerSends($connection, 'შავი კაბა M, 592159966, თბილისი, ჭავჭავაძის 12, გადმორიცხვით');

    expect($requests)->toHaveCount(1)
        ->and(repliesSent()[0])->toContain("შავი საღამოს კაბა, M, 1 ცალი.\nგადასახდელი ჯამი: 125 ₾")
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::OrderReady);
});

it('lets the model fix its own finished order, told what is wrong', function () {
    [$shop, $connection] = shopForClaude();
    $requests = claudeAnswers([
        finishedDressOrder('შავი საღამოს კაბა, M — სულ 120 ₾.'),
        finishedDressOrder('შავი საღამოს კაბა, M — 120 ₾ + მიტანა 5 ₾ = 125 ₾.'),
    ]);

    buyerSends($connection, 'შავი კაბა M, 592159966, თბილისი, ჭავჭავაძის 12, გადმორიცხვით');

    $retry = claudeRequest($requests, 1);
    expect($requests)->toHaveCount(2)
        ->and($retry['model'])->toBe('claude-haiku-5-5')
        ->and($retry['system'][0]['cache_control'])->toBe(['type' => 'ephemeral'])
        ->and(end($retry['messages'])['content'])->toContain('Problems found')->toContain('come to 125 ₾')
        ->and(repliesSent()[0])->toContain('= 125 ₾');
});

it('gives a finished order to a person when the fix still has a problem, without trying a stronger model', function () {
    [$shop, $connection] = shopForClaude();
    $requests = claudeAnswers([
        finishedDressOrder('შავი საღამოს კაბა, M — სულ 120 ₾.'),
        finishedDressOrder('შავი საღამოს კაბა, M — სულ 120 ₾, ჯამი.'),
    ]);

    buyerSends($connection, 'შავი კაბა M, 592159966, თბილისი, ჭავჭავაძის 12, გადმორიცხვით');

    expect($requests)->toHaveCount(2)
        ->and(claudeRequest($requests, 1)['model'])->toBe('claude-haiku-5-5')
        ->and(implode("\n", repliesSent()))->not->toContain('120 ₾')
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Unsure);
});

it('lets the fix tell the buyer a size is sold out instead of handing over an order that cannot be filled', function () {
    [$shop, $connection] = shopForClaude();
    claudeAnswers([
        finishedDressOrder('შავი საღამოს კაბა, L — 125 ₾.', size: 'L'),
        finishedDressOrder('სამწუხაროდ L ზომა ამოიწურა, M გვაქვს. M ზომა მოგერგებათ?', size: 'L', handoff: 'none'),
    ]);

    buyerSends($connection, 'შავი კაბა L, 592159966, თბილისი, ჭავჭავაძის 12, გადმორიცხვით');

    expect(repliesSent()[0])->toContain('L ზომა ამოიწურა')
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBeNull();
});

it('gives a finished order with a problem to a person when the fix cannot be reached', function () {
    [$shop, $connection] = shopForClaude();
    $overloaded = fn (): Response => new Response(529, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']]));
    claudeAnswers([
        finishedDressOrder('შავი საღამოს კაბა, M — სულ 120 ₾.'),
        $overloaded(),
        $overloaded(),
        $overloaded(),
    ]);

    buyerSends($connection, 'შავი კაბა M, 592159966, თბილისი, ჭავჭავაძის 12, გადმორიცხვით');

    expect(implode("\n", repliesSent()))->not->toContain('120 ₾')
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Unsure);
});

it('reads lari amounts in a reply, without joining a phone number to a price', function () {
    expect(OrderCheck::amounts('119 ₾ + 6 ₾ = 125 ₾, ტელ. 592159966 89 ₾, სულ 1 250,50 ₾'))
        ->toBe([11900, 600, 12500, 8900, 125050]);
});

it('sends Claude at most 4,000 characters of one message', function () {
    [, $connection] = shopForClaude();
    $requests = claudeAnswers([['reply' => 'გმადლობთ!', 'handoff' => 'none']]);

    buyerSends($connection, str_repeat('ა', 5000));

    $sent = collect(claudeRequest($requests)['messages'])->firstWhere('role', 'user')['content'];
    expect(mb_strlen($sent))->toBe(4001)
        ->and($sent)->toEndWith('…');
});

/**
 * Grows the shop's catalog past the size that is sent whole, with a pair of boots among the extra products.
 */
function bigCatalog(Shop $shop): void
{
    inShop($shop, function () use ($shop): void {
        Product::factory()->count(40)->sequence(fn ($sequence) => ['name' => "Item {$sequence->index}"])->create(['shop_id' => $shop->id, 'sell_price' => 1000]);
        $boots = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'ზამთრის ჩექმა', 'sell_price' => 21900]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $boots->id, 'size' => '38', 'color' => null, 'stock_qty' => 2]);
    });
}

it('sends a big catalog as an index, with sizes and stock only for the products in the chat', function () {
    [$shop, $connection] = shopForClaude();
    bigCatalog($shop);
    $requests = claudeAnswers([['reply' => 'შავი საღამოს კაბა 120 ₾ ღირს, M ზომა გვაქვს', 'handoff' => 'none', 'lookup' => []]]);

    buyerSends($connection, 'შავი საღამოს კაბა რა ღირს?');

    $request = claudeRequest($requests);
    $note = collect($request['messages'])->last()['content'];

    expect($request['system'][0]['text'])
        ->toContain('Catalog index')
        ->toContain('- შავი საღამოს კაბა: 120 ₾')
        ->toContain('- ზამთრის ჩექმა: 219 ₾')
        ->not->toContain('Size M in stock')
        ->and($note)->toContain('Details of the products in this chat')
        ->toContain('- შავი საღამოს კაბა: 120 ₾ — Size M in stock, Size L sold out')
        ->not->toContain('ზამთრის ჩექმა')
        ->and($request['output_config']['format']['schema']['required'])->toContain('lookup');
});

it('gives Claude the details of a product it looks up in the index, then sends its answer', function () {
    [$shop, $connection] = shopForClaude();
    bigCatalog($shop);
    $requests = claudeAnswers([
        ['reply' => '', 'handoff' => 'none', 'lookup' => ['ზამთრის ჩექმა']],
        ['reply' => 'ზამთრის ჩექმა 38 ზომაში გვაქვს, 219 ₾', 'handoff' => 'none', 'lookup' => []],
    ]);

    buyerSends($connection, 'boots 38 size?');

    expect($requests)->toHaveCount(2)
        ->and(collect(claudeRequest($requests, 1)['messages'])->last()['content'])
        ->toContain('Details you asked for')
        ->toContain('- ზამთრის ჩექმა: 219 ₾ — Size 38 in stock')
        ->and(repliesSent()[0])->toContain('ზამთრის ჩექმა 38 ზომაში გვაქვს');
});

it('sends a small catalog whole, without the index', function () {
    [, $connection] = shopForClaude();
    $requests = claudeAnswers([['reply' => 'გვაქვს!', 'handoff' => 'none']]);

    buyerSends($connection, 'შავი საღამოს კაბა რა ღირს?');

    $request = claudeRequest($requests);
    expect($request['system'][0]['text'])->not->toContain('Catalog index')
        ->and($request['output_config']['format']['schema']['required'])->not->toContain('lookup');
});

it('keeps taking the order when the shop has not set a delivery fee, and notes a day the buyer asks for', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['settings' => collect($shop->settings)->except('delivery_fee')->all()]);
    $requests = claudeAnswers([['reply' => 'მიწოდების ფასს გუნდი დაგიზუსტებთ.', 'handoff' => 'none', 'order' => null]]);

    buyerSends($connection, 'რა ღირს მიწოდება ბათუმში? შაბათს მინდა');

    expect(claudeRequest($requests)['system'][0]['text'])
        ->toContain('the team tells the buyer the delivery fee and day when it confirms the order')
        ->toContain('use "none", never "unsure", for this')
        ->toContain('When the buyer asks for a particular day or time, do not promise it and do not ignore it');
});

it('does not add the missing-fee rule when the shop has a delivery fee', function () {
    [, $connection] = shopForClaude();
    $requests = claudeAnswers([['reply' => 'მიწოდება 5 ₾-ია.', 'handoff' => 'none', 'order' => null]]);

    buyerSends($connection, 'მიწოდება რა ღირს?');

    expect(claudeRequest($requests)['system'][0]['text'])->not->toContain('never "unsure", for this');
});

it('tells Claude a product without sizes or colors has none, so it does not confirm one', function () {
    [$shop, $connection] = shopForClaude();
    inShop($shop, function () use ($shop): void {
        $scarf = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'აბრეშუმის შარფი', 'sell_price' => 4500]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $scarf->id, 'size' => null, 'color' => null, 'stock_qty' => 3]);
    });
    $requests = claudeAnswers([['reply' => 'შარფი 45 ₾ ღირს.', 'handoff' => 'none', 'order' => null]]);

    buyerSends($connection, 'შარფი M ზომაში გაქვთ?');

    expect(claudeRequest($requests)['system'][0]['text'])
        ->toContain('- აბრეშუმის შარფი: 45 ₾ — in stock (one version: no Size or Color to choose; never offer or confirm one)')
        ->not->toContain('შავი საღამოს კაბა: 120 ₾ — Size M in stock, Size L sold out (one version');
});

it('asks Claude once more when its reply comes back in the wrong language', function () {
    [, $connection] = shopForClaude();
    $requests = claudeAnswers([
        ['reply' => 'Вечернее платье стоит 120 ₾.', 'handoff' => 'none', 'order' => null],
        ['reply' => 'შავი საღამოს კაბა 120 ₾ ღირს.', 'handoff' => 'none', 'order' => null],
    ]);

    buyerSends($connection, 'შავი კაბა რა ღირს?');

    expect($requests)->toHaveCount(2)
        ->and(end(claudeRequest($requests, 1)['messages'])['content'])->toContain('Your previous answer was in the wrong language')
        ->and(repliesSent()[0])->toContain('120 ₾ ღირს')->not->toContain('Вечернее');
});

it('keeps a reply in Georgian letters to Georgian typed in Latin letters that the keyword guess read as English', function () {
    [$shop, $connection] = shopForClaude();
    $requests = claudeAnswers([['language' => 'Georgian', 'reply' => 'კი, გვაქვს.', 'handoff' => 'none', 'order' => null]]);

    buyerSends($connection, 'dzalian lamazia, M aris?');

    $chat = inShop($shop, fn () => ChatConversation::sole());

    expect($requests)->toHaveCount(1)
        ->and($chat->handoff_reason)->toBeNull()
        ->and(repliesSent()[0])->toContain('კი, გვაქვს.');
});

it('still asks once more when an English message gets a reply in Georgian letters', function () {
    [, $connection] = shopForClaude();
    $requests = claudeAnswers([
        ['language' => 'English', 'reply' => 'კი, გვაქვს.', 'handoff' => 'none', 'order' => null],
        ['language' => 'English', 'reply' => 'Yes, we have it in M.', 'handoff' => 'none', 'order' => null],
    ]);

    buyerSends($connection, 'Do you have it in M?');

    expect($requests)->toHaveCount(2)
        ->and(repliesSent()[0])->toContain('Yes, we have it in M.');
});

it('shows Claude what the owner wrote first when the buyer answers it', function () {
    [$shop, $connection] = shopForClaude();
    $requests = claudeAnswers([['reply' => 'შავი საღამოს კაბა 120 ₾ ღირს.', 'handoff' => 'none', 'order' => null]]);

    // The owner wrote first from the Instagram app, then handed the chat to the assistant.
    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => $connection->external_id], 'recipient' => ['id' => 'igsid-1'], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => 'm_owner', 'text' => 'შავი საღამოს კაბა ისევ შემოვიდა!', 'is_echo' => true],
        ]]]],
    ]);
    buyerSends($connection, 'რა ღირს?');
    inShop($shop, function (): void {
        $chat = ChatConversation::sole();
        $chat->resumeAi();
        $chat->save();
    });
    AnswerChatAutomatically::dispatchSync(inShop($shop, fn () => ChatConversation::sole()->id));

    expect(claudeRequest($requests)['messages'][0])->toBe([
        'role' => 'user',
        'content' => '[before this, the shop wrote to the buyer: "შავი საღამოს კაბა ისევ შემოვიდა!"] რა ღირს?',
    ]);
});

it('tells Claude the running sales and the sale prices, so it never quotes the old price', function () {
    [$shop, $connection] = shopForClaude();
    $dress = inShop($shop, fn () => Product::query()->where('name', 'შავი საღამოს კაბა')->sole());
    inShop($shop, function () use ($shop, $dress): void {
        $sale = Promotion::factory()->ofType(PromotionType::Percent, ['percent' => 25])
            ->create(['shop_id' => $shop->id, 'name' => 'შავი პარასკევი', 'all_products' => false, 'ends_on' => now()->addDays(3)->toDateString()]);
        $sale->products()->sync([$dress->id]);
    });
    $requests = claudeAnswers([['reply' => 'შავი საღამოს კაბა ახლა 90 ₾ ღირს.', 'handoff' => 'none', 'order' => null]]);

    buyerSends($connection, 'შავი კაბა რა ღირს?');

    expect(claudeRequest($requests)['system'][0]['text'])
        ->toContain('- შავი საღამოს კაბა: 90 ₾ (on sale "შავი პარასკევი", regular price 120 ₾)')
        ->toContain('Sales running now')
        ->toContain('"შავი პარასკევი": 25% off each item. On: შავი საღამოს კაბა.');
});

it('has Claude fill in a sale described in Latin-letter Georgian, within the structured-output limits', function () {
    [$shop] = shopForClaude();
    $owner = User::query()->whereHas('memberships', fn ($query) => $query->where('shop_id', $shop->id))->firstOrFail();
    $requests = claudeAnswers([[
        'understood' => true, 'name' => '2 ნივთი 150 ლარად', 'type' => 'bundle', 'percent' => null, 'amount_lari' => null, 'price_lari' => 150,
        'buy' => null, 'get' => null, 'get_percent' => null, 'get_price_lari' => null, 'discount_on' => 'cheapest', 'quantity' => 2, 'min_total_lari' => null,
        'gift_product' => '', 'all_products' => true, 'products' => [], 'unmatched' => [], 'starts_on' => now()->toDateString(), 'ends_on' => now()->endOfWeek()->toDateString(),
        'note' => '', 'summary' => 'ნებისმიერი 2 ნივთი ერთად 150 ₾, კვირის ბოლომდე.',
    ]]);

    $this->actingAs($owner)->post('/sales/draft', ['text' => 'gamikete aqcia sadac nebismieri 2 nivti ertad kompleqti 150 lari iqneba dgeidan kviris bolomde'])->assertRedirect('/sales/new');

    // Claude refuses schemas with more than 16 nullable / union fields.
    $schema = claudeRequest($requests)['output_config']['format']['schema'];
    $unions = collect($schema['properties'])->filter(fn (array $property): bool => isset($property['anyOf']) || is_array($property['type'] ?? null))->count();
    expect($unions)->toBeLessThanOrEqual(16);

    $this->actingAs($owner)->get('/sales/new')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('ai.byAi', true)
        ->where('ai.understood', true)
        ->where('promotion.type', 'bundle')
        ->where('promotion.quantity', '2')
        ->where('promotion.price', '150')
        ->where('promotion.all_products', true)
        ->where('promotion.ends_on', now()->endOfWeek()->toDateString()));
});

it('tells Claude the shop accepts returns and hands return requests to a person', function () {
    [$shop, $connection] = shopForClaude();
    $requests = claudeAnswers([['reply' => '', 'handoff' => 'return']]);

    buyerSends($connection, 'კაბა არ მომერგო, დაბრუნება შეიძლება?');

    expect(claudeRequest($requests)['system'][0]['text'])
        ->toContain('- Returns and exchanges: accepted. The team explains the conditions')
        ->toContain('- "return": the buyer wants to return or exchange an item')
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Return);
});

it('gives Claude the owner’s own return conditions', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['settings' => [...$shop->settings, 'return_policy' => "14 დღეში,\nეტიკეტით"]]);
    $requests = claudeAnswers([['reply' => '14 დღეში შეგიძლიათ.', 'handoff' => 'none']]);

    buyerSends($connection, 'დაბრუნება რამდენ დღეში შეიძლება?');

    expect(claudeRequest($requests)['system'][0]['text'])->toContain('- Returns and exchanges: accepted. The shop\'s own words on this: "14 დღეში, ეტიკეტით"');
});

it('tells Claude the shop takes no returns, so it answers that itself and passes on only damaged items and complaints', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['settings' => [...$shop->settings, 'accepts_returns' => false, 'return_policy' => 'ნივთი კურიერთანვე შეამოწმეთ.']]);
    $requests = claudeAnswers([['reply' => 'სამწუხაროდ, ნივთის დაბრუნება და გადაცვლა არ ხდება.', 'handoff' => 'none']]);

    buyerSends($connection, 'კაბა არ მომერგო, დაბრუნება შეიძლება?');

    expect(claudeRequest($requests)['system'][0]['text'])
        ->toContain('- Returns and exchanges: not accepted (in Georgian: ნივთის დაბრუნება და გადაცვლა არ ხდება). The shop\'s own words on this: "ნივთი კურიერთანვე შეამოწმეთ."')
        ->toContain('- "return": a complaint, or a wrong or damaged item. This shop does not accept returns or exchanges')
        ->and(repliesSent()[0])->toContain('დაბრუნება და გადაცვლა არ ხდება')
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBeNull();
});

it('tells Claude the delivery prices by place, the delivery times, the shop’s answers and what the owner wrote about products', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['settings' => [...$shop->settings,
        'delivery_zones' => [['name' => 'თბილისი', 'fee' => 500], ['name' => 'რუსთავი', 'fee' => 800]],
        'delivery_slots' => ['10:00–13:00', '16:00–19:00'],
        'same_day_until' => '14:00',
        'faq' => "Gift wrapping?\nFree on every order.",
    ]]);
    inShop($shop, fn () => Product::query()->where('name', 'შავი საღამოს კაბა')->update(['description' => "100% silk,\nruns small"]));
    $requests = claudeAnswers([['reply' => 'კი', 'handoff' => 'none']]);

    buyerSends($connection, 'რა ღირს მიტანა რუსთავში?');

    expect(claudeRequest($requests)['system'][0]['text'])
        ->toContain('the fee depends on where it goes: თბილისი 5 ₾, რუსთავი 8 ₾; anywhere else 5 ₾')
        ->toContain('one of these time windows: 10:00–13:00, 16:00–19:00')
        ->toContain('Same-day delivery only for orders placed before 14:00')
        ->toContain('"Gift wrapping? Free on every order."')
        ->toContain('— about it: "100% silk, runs small"');
});

it('gives Claude each shop’s own catalog when one assistant answers chats of several shops', function () {
    [$shop] = shopForClaude();
    [, $otherShop] = ownerWithShop();
    inShop($otherShop, fn () => Product::factory()->create(['shop_id' => $otherShop->id, 'name' => 'ვერცხლის ბეჭედი']));
    $requests = claudeAnswers([['reply' => 'კი', 'handoff' => 'none'], ['reply' => 'კი', 'handoff' => 'none']]);
    $assistant = app(ChatAssistant::class);

    inShop($shop, fn () => $assistant->decide(ChatConversation::factory()->create(['shop_id' => $shop->id])));
    inShop($otherShop, fn () => $assistant->decide(ChatConversation::factory()->create(['shop_id' => $otherShop->id])));

    $otherInstructions = claudeRequest($requests, 1)['system'][0]['text'];
    expect($otherInstructions)->toContain('ვერცხლის ბეჭედი')
        ->and($otherInstructions)->not->toContain('შავი საღამოს კაბა');
});

it('tells Claude the shop sells in the United States in dollars, with no Georgian market assumptions', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['country' => 'US', 'currency' => 'USD', 'timezone' => 'America/New_York', 'phone' => '+12125550123', 'address' => '5th Avenue 10', 'city' => 'New York']);
    $requests = claudeAnswers([['reply' => 'The black dress is $120.', 'handoff' => 'none']]);

    buyerSends($connection, 'How much is the black dress?');

    $system = claudeRequest($requests)['system'][0]['text'];
    expect($system)->toContain('a small online shop in United States')
        ->toContain('Prices are in US dollar ($, USD)')
        ->toContain('+1 for United States')
        ->toContain('- შავი საღამოს კაბა: $120')
        ->toContain('all over United States')
        ->not->toContain('₾')
        ->not->toContain('Georgian lari')
        ->not->toContain('+995');
});

it('reads amounts written in dollars, euros and lari in a reply', function () {
    expect(OrderCheck::amounts('Total $1,250.50 and 99 USD, 12,5 € or 20 EUR'))->toBe([125050, 9900, 1250, 2000]);
});

/**
 * The shop of these tests with a demo account (nothing goes to Meta) and some products with a photo.
 *
 * @param  list<string>  $withPhoto  Names of products that get a photo
 * @param  list<string>  $withoutPhoto  Names of products without one
 * @return array{0: Shop, 1: ChannelConnection, 2: array<string, int>} The products' ids by name
 */
function demoShopWithPhotos(array $withPhoto, array $withoutPhoto = []): array
{
    [$shop, $connection] = shopForClaude();
    $connection->update(['is_demo' => true, 'access_token' => null]);

    $ids = inShop($shop, function () use ($shop, $withPhoto, $withoutPhoto): array {
        $ids = [];

        foreach ([...$withPhoto, ...$withoutPhoto] as $name) {
            $ids[$name] = Product::factory()->create(['shop_id' => $shop->id, 'name' => $name, 'image_path' => in_array($name, $withPhoto, true) ? 'products/'.md5($name).'.jpg' : null])->id;
        }

        return $ids;
    });

    return [$shop, $connection, $ids];
}

/**
 * @return list<array<string, mixed>> The photos the assistant put into the chat
 */
function photosInChat(Shop $shop): array
{
    return collect(inShop($shop, fn () => ChatConversation::sole())->messages)->where('attachment', 'image')->values()->all();
}

it('sends the photo of a product the buyer asks to see, and notes it in the chat', function () {
    [$shop, $connection, $ids] = demoShopWithPhotos(['ტყავის ჩანთა']);
    $requests = claudeAnswers([['reply' => 'აი ჩანთა 😊', 'handoff' => 'none', 'order' => null, 'photos' => ['ტყავის ჩანთა']]]);

    buyerSends($connection, 'ჩანთის ფოტო მაჩვენეთ');

    $photos = photosInChat($shop);
    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($photos)->toHaveCount(1)
        ->and($photos[0])->toMatchArray(['fromShop' => true, 'text' => '', 'productIds' => [$ids['ტყავის ჩანთა']], 'byAssistant' => true])
        ->and($photos[0]['mid'])->toStartWith('demo-')
        // The photo is not an extra reply.
        ->and($chat->ai_replies)->toBe(1)
        ->and(claudeRequest($requests)['output_config']['format']['schema']['properties']['photos']['items'])->toBe(['type' => 'string'])
        ->and(claudeRequest($requests)['output_config']['format']['schema']['required'])->toContain('photos')
        ->and(claudeRequest($requests)['system'][0]['text'])->toContain('- ტყავის ჩანთა: ')->toContain(' [photo]');
});

it('shows the inbox which product a photo from the assistant was', function () {
    [$shop, $connection] = demoShopWithPhotos(['ტყავის ჩანთა']);
    claudeAnswers([['reply' => 'აი ჩანთა 😊', 'handoff' => 'none', 'order' => null, 'photos' => ['ტყავის ჩანთა']]]);
    buyerSends($connection, 'ჩანთის ფოტო მაჩვენეთ');
    $chat = inShop($shop, fn () => ChatConversation::sole());

    $messages = inShop($shop, fn () => app(ChatPresenter::class)->detail($chat)['messages']);

    $photo = collect($messages)->firstWhere('attachment', 'image');
    expect($photo['text'])->toBe('ტყავის ჩანთა')->and($photo['recognised'])->toBeNull();
});

it('ignores a product without a photo or unknown to the shop when Claude asks for photos', function () {
    [$shop, $connection] = demoShopWithPhotos([], ['ტყავის ჩანთა']);
    claudeAnswers([['reply' => 'ამ ჩანთის ფოტო ჯერ არ გვაქვს', 'handoff' => 'none', 'order' => null, 'photos' => ['ტყავის ჩანთა', 'არარსებული ნივთი']]]);

    buyerSends($connection, 'ჩანთის ფოტო მაჩვენეთ');

    expect(photosInChat($shop))->toBe([])
        ->and(repliesSent())->toBe([]);
});

it('sends at most three photos', function () {
    $names = ['ჩანთა 1', 'ჩანთა 2', 'ჩანთა 3', 'ჩანთა 4'];
    [$shop, $connection] = demoShopWithPhotos($names);
    claudeAnswers([['reply' => 'აი', 'handoff' => 'none', 'order' => null, 'photos' => [...$names, 'ჩანთა 1']]]);

    buyerSends($connection, 'ყველა ჩანთის ფოტო მაჩვენეთ');

    expect(photosInChat($shop))->toHaveCount(3);
});

it('sends the photos that have not gone yet when the buyer asks for more, three at a time, and tells Claude how many went', function () {
    [$shop, $connection, $ids] = demoShopWithPhotos(['ტყავის ჩანთა']);
    $extra = inShop($shop, fn (): array => array_map(fn (int $number): int => ProductPhoto::factory()->create(['shop_id' => $shop->id, 'product_id' => $ids['ტყავის ჩანთა'], 'path' => "products/extra-{$number}.jpg", 'position' => $number])->id, range(0, 3)));
    $more = ['reply' => 'აი კიდევ', 'handoff' => 'none', 'order' => null, 'photos' => ['ტყავის ჩანთა'], 'more_photos' => true];
    $requests = claudeAnswers([['reply' => 'აი ჩანთა', 'handoff' => 'none', 'order' => null, 'photos' => ['ტყავის ჩანთა'], 'more_photos' => false], $more, $more, $more]);
    $sent = fn (): array => array_merge(...array_column(photosInChat($shop), 'sentPhotos'));
    $id = $ids['ტყავის ჩანთა'];

    buyerSends($connection, 'ჩანთის ფოტო მაჩვენეთ');
    expect($sent())->toBe(["{$id}:0"]);

    buyerSends($connection, 'კიდევ გაქვთ ფოტოები?');
    expect($sent())->toBe(["{$id}:0", "{$id}:{$extra[0]}", "{$id}:{$extra[1]}", "{$id}:{$extra[2]}"]);

    buyerSends($connection, 'კიდევ?');
    expect($sent())->toHaveCount(5);

    // Nothing is left: no photo goes twice.
    buyerSends($connection, 'კიდევ?');
    expect($sent())->toHaveCount(5)
        ->and(claudeRequest($requests)['system'][0]['text'])->toContain('[5 photos]')
        ->and(json_encode(claudeRequest($requests, 3)['messages'], JSON_UNESCAPED_UNICODE))->toContain('we sent photo 5 of 5 of ტყავის ჩანთა');
});

it('serves a product’s further photo through its own signed link only', function () {
    Storage::fake(config('filesystems.default'));
    [$shop] = shopForClaude();
    [, $otherShop] = ownerWithShop();
    Storage::disk(config('filesystems.default'))->put('products/side.jpg', UploadedFile::fake()->image('side.jpg', 5, 5)->getContent());
    [$product, $photo] = inShop($shop, function () use ($shop): array {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'image_path' => 'products/missing.jpg']);

        return [$product, ProductPhoto::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'path' => 'products/side.jpg'])];
    });
    $foreign = inShop($otherShop, fn () => ProductPhoto::factory()->create(['shop_id' => $otherShop->id, 'product_id' => Product::factory()->create(['shop_id' => $otherShop->id])->id, 'path' => 'products/side.jpg']));

    $link = ChatPhotoController::url($product, $photo);
    $this->get($link)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->get(str_replace("photo={$photo->id}", "photo={$foreign->id}", $link))->assertForbidden();
    $this->get(ChatPhotoController::url($product, $foreign))->assertNotFound();
});

it('does not mind a Claude answer without photos', function () {
    [$shop, $connection] = demoShopWithPhotos(['ტყავის ჩანთა']);
    claudeAnswers([['reply' => 'კი', 'handoff' => 'none']]);

    buyerSends($connection, 'ჩანთა გაქვთ?');

    expect(photosInChat($shop))->toBe([]);
});

it('does not hand the chat over when a photo cannot be sent', function () {
    [$shop, $connection, $ids] = demoShopWithPhotos(['ტყავის ჩანთა']);
    $connection->update(['is_demo' => false, 'access_token' => 'test-token']);
    Http::swap(new HttpFactory);
    Http::fake([
        'graph.facebook.com/*/messages' => fn ($request) => isset($request['message']['attachment'])
            ? Http::response(['error' => ['message' => 'Cannot download the image', 'code' => 100]], 400)
            : Http::response(['recipient_id' => 'igsid-1', 'message_id' => 'm_'.uniqid()]),
        'graph.facebook.com/*' => Http::response(['name' => 'Nino', 'username' => 'nino.b_92']),
    ]);
    claudeAnswers([['reply' => 'აი ჩანთა', 'handoff' => 'none', 'order' => null, 'photos' => ['ტყავის ჩანთა']]]);

    buyerSends($connection, 'ჩანთის ფოტო მაჩვენეთ');

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat->handoff_reason)->toBeNull()
        ->and($chat->isAnsweredByAi())->toBeTrue()
        ->and(photosInChat($shop))->toBe([]);
});

it('sends a picture to Instagram, Facebook and WhatsApp buyers the way Meta expects', function () {
    Http::swap(new HttpFactory);
    Http::fake([
        'graph.facebook.com/*' => fn ($request) => isset($request['messaging_product'])
            ? Http::response(['messages' => [['id' => 'wamid.1']]])
            : Http::response(['recipient_id' => 'b1', 'message_id' => 'm_img']),
    ]);
    $instagram = ChannelConnection::factory()->create();
    $facebook = ChannelConnection::factory()->facebook()->create();
    $whatsapp = ChannelConnection::factory()->whatsapp()->create();
    $client = app(MetaClient::class);

    expect($client->sendImage($instagram, 'b1', 'https://shop.test/photo.jpg'))->toBe('m_img')
        ->and($client->sendImage($facebook, 'b1', 'https://shop.test/photo.jpg'))->toBe('m_img')
        ->and($client->sendImage($whatsapp, '995555111222', 'https://shop.test/photo.jpg'))->toBe('wamid.1');

    $attachment = ['attachment' => ['type' => 'image', 'payload' => ['url' => 'https://shop.test/photo.jpg', 'is_reusable' => false]]];
    Http::assertSent(fn ($request) => str_ends_with($request->url(), "/{$instagram->external_id}/messages")
        && $request->data() === ['recipient' => ['id' => 'b1'], 'message' => $attachment]);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), "/{$facebook->external_id}/messages")
        && $request->data() === ['recipient' => ['id' => 'b1'], 'message' => $attachment, 'messaging_type' => 'RESPONSE']);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), "/{$whatsapp->external_id}/messages")
        && $request->data() === ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => '995555111222', 'type' => 'image', 'image' => ['link' => 'https://shop.test/photo.jpg']]);
});

it('serves a product photo through its signed link, and refuses an unsigned one', function () {
    Storage::fake(config('filesystems.default'));
    [$shop] = shopForClaude();
    $image = imagecreatetruecolor(4, 4);
    ob_start();
    imagepng($image);
    Storage::disk(config('filesystems.default'))->put('products/bag.png', (string) ob_get_clean());
    $product = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'image_path' => 'products/bag.png']));

    $link = ChatPhotoController::url($product);

    expect($link)->toContain('/chat-photos/'.$product->id.'?');
    $this->get($link)->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->get('/chat-photos/'.$product->id)->assertForbidden();

    $this->travel(2)->hours();
    $this->get($link)->assertForbidden();
});

it('keeps a conversation that keeps going, and starts fresh after 12 quiet hours, forgetting the old messages and order', function () {
    [$shop, $connection] = shopForClaude();
    $order = ['items' => [['product' => 'შავი საღამოს კაბა', 'size' => 'M', 'color' => null, 'quantity' => 1]], 'phone' => null, 'city' => null, 'address' => null, 'delivery' => null, 'payment' => null];
    $requests = claudeAnswers([
        ['reply' => 'M ზომა გვაქვს', 'handoff' => 'none', 'order' => $order, 'photos' => []],
        ['reply' => 'კი, ჯერ კიდევ გვაქვს', 'handoff' => 'none', 'order' => $order, 'photos' => []],
        ['reply' => 'მომწერეთ მისამართი', 'handoff' => 'none', 'order' => $order, 'photos' => []],
        ['reply' => 'გმადლობთ', 'handoff' => 'none', 'order' => $order, 'photos' => []],
        ['reply' => 'ჩანთა გვაქვს', 'handoff' => 'none', 'order' => null, 'photos' => []],
    ]);

    buyerSends($connection, 'შავი კაბა მინდა, M ზომა');
    $startedAt = inShop($shop, fn () => ChatConversation::sole())->request_started_at;

    // Writing every 10 hours, past a whole day: still the same conversation, never cut in the middle.
    foreach (['ჯერ კიდევ გაქვთ?', 'ნომერი 555123456', 'თბილისი, ვაკე'] as $text) {
        $this->travel(10)->hours();
        buyerSends($connection, $text);
    }

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat->request_from)->toBe(0)
        ->and($chat->request_started_at->equalTo($startedAt))->toBeTrue()
        ->and($chat->extracted['source'])->toBe('assistant')
        ->and(claudeRequest($requests, 3)['messages'])->toHaveCount(8);

    // After 12 quiet hours the assistant starts from nothing.
    $this->travel(12)->hours();
    $this->travel(1)->minutes();
    buyerSends($connection, 'ჩანთა გაქვთ?');

    $chat = inShop($shop, fn () => ChatConversation::sole());
    $request = claudeRequest($requests, 4);
    expect($chat->request_from)->toBe(8)
        ->and($chat->extracted)->not->toHaveKey('source')
        ->and($chat->extracted['items'])->toBe([])
        ->and($request['messages'])->toHaveCount(2)
        ->and($request['messages'][0])->toBe(['role' => 'user', 'content' => 'ჩანთა გაქვთ?'])
        ->and($request['messages'][1]['content'])->not->toContain('Order so far')
        ->and($chat->ai_replies)->toBe(1)
        // Not introduced again.
        ->and(repliesSent()[4])->not->toContain('ოპერატორი');
});

it('gives an order handed to the team back to the assistant when the buyer writes after the session ended', function () {
    [$shop, $connection] = shopForClaude();
    inShop($shop, fn () => ChatConversation::factory()->create([
        'shop_id' => $shop->id,
        'channel_connection_id' => $connection->id,
        'external_thread_id' => 'igsid-1',
        'status' => ChatStatus::Open,
        'handler' => ChatConversation::HANDLER_PERSON,
        'handoff_reason' => HandoffReason::OrderReady,
        'handoff_at' => now()->subHours(25),
        'request_started_at' => now()->subHours(25),
        'last_message_at' => now()->subHours(25),
        'last_buyer_message_at' => now()->subHours(25),
        'messages' => [['author' => 'Nino', 'fromShop' => false, 'text' => 'შავი კაბა მინდა', 'time' => null, 'mid' => 'm_old', 'at' => now()->subHours(25)->toIso8601String()]],
    ]));
    claudeAnswers([['reply' => 'გამარჯობა, რით დაგეხმაროთ?', 'handoff' => 'none', 'order' => null, 'photos' => []]]);

    buyerSends($connection, 'ჩანთა გაქვთ?');

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat->handoff_reason)->toBeNull()
        ->and($chat->isAnsweredByAi())->toBeTrue()
        ->and($chat->request_from)->toBe(1)
        ->and(repliesSent())->toHaveCount(1);
});

it('tells Claude about the order already placed, so it is not collected again', function () {
    [$shop, $connection] = shopForClaude();
    $requests = claudeAnswers([['reply' => 'გამარჯობა!', 'handoff' => 'none', 'order' => null, 'photos' => []], ['reply' => 'გზაშია.', 'handoff' => 'none', 'order' => null, 'photos' => []]]);
    buyerSends($connection, 'გამარჯობა');
    inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'number' => 4321, 'chat_conversation_id' => ChatConversation::sole()->id]));

    buyerSends($connection, 'სად არის ჩემი შეკვეთა?');

    expect(json_encode(claudeRequest($requests, 1), JSON_UNESCAPED_UNICODE))->toContain('already placed order #4321');
});

it('keeps a chat a person took over with the person when the buyer writes after the session ended', function () {
    [$shop, $connection] = shopForClaude();
    inShop($shop, fn () => ChatConversation::factory()->create([
        'shop_id' => $shop->id,
        'channel_connection_id' => $connection->id,
        'external_thread_id' => 'igsid-1',
        'status' => ChatStatus::Open,
        'handler' => ChatConversation::HANDLER_PERSON,
        'handoff_reason' => HandoffReason::Return,
        'handoff_at' => now()->subHours(25),
        'request_started_at' => now()->subHours(25),
        'last_message_at' => now()->subHours(25),
        'messages' => [['author' => 'Nino', 'fromShop' => false, 'text' => 'დავაბრუნებ', 'time' => null, 'mid' => 'm_old', 'at' => now()->subHours(25)->toIso8601String()]],
    ]));
    claudeAnswers([['reply' => 'კი', 'handoff' => 'none', 'order' => null, 'photos' => []]]);

    buyerSends($connection, 'ჩანთა გაქვთ?');

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat->handoff_reason)->toBe(HandoffReason::Return)
        ->and($chat->isAnsweredByAi())->toBeFalse()
        ->and($chat->request_from)->toBe(1)
        // Only the holding line, never an answer.
        ->and(repliesSent())->toBe(['თქვენი შეტყობინება ჩვენს გუნდს აქვს, მალე გიპასუხებთ.']);
});

it('does not take the assistant’s own replies from an earlier session for something the shop wrote first', function () {
    [$shop, $connection] = shopForClaude();
    $requests = claudeAnswers([['reply' => 'კი', 'handoff' => 'none', 'order' => null, 'photos' => []], ['reply' => 'ჩანთა გვაქვს', 'handoff' => 'none', 'order' => null, 'photos' => []]]);

    buyerSends($connection, 'კაბა გაქვთ?');
    $this->travel(13)->hours();
    buyerSends($connection, 'ჩანთა გაქვთ?');

    $content = claudeRequest($requests, 1)['messages'][0]['content'];
    expect($content)->toBe('ჩანთა გაქვთ?');
});

it('drops only the greeting word from the first answer, never part of the sentence after it', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['settings' => [...$shop->settings, 'ai_intro' => 'გამარჯობა! გწერთ მაღაზია „ნინოს ბუტიკი“-ის ავტომატური ასისტენტი. ადამიანთან სასაუბროდ დაწერეთ „ოპერატორი“.']]);
    claudeAnswers([['reply' => 'გამარჯობა რით შემიძლია დაგეხმაროთ?', 'handoff' => 'none', 'order' => null, 'photos' => []]]);

    buyerSends($connection, 'გამარჯობა');

    expect(repliesSent()[0])->toEndWith("\n\nრით შემიძლია დაგეხმაროთ?");
});

it('never starts a line with an emoji and swaps 🙂 for 😊', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['settings' => [...$shop->settings, 'ai_intro' => 'გამარჯობა! გწერთ მაღაზია „ნინოს ბუტიკი“-ის ავტომატური ასისტენტი. ადამიანთან სასაუბროდ დაწერეთ „ოპერატორი“.']]);
    claudeAnswers([['reply' => 'გამარჯობა 🙂 რით შემიძლია დაგეხმაროთ?', 'handoff' => 'none', 'order' => null, 'photos' => []]]);

    buyerSends($connection, 'გამარჯობა');

    expect(repliesSent()[0])->toEndWith("\n\nრით შემიძლია დაგეხმაროთ?")
        ->and(AssistantMessage::tidyEmoji('კი, გვაქვს 🙂'))->toBe('კი, გვაქვს 😊');
});

it('corrects adjective endings and English calques in Georgian replies', function (string $draft, string $fixed) {
    expect(GeorgianEditor::polish($draft))->toBe($fixed);
})->with([
    ['გვაქვს კეტები თეთრი ფერში.', 'გვაქვს კეტები თეთრ ფერში.'],
    ['შავი, თეთრი და ნაცრისფერი ფერებში გვაქვს.', 'შავ, თეთრ და ნაცრისფერ ფერებში გვაქვს.'],
    ['ორი ზომაში გვაქვს.', 'ორ ზომაში გვაქვს.'],
    ['თეთრი გვაქვს, შავი საღამოს კაბაც, თეთრი ფერით.', 'თეთრი გვაქვს, შავი საღამოს კაბაც, თეთრი ფერით.'],
    ['შესანიშნავი! ხელმისაწვდომია M ზომა. გადახდის ხერხს ვაირჩევთ.', 'კარგი! გვაქვს M ზომა. გადახდის ფორმას ავირჩევთ.'],
]);

it('proofreads a Georgian reply, and keeps the draft when the correction changes a fact', function () {
    config(['businessos.assistant.proofread_georgian' => true]);
    [, $connection] = shopForClaude();
    $requests = claudeAnswers([
        ['reply' => 'ბამბის მაისური 25 ₾-ად. ხელმისაწვდომია M ზომა.', 'handoff' => 'none', 'order' => null, 'photos' => []],
        ['text' => 'ბამბის მაისური 25 ₾ ღირს. M ზომა გვაქვს.'],
        ['reply' => 'ფასი 30 ₾-ია.', 'handoff' => 'none', 'order' => null, 'photos' => []],
        ['text' => 'ფასი 35 ₾-ია.'],
    ]);

    buyerSends($connection, 'მაისური რა ღირს?');
    buyerSends($connection, 'ჰუდი?');

    expect(repliesSent()[0])->toEndWith('ბამბის მაისური 25 ₾ ღირს. M ზომა გვაქვს.')
        ->and(repliesSent()[1])->toBe('ფასი 30 ₾-ია.')
        ->and(claudeRequest($requests, 1)['system'])->toContain('native Georgian editor');
});

it('turns a price "for 25 ₾" into the plain price', function () {
    expect(GeorgianEditor::polish('კი, გვაქვს ბამბის მაისური 25 ₾-ად.'))->toBe('კი, გვაქვს ბამბის მაისური 25 ₾.');
});

it('never asks how the buyer wants to get it when the shop only delivers by courier, and records courier itself', function () {
    [$shop, $connection] = shopForClaude();
    $requests = claudeAnswers([['reply' => 'მომწერეთ მისამართი, გთხოვთ.', 'handoff' => 'none', 'order' => ['items' => [], 'phone' => null, 'city' => null, 'address' => null, 'delivery' => null, 'payment' => null], 'photos' => []]]);

    buyerSends($connection, 'კაბა მინდა');

    $system = claudeRequest($requests, 0)['system'][0]['text'];
    expect($system)->toContain('the shop only delivers by courier: never ask how they want to get it')
        ->not->toContain('collecting it themselves')
        ->and(inShop($shop, fn () => ChatConversation::sole())->extracted['delivery'])->toBe('courier');
});

/**
 * Claude's plain-text answer (the summary of a chat the assistant takes over).
 */
function claudeText(string $text): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_'.uniqid(),
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-haiku-5-5',
        'content' => [['type' => 'text', 'text' => $text]],
        'stop_reason' => 'end_turn',
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 300, 'output_tokens' => 60],
    ], JSON_UNESCAPED_UNICODE));
}

/**
 * A chat in which someone from the team answered the buyer (after the assistant, when $assistantSpoke), then pressed
 * "Let AI answer", and the buyer wrote again. Returns the chat's id.
 */
function chatTakenOverFromTeam(Shop $shop, ChannelConnection $connection, bool $assistantSpoke = true): int
{
    $at = fn (int $minutes): string => now()->subMinutes($minutes)->toIso8601String();
    $messages = array_values(array_filter([
        ['author' => 'Nino', 'fromShop' => false, 'text' => 'შავი კაბა რა ღირს?', 'time' => null, 'mid' => 'm_1', 'at' => $at(60)],
        $assistantSpoke ? ['author' => 'shop', 'fromShop' => true, 'text' => 'შავი საღამოს კაბა 120 ₾ ღირს.', 'time' => null, 'mid' => 'm_2', 'at' => $at(59), 'byAssistant' => true] : null,
        ['author' => 'Nino', 'fromShop' => false, 'text' => 'M ზომა გაქვთ?', 'time' => null, 'mid' => 'm_3', 'at' => $at(40)],
        ['author' => 'shop', 'fromShop' => true, 'text' => 'კი, M გვაქვს, ხვალ გამოგიგზავნით.', 'time' => null, 'mid' => 'm_4', 'at' => $at(35)],
        ['author' => 'Nino', 'fromShop' => false, 'text' => 'მიტანა რამდენია?', 'time' => null, 'mid' => 'm_5', 'at' => $at(1)],
    ]));

    return inShop($shop, fn () => ChatConversation::factory()->create([
        'shop_id' => $shop->id,
        'channel_connection_id' => $connection->id,
        'external_thread_id' => 'igsid-1',
        'status' => ChatStatus::Open,
        'handler' => ChatConversation::HANDLER_AI,
        'ai_resumed_at' => now(),
        'request_started_at' => now()->subMinutes(60),
        'last_message_at' => now()->subMinute(),
        'last_buyer_message_at' => now()->subMinute(),
        'messages' => $messages,
    ]))->id;
}

it('tells the buyer the assistant continues the chat when it takes over from the team, without greeting again', function () {
    [$shop, $connection] = shopForClaude();
    claudeAnswers([
        claudeText('The buyer asked about the black evening dress (120 ₾) in size M. The team confirmed M is in stock and promised to send it tomorrow.'),
        ['reply' => 'გამარჯობა! მიტანა 5 ₾ ღირს.', 'handoff' => 'none', 'order' => null],
    ]);

    AnswerChatAutomatically::dispatchSync(chatTakenOverFromTeam($shop, $connection));

    expect(repliesSent())->toBe(["გწერთ „ნინოს ბუტიკი“-ის ავტომატური ასისტენტი, საუბარს მე გავაგრძელებ. ადამიანთან სასაუბროდ ნებისმიერ დროს მომწერეთ „ოპერატორი“.\n\nმიტანა 5 ₾ ღირს."]);
});

it('summarises the chat when taking over from the team and tells Claude to carry on from the team’s last reply', function () {
    [$shop, $connection] = shopForClaude();
    $summary = 'The buyer asked about the black evening dress (120 ₾) in size M. The team confirmed M is in stock and promised to send it tomorrow.';
    $requests = claudeAnswers([
        claudeText($summary),
        ['reply' => 'მიტანა 5 ₾ ღირს.', 'handoff' => 'none', 'order' => null],
    ]);

    AnswerChatAutomatically::dispatchSync(chatTakenOverFromTeam($shop, $connection));

    $summaryRequest = claudeRequest($requests, 0);
    expect($requests)->toHaveCount(2)
        ->and($summaryRequest['model'])->toBe('claude-haiku-5-5')
        ->and($summaryRequest['system'])->toContain('summary in English of 2 to 4 sentences')
        ->and($summaryRequest['messages'][0]['content'])->toContain("Buyer: შავი კაბა რა ღირს?\nAssistant: შავი საღამოს კაბა 120 ₾ ღირს.\nBuyer: M ზომა გაქვთ?\nShop team: კი, M გვაქვს, ხვალ გამოგიგზავნით.\nBuyer: მიტანა რამდენია?");

    $note = end(claudeRequest($requests, 1)['messages']);
    expect($note['role'])->toBe('system')
        ->and($note['content'])->toStartWith('Write the reply in Georgian')
        ->toContain("What this chat was about before you took over: {$summary}")
        ->toContain('A person from the shop team was answering this buyer until now')
        ->toContain('do not greet or introduce yourself')
        ->and(inShop($shop, fn () => ChatConversation::sole())->ai_session_summary)->toBe($summary);
});

it('still answers when the chat cannot be summarised', function () {
    [$shop, $connection] = shopForClaude();
    $requests = claudeAnswers([
        new Response(500, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Internal error']])),
        ['reply' => 'მიტანა 5 ₾ ღირს.', 'handoff' => 'none', 'order' => null],
    ]);

    AnswerChatAutomatically::dispatchSync(chatTakenOverFromTeam($shop, $connection));

    $note = end(claudeRequest($requests, 1)['messages']);
    expect(repliesSent())->toHaveCount(1)
        ->and(repliesSent()[0])->toEndWith('მიტანა 5 ₾ ღირს.')
        ->and($note['content'])->toContain('A person from the shop team was answering this buyer until now')
        ->not->toContain('What this chat was about')
        ->and(inShop($shop, fn () => ChatConversation::sole())->ai_session_summary)->toBeNull();
});

it('introduces the assistant only once, with no continuation line, when the team wrote before it ever spoke', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['settings' => [...$shop->settings, 'ai_intro' => 'გამარჯობა! გწერთ მაღაზია „ნინოს ბუტიკი“-ის ავტომატური ასისტენტი. ადამიანთან სასაუბროდ დაწერეთ „ოპერატორი“.']]);
    claudeAnswers([
        claudeText('The buyer asked about the black dress in size M; the team said M is in stock.'),
        ['reply' => 'მიტანა 5 ₾ ღირს.', 'handoff' => 'none', 'order' => null],
    ]);

    AnswerChatAutomatically::dispatchSync(chatTakenOverFromTeam($shop, $connection, assistantSpoke: false));

    expect(repliesSent()[0])->toStartWith('გამარჯობა! გწერთ მაღაზია „ნინოს ბუტიკი“-ის ავტომატური ასისტენტი.')
        ->not->toContain('გავაგრძელებ');
});

it('adds no continuation line to the assistant’s normal replies, and only the introduction to its first one', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['settings' => [...$shop->settings, 'ai_intro' => 'გამარჯობა! გწერთ მაღაზია „ნინოს ბუტიკი“-ის ავტომატური ასისტენტი. ადამიანთან სასაუბროდ დაწერეთ „ოპერატორი“.']]);
    $requests = claudeAnswers([
        ['reply' => '120 ₾ ღირს.', 'handoff' => 'none'],
        ['reply' => 'M ზომა გვაქვს.', 'handoff' => 'none'],
    ]);

    buyerSends($connection, 'რა ღირს შავი კაბა?');
    buyerSends($connection, 'M ზომა გაქვთ?');

    expect($requests)->toHaveCount(2)
        ->and(repliesSent()[0])->toStartWith('გამარჯობა! გწერთ მაღაზია')->not->toContain('გავაგრძელებ')
        ->and(repliesSent()[1])->toBe('M ზომა გვაქვს.')
        ->and(end(claudeRequest($requests, 1)['messages'])['content'])->not->toContain('shop team was answering');
});

it('forgets the takeover summary when the buyer starts a new request', function () {
    [$shop, $connection] = shopForClaude();
    claudeAnswers([['reply' => '120 ₾ ღირს.', 'handoff' => 'none']]);
    inShop($shop, fn () => ChatConversation::factory()->done()->create([
        'shop_id' => $shop->id,
        'channel_connection_id' => $connection->id,
        'external_thread_id' => 'igsid-1',
        'ai_session_summary' => 'The buyer ordered the black dress in size M.',
        'messages' => [['author' => 'Nino', 'fromShop' => false, 'text' => 'გმადლობთ', 'time' => null, 'mid' => 'm_old', 'at' => now()->subDays(2)->toIso8601String()]],
    ]));

    buyerSends($connection, 'შავი კაბა რა ღირს?');

    expect(inShop($shop, fn () => ChatConversation::sole())->ai_session_summary)->toBeNull();
});

it('lists a product’s stock grouped by color, so the quick model does not misread a long list of sizes', function () {
    [$shop, $connection] = shopForClaude();
    inShop($shop, function () use ($shop): void {
        $samba = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Adidas Samba OG კედი', 'sell_price' => 32900]);

        foreach ([['40', 'თეთრი', 2], ['41', 'თეთრი', 1], ['42', 'თეთრი', 0], ['43', 'თეთრი', 5], ['44', 'თეთრი', 0], ['40', 'შავი', 3], ['41', 'შავი', 0], ['42', 'შავი', 1], ['40', 'წითელი', 0], ['41', 'წითელი', 0]] as [$size, $color, $stock]) {
            ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $samba->id, 'size' => $size, 'color' => $color, 'stock_qty' => $stock]);
        }
    });
    $requests = claudeAnswers([['reply' => '…', 'handoff' => 'none', 'order' => null]]);

    buyerSends($connection, 'სამბა 43 თეთრი გაქვთ?');

    expect(claudeRequest($requests)['system'][0]['text'])
        ->toContain('- Adidas Samba OG კედი: 329 ₾ — Color თეთრი: Size 40, 41, 43 in stock, Size 42, 44 sold out; Color შავი: Size 40, 42 in stock, Size 41 sold out; Color წითელი: sold out')
        ->not->toContain('Size 43, Color თეთრი');
});

it('lists the sizes of a product without colors in one line, and the colors of one without sizes', function () {
    [$shop, $connection] = shopForClaude();
    inShop($shop, function () use ($shop): void {
        $shirt = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'ბამბის მაისური', 'sell_price' => 4500]);
        $scarf = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'აბრეშუმის შარფი', 'sell_price' => 3500]);

        foreach ([['S', 2], ['M', 0], ['L', 1]] as [$size, $stock]) {
            ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $shirt->id, 'size' => $size, 'color' => null, 'stock_qty' => $stock]);
        }

        foreach ([['წითელი', 1], ['ლურჯი', 2], ['მწვანე', 0]] as [$color, $stock]) {
            ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $scarf->id, 'size' => null, 'color' => $color, 'stock_qty' => $stock]);
        }
    });
    $requests = claudeAnswers([['reply' => '…', 'handoff' => 'none', 'order' => null]]);

    buyerSends($connection, 'მაისური გაქვთ?');

    expect(claudeRequest($requests)['system'][0]['text'])
        ->toContain('- ბამბის მაისური: 45 ₾ — Size S, L in stock, Size M sold out')
        ->toContain('- აბრეშუმის შარფი: 35 ₾ — Color წითელი, ლურჯი in stock, Color მწვანე sold out');
});

it('never asks how to pay when the shop accepts only one way, and records that way itself', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['settings' => [...$shop->settings, 'payment_methods' => ['cod']]]);
    $requests = claudeAnswers([['reply' => 'მომწერეთ მისამართი, გთხოვთ.', 'handoff' => 'none', 'order' => ['items' => [['product' => 'შავი საღამოს კაბა', 'size' => 'M', 'color' => null, 'quantity' => 1]], 'phone' => null, 'city' => null, 'address' => null, 'delivery' => null, 'payment' => null], 'photos' => []]]);

    buyerSends($connection, 'შავი კაბა M მინდა');

    expect(claudeRequest($requests)['system'][0]['text'])
        ->toContain('- Payment: the only way to pay is Cash to the courier on delivery (in Georgian: კურიერთან ნაღდი ანგარიშსწორება). Never ask how they want to pay and never ask them to agree to it; mention it once, in the order summary')
        ->toContain('the only way to pay is Cash to the courier on delivery (in Georgian: კურიერთან ნაღდი ანგარიშსწორება), so never ask how they want to pay or whether they agree to it. Ask only for what is still missing.')
        ->toContain('"order_ready": the item, its options, the phone number and the delivery address with the city are all known (there is only one way to pay: never wait for the buyer to choose it)')
        ->not->toContain('ask how they want to pay, offering')
        ->and(inShop($shop, fn () => ChatConversation::sole())->extracted['payment'])->toBe('cod');
});

it('asks how to pay when the shop accepts several ways', function () {
    [$shop, $connection] = shopForClaude();
    $requests = claudeAnswers([['reply' => 'მომწერეთ მისამართი, გთხოვთ.', 'handoff' => 'none', 'order' => ['items' => [['product' => 'შავი საღამოს კაბა', 'size' => 'M', 'color' => null, 'quantity' => 1]], 'phone' => null, 'city' => null, 'address' => null, 'delivery' => null, 'payment' => null], 'photos' => []]]);

    buyerSends($connection, 'შავი კაბა M მინდა');

    expect(claudeRequest($requests)['system'][0]['text'])
        ->toContain('- Payment: once the rest is known, ask how they want to pay, offering only the ways listed under "Payment" below.')
        ->toContain(', and how they want to pay. Ask only for what is still missing.')
        ->toContain('the delivery address with the city and the way to pay are all known')
        ->not->toContain('the only way to pay is')
        ->and(inShop($shop, fn () => ChatConversation::sole())->extracted['payment'])->toBeNull();
});

it('introduces the assistant in the language Claude read, even when the keyword guess missed Georgian in Latin letters', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['settings' => [...$shop->settings, 'ai_intro' => 'BusinessOS test']]);
    claudeAnswers([['language' => 'Georgian', 'reply' => 'კი, M ზომა გვაქვს.', 'handoff' => 'none', 'order' => null]]);

    buyerSends($connection, 'dzalian lamazia, M aris?');

    expect(inShop($shop, fn () => ChatConversation::sole())->buyerLocale())->toBe('en')
        ->and(repliesSent()[0])->toContain('ადამიანთან სასაუბროდ ნებისმიერ დროს მომწერეთ „ოპერატორი“.')
        ->not->toContain('to talk to a person');
});

/**
 * Claude's answer while the order is still being taken: the dress in M, with the given contact details known and asked for.
 *
 * @param  array<string, mixed>  $known
 * @return array<string, mixed>
 */
function dressAnswerAskingFor(string $reply, array $askFor, array $known = [], string $language = 'Georgian'): array
{
    return ['language' => $language, 'reply' => $reply, 'ask_for' => $askFor, 'handoff' => 'none', 'photos' => [], 'order' => [
        'items' => [['product' => 'შავი საღამოს კაბა', 'size' => 'M', 'color' => null, 'quantity' => 1]],
        'phone' => null, 'city' => null, 'address' => null, 'delivery' => null, 'payment' => null, ...$known,
    ]];
}

it('asks for the missing contact details with the app’s own list, taking out the model’s own request', function () {
    [, $connection] = shopForClaude();
    $requests = claudeAnswers([dressAnswerAskingFor('კარგი, შავი საღამოს კაბა M ზომაში. მომწერეთ ტელეფონის ნომერი და მისამართი, გთხოვთ.', ['phone', 'city', 'address'])]);

    buyerSends($connection, 'შავი კაბა M ზომა მინდა');

    $schema = claudeRequest($requests)['output_config']['format']['schema'];
    expect($schema['required'])->toContain('ask_for')
        ->and($schema['properties']['ask_for']['items']['enum'])->toBe(['phone', 'city', 'address'])
        ->and(repliesSent()[0])->toEndWith("კარგი, შავი საღამოს კაბა M ზომაში.\n\nშეკვეთის გასაფორმებლად მომწერეთ:\n• ტელეფონის ნომერი\n• ქალაქი\n• მისამართი (ქუჩა და ნომერი)")
        ->not->toContain('გთხოვთ');
});

it('lists only the contact details Claude still asks for', function () {
    [, $connection] = shopForClaude();
    claudeAnswers([dressAnswerAskingFor('კარგი, თბილისში, ჭავჭავაძის 12-ზე გამოგიგზავნით.', ['phone'], ['city' => 'თბილისი', 'address' => 'ჭავჭავაძის 12'])]);

    buyerSends($connection, 'შავი კაბა M, თბილისი, ჭავჭავაძის 12');

    expect(repliesSent()[0])->toEndWith("გამოგიგზავნით.\n\nშეკვეთის გასაფორმებლად მომწერეთ:\n• ტელეფონის ნომერი");
});

it('never asks again for a contact detail the order already has', function () {
    [, $connection] = shopForClaude();
    claudeAnswers([dressAnswerAskingFor('კარგი, შავი საღამოს კაბა M ზომაში.', ['phone', 'city', 'address'], ['phone' => '592159966'])]);

    buyerSends($connection, 'შავი კაბა M, 592159966');

    expect(repliesSent()[0])->toEndWith("M ზომაში.\n\nშეკვეთის გასაფორმებლად მომწერეთ:\n• ქალაქი\n• მისამართი (ქუჩა და ნომერი)")
        ->not->toContain('ტელეფონის ნომერი');
});

it('asks an English-speaking buyer for the missing contact details in English', function () {
    [, $connection] = shopForClaude();
    claudeAnswers([dressAnswerAskingFor('Great, the black evening dress in M. Please send your phone number and address.', ['phone', 'city', 'address'], language: 'English')]);

    buyerSends($connection, 'Hi, I would like the black evening dress in size M please');

    expect(repliesSent()[0])->toEndWith("Great, the black evening dress in M.\n\nTo place the order, please send:\n• your phone number\n• your city\n• your address (street and number)");
});

it('adds no contact list to a finished order handed to the team', function () {
    [, $connection] = shopForClaude();
    claudeAnswers([[...finishedDressOrder('შავი საღამოს კაბა, M, 1 ცალი.'), 'ask_for' => ['phone', 'city', 'address']]]);

    buyerSends($connection, 'შავი კაბა M, 592159966, თბილისი, ჭავჭავაძის 12, გადმორიცხვით');

    expect(repliesSent()[0])->toContain('შავი საღამოს კაბა, M, 1 ცალი.')
        ->not->toContain('შეკვეთის გასაფორმებლად');
});

it('adds no contact list when Claude’s answer has no "ask_for"', function () {
    [, $connection] = shopForClaude();
    $answer = dressAnswerAskingFor('კარგი, შავი საღამოს კაბა M ზომაში.', []);
    unset($answer['ask_for']);
    claudeAnswers([$answer]);

    buyerSends($connection, 'შავი კაბა M ზომა მინდა');

    expect(repliesSent()[0])->toEndWith('კარგი, შავი საღამოს კაბა M ზომაში.')
        ->not->toContain('შეკვეთის გასაფორმებლად');
});

it('swaps the model’s own contact request for the app’s list even when it left ask_for empty', function () {
    [, $connection] = shopForClaude();
    claudeAnswers([dressAnswerAskingFor('კარგი, შავი საღამოს კაბა M ზომაში. მომწერეთ ტელეფონის ნომერი და მისამართი ქალაქით, გთხოვთ.', [], ['city' => 'თბილისი'])]);

    buyerSends($connection, 'შავი კაბა M ზომა მინდა');

    expect(repliesSent()[0])->toEndWith("კარგი, შავი საღამოს კაბა M ზომაში.\n\nშეკვეთის გასაფორმებლად მომწერეთ:\n• ტელეფონის ნომერი\n• მისამართი (ქუჩა და ნომერი)");
});

it('takes out the model’s own contact request however it words it', function (string $request) {
    [, $connection] = shopForClaude();
    claudeAnswers([dressAnswerAskingFor("კარგი, შავი საღამოს კაბა M ზომაში. {$request}", ['phone', 'city', 'address'])]);

    buyerSends($connection, 'შავი კაბა M ზომა მინდა');

    expect(repliesSent()[0])->toEndWith("კარგი, შავი საღამოს კაბა M ზომაში.\n\nშეკვეთის გასაფორმებლად მომწერეთ:\n• ტელეფონის ნომერი\n• ქალაქი\n• მისამართი (ქუჩა და ნომერი)");
})->with([
    'ტელეფონის ნომერი და მისამართი დაგვიწერეთ, რომ გავაფორმოთ.',
    'გთხოვთ, დაგვიტოვეთ ტელეფონის ნომერი და მისამართი.',
    'გთხოვთ, მოგვწერეთ თქვენი ტელეფონის ნომერი.',
    'გვჭირდება თქვენი ტელეფონის ნომერი და მისამართი ქალაქით.',
    'საკონტაქტო მონაცემებს დაგიწერთ.',
    'შეკვეთისთვის დაგჭირდებათ ტელეფონის ნომერი და მისამართი.',
    'რა ტელეფონის ნომერზე და მისამართზე მოგიტანოთ?',
]);

it('keeps every item of a website order even when Claude names only the last one', function () {
    [$shop, $connection] = shopForClaude();
    [$dress, $bag] = inShop($shop, function () use ($shop): array {
        $bag = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'ტყავის ჩანთა', 'sell_price' => 8000]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $bag->id, 'size' => null, 'color' => null, 'stock_qty' => 3]);

        return [Product::query()->where('name', 'შავი საღამოს კაბა')->sole(), $bag];
    });
    claudeAnswers([['reply' => 'მადლობა!', 'handoff' => 'none', 'order' => [
        'items' => [['product' => 'ტყავის ჩანთა', 'size' => null, 'color' => null, 'quantity' => 1]],
        'phone' => null, 'city' => null, 'address' => null, 'delivery' => null, 'payment' => null,
    ]]]);

    buyerSends($connection, "გამარჯობა! მინდა შევუკვეთო:\n\n1. შავი საღამოს კაბა (ზომა: M) × 1 — 120 ₾\n https://shop.netlify.app/p/{$dress->id}-kaba\n2. ტყავის ჩანთა × 2 — 160 ₾\n https://shop.netlify.app/p/{$bag->id}-chanta");

    $items = inShop($shop, fn () => ChatConversation::sole())->extracted['items'];

    expect(array_map(fn (array $item): array => [$item['productId'], $item['size'], $item['quantity']], $items))->toBe([
        [$dress->id, 'M', 1],
        [$bag->id, null, 2],
    ]);
});

it('always sends the bank details and asks for a screenshot when the buyer pays by transfer', function () {
    [, $connection] = shopForClaude();
    claudeAnswers([['reply' => 'მადლობა!', 'handoff' => 'none']]);

    buyerSends($connection, "მისამართი: ყაზბეგის გამზირი 11ა\nგადახდა: საბანკო გადარიცხვა");

    $sent = repliesSent();
    expect($sent)->toHaveCount(2)
        ->and($sent[1])->toContain('TBC: GE00TB0000000000000000')
        ->toContain('სქრინშოტი');
});

it('sends the bank details once when the assistant is switched off', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['settings' => [...$shop->settings, 'ai_replies' => false]]);

    buyerSends($connection, 'გადმორიცხვით გადავიხდი');

    expect(repliesSent())->toHaveCount(1)
        ->and(repliesSent()[0])->toContain('TBC: GE00TB0000000000000000')->toContain('სქრინშოტი');

    buyerSends($connection, 'მადლობა');

    expect(repliesSent())->toHaveCount(1);
});

it('does not repeat bank details the assistant already wrote', function () {
    [, $connection] = shopForClaude();
    claudeAnswers([['reply' => 'ანგარიში: TBC: GE00TB0000000000000000, გამოგვიგზავნეთ სქრინშოტი.', 'handoff' => 'none']]);

    buyerSends($connection, 'გადარიცხვით მინდა');

    expect(repliesSent())->toHaveCount(1);
});

it('tells Claude what the owner wrote about a product for the assistant', function () {
    [$shop, $connection] = shopForClaude();
    inShop($shop, fn () => Product::query()->sole()->update(['ai_notes' => "ორიგინალია,\nმოყვება ბარათი"]));
    $requests = claudeAnswers([['reply' => 'კი, ორიგინალია.', 'handoff' => 'none']]);

    buyerSends($connection, 'შავი კაბა ორიგინალია?');

    $request = claudeRequest($requests);
    expect($request['system'][0]['text'])->toContain('— owner\'s notes: "ორიგინალია, მოყვება ბარათი"');
});

/**
 * A clinic answered by Claude: one service, one switched off, one knowledge entry, and a product it must not see.
 *
 * @return array{0: Shop, 1: ChannelConnection}
 */
function clinicForClaude(): array
{
    [$shop, $connection] = shopForClaude();
    $shop->update(['name' => 'Smile Clinic', 'business_type' => 'clinic', 'settings' => ['ai_replies' => true]]);
    patientsHaveAgreed();

    inShop($shop, function (): void {
        Service::create(['name' => 'კბილების გათეთრება', 'category' => 'ესთეტიკა', 'price' => 35000, 'price_from' => true, 'duration_minutes' => 60]);
        Service::create(['name' => 'იმპლანტაცია', 'duration_minutes' => 30]);
        Service::create(['name' => 'გამორთული სერვისი', 'price' => 100, 'is_active' => false]);
        KnowledgeEntry::create(['title' => 'პარკინგი', 'body' => 'ეზოში უფასო პარკინგია.']);
    });

    return [$shop, $connection];
}

it('answers a clinic’s patient from its services and knowledge, never from a product catalog', function () {
    [, $connection] = clinicForClaude();
    $requests = claudeAnswers([['reply' => 'გათეთრება 350 ₾-დან ღირს.', 'handoff' => 'none']]);

    buyerSends($connection, 'რა ღირს გათეთრება?');

    $request = claudeRequest($requests);

    expect(repliesSent())->toHaveCount(1)
        ->and($request['system'][0]['text'])->toContain('Smile Clinic')
        ->toContain('კბილების გათეთრება')
        ->toContain('350 ₾')
        ->toContain('price on request')
        ->toContain('ეზოში უფასო პარკინგია.')
        ->toContain('112')
        ->not->toContain('გამორთული სერვისი')
        ->not->toContain('შავი საღამოს კაბა')
        ->and(array_keys($request['output_config']['format']['schema']['properties']))->toBe(['language', 'reply', 'handoff', 'lead']);
});

it('never makes an order of a clinic chat, whatever Claude returns', function () {
    [$shop, $connection] = clinicForClaude();
    claudeAnswers([['reply' => 'კლინიკა დაგიდასტურებთ დროს.', 'handoff' => 'order_ready']]);

    buyerSends($connection, 'მინდა ჩაწერა ხვალ 12 საათზე');

    $conversation = inShop($shop, fn () => ChatConversation::sole());

    expect($conversation->handoff_reason)->not->toBe(HandoffReason::OrderReady)
        ->and(inShop($shop, fn () => Order::count()))->toBe(0);
});

it('hands a clinic’s patient to a person, without a catalog reply, when Claude fails', function () {
    [$shop, $connection] = clinicForClaude();
    claudeAnswers([new Response(500)]);

    buyerSends($connection, 'რა ღირს შავი კაბა?');

    expect(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Unsure)
        ->and(implode(' ', repliesSent()))->not->toContain('კაბა');
});

/**
 * A clinic that books in the chat (see bookingClinic: now is Monday 14 December 2026, 08:00): one 30 minute service,
 * one doctor.
 *
 * @return array{0: Shop, 1: ChannelConnection, 2: Service, 3: Doctor}
 */
function clinicThatBooks(array $rules = []): array
{
    [, $shop] = bookingClinic($rules);
    $shop->update(['settings' => [...$shop->settings, 'ai_replies' => true]]);
    patientsHaveAgreed();
    $service = clinicService($shop, 30, ['name' => 'კონსულტაცია']);
    $doctor = clinicDoctor($shop, [$service], ['name' => 'ნინო ბერიძე']);

    return [$shop, ChannelConnection::factory()->create(['shop_id' => $shop->id]), $service, $doctor];
}

/**
 * @param  array<string, mixed>  $action
 * @return array<string, mixed>
 */
function clinicAnswer(string $type, array $action = [], string $reply = '', string $handoff = 'none'): array
{
    return [
        'language' => 'Georgian',
        'action' => ['type' => $type, 'service' => 'კონსულტაცია', 'doctor' => '', 'date' => '', 'time' => '', 'name' => '', 'phone' => '', 'visit' => 0, ...$action],
        'reply' => $reply,
        'handoff' => $handoff,
    ];
}

/**
 * @return array<string, mixed>
 */
function bookAt(string $date, string $time, array $more = []): array
{
    return clinicAnswer('book', ['date' => $date, 'time' => $time, 'name' => 'ანა', 'phone' => '555 12 34 56', ...$more]);
}

/**
 * @return Collection<int, Appointment>
 */
function visitsOf(Shop $shop): Collection
{
    return inShop($shop, fn () => Appointment::query()->orderBy('starts_at')->get());
}

it('offers free times and books the one the patient agrees to, writing the confirmation itself', function () {
    [$shop, $connection, $service, $doctor] = clinicThatBooks();
    $requests = claudeAnswers([
        clinicAnswer('find_times', ['date' => '2026-12-15']),
        ['language' => 'Georgian', 'reply' => 'სამშაბათს თავისუფალია 10:00. გაწყობთ?', 'handoff' => 'none'],
        bookAt('2026-12-15', '10:00'),
    ]);

    buyerSends($connection, 'ხვალ კონსულტაციაზე მინდა ჩაწერა');

    expect(repliesSent()[0])->toContain('10:00. გაწყობთ?')
        ->and(claudeRequest($requests)['system'][0]['text'])->toContain('ნინო ბერიძე')
        ->and(collect(claudeRequest($requests)['messages'])->last()['content'])->toContain('Visits booked from this chat: none.')->toContain('2026-12-15 = Tuesday')
        ->toContain('ნინო ბერიძე: Mon-Sat 10:00-18:00; Sun off')
        ->and(collect(claudeRequest($requests, 1)['messages'])->last()['content'])->toContain('2026-12-15')->toContain('10:00, ნინო ბერიძე')
        ->and(array_keys(claudeRequest($requests, 1)['output_config']['format']['schema']['properties']))->toBe(['language', 'reply', 'handoff', 'lead'])
        ->and(visitsOf($shop))->toHaveCount(0);

    buyerSends($connection, 'კი, ანა 555 12 34 56');

    $visit = visitsOf($shop)->sole();
    expect($visit->source)->toBe(AppointmentSource::Assistant)
        ->and($visit->status)->toBe(AppointmentStatus::Confirmed)
        ->and($visit->doctor_id)->toBe($doctor->id)
        ->and($visit->patient_phone)->toBe('+995555123456')
        ->and($visit->starts_at->setTimezone('Asia/Tbilisi')->format('Y-m-d H:i'))->toBe('2026-12-15 10:00')
        ->and($visit->chat_conversation_id)->toBe(inShop($shop, fn () => ChatConversation::sole())->id)
        ->and(repliesSent()[1])->toContain('ჩაგწერეთ')->toContain('ნინო ბერიძე')->toContain('10:00')->toContain('15 დეკემბერს')
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBeNull();
});

it('never books one of several offered times the patient did not choose', function () {
    [$shop, $connection] = clinicThatBooks();
    $requests = claudeAnswers([
        clinicAnswer('find_times', ['date' => '2026-12-15']),
        ['language' => 'Georgian', 'reply' => 'სამშაბათს თავისუფალია 10:00, 11:00 ან 12:00. რომელი გირჩევნიათ?', 'handoff' => 'none'],
        bookAt('2026-12-15', '10:00'),
        ['language' => 'Georgian', 'reply' => 'რომელი დრო გირჩევნიათ: 10:00, 11:00 თუ 12:00?', 'handoff' => 'none'],
        bookAt('2026-12-15', '11:00'),
    ]);

    buyerSends($connection, 'ხვალ კონსულტაციაზე მინდა ჩაწერა');
    buyerSends($connection, 'ანა, 555123456');

    // Only a name and a number came back: the model picked the first time for them, so nothing is booked.
    expect(visitsOf($shop))->toHaveCount(0)
        ->and(collect(claudeRequest($requests, 3)['messages'])->last()['content'])->toContain('Nothing was booked')->toContain('has not chosen that exact time')
        ->and(repliesSent()[1])->not->toContain('ჩაგწერეთ');

    buyerSends($connection, '11:00');

    expect(visitsOf($shop)->sole()->starts_at->setTimezone('Asia/Tbilisi')->format('H:i'))->toBe('11:00');
});

it('books after one offered time and a plain yes', function () {
    [$shop, $connection] = clinicThatBooks();
    claudeAnswers([
        clinicAnswer('find_times', ['date' => '2026-12-15', 'time' => '10:00']),
        ['language' => 'Georgian', 'reply' => 'სამშაბათს 10:00 თავისუფალია. გაწყობთ?', 'handoff' => 'none'],
        bookAt('2026-12-15', '10:00'),
    ]);

    buyerSends($connection, 'სამშაბათს 10:00-ზე შეიძლება?');
    buyerSends($connection, 'კი, ანა 555123456');

    expect(visitsOf($shop)->sole()->starts_at->setTimezone('Asia/Tbilisi')->format('H:i'))->toBe('10:00');
});

it('never books another service than the one the times were for', function () {
    [$shop, $connection, , $doctor] = clinicThatBooks();
    $other = clinicService($shop, 30, ['name' => 'წმენდა']);
    inShop($shop, fn () => $doctor->services()->attach($other->id));
    $requests = claudeAnswers([
        clinicAnswer('find_times', ['date' => '2026-12-15']),
        ['language' => 'Georgian', 'reply' => 'სამშაბათს თავისუფალია 10:00. გაწყობთ?', 'handoff' => 'none'],
        bookAt('2026-12-15', '10:00', ['service' => 'წმენდა']),
        ['language' => 'Georgian', 'reply' => 'რომელ სერვისზე გსურთ ჩაწერა?', 'handoff' => 'none'],
    ]);

    buyerSends($connection, 'ხვალ კონსულტაციაზე მინდა ჩაწერა');
    buyerSends($connection, '10:00, ანა 555123456');

    expect(visitsOf($shop))->toHaveCount(0)
        ->and(collect(claudeRequest($requests, 3)['messages'])->last()['content'])->toContain('were for "კონსულტაცია"');
});

it('books the doctor the patient was shown, not the one the clinic’s rule would pick', function () {
    [$shop, $connection, $service, $first] = clinicThatBooks(['assignment' => 'least_busy']);
    $second = clinicDoctor($shop, [$service], ['name' => 'გიორგი მაისურაძე']);
    clinicVisit($first, '2026-12-15 15:00');
    claudeAnswers([
        clinicAnswer('find_times', ['date' => '2026-12-15', 'time' => '10:00']),
        ['language' => 'Georgian', 'reply' => 'სამშაბათს 10:00 თავისუფალია. გაწყობთ?', 'handoff' => 'none'],
        bookAt('2026-12-15', '10:00'),
    ]);

    buyerSends($connection, 'სამშაბათს 10:00-ზე შეიძლება?');
    buyerSends($connection, 'კი, ანა 555123456');

    $booked = visitsOf($shop)->first(fn (Appointment $visit): bool => $visit->patient_phone === '+995555123456');

    // Both are free at 10:00; the app offered the first, and the less busy second one is not who the patient gets.
    expect($booked->doctor_id)->toBe($first->id)
        ->and($second->id)->not->toBe($first->id);
});

it('does not book the same visit twice', function () {
    [$shop, $connection] = clinicThatBooks();
    claudeAnswers([bookAt('2026-12-15', '10:00'), bookAt('2026-12-15', '10:00')]);

    buyerSends($connection, 'ხვალ 10:00, ანა 555123456');
    buyerSends($connection, 'კი');

    expect(visitsOf($shop))->toHaveCount(1)
        ->and(repliesSent())->toHaveCount(2)
        ->and(repliesSent()[1])->toContain('გელოდებით')->toContain('10:00');
});

it('offers other times when the chosen one is taken or too far ahead', function (string $date) {
    [$shop, $connection, , $doctor] = clinicThatBooks();
    clinicVisit($doctor, '2026-12-15 10:00');
    $requests = claudeAnswers([
        bookAt($date, '10:00'),
        ['language' => 'Georgian', 'reply' => 'ჩაგწერეთ!', 'handoff' => 'none'],
    ]);

    buyerSends($connection, 'ხვალ 10:00-ზე ჩამწერეთ, ანა 555123456');

    // The second answer claimed a booking: the app's own list of times is sent instead.
    expect(visitsOf($shop))->toHaveCount(1)
        ->and(collect(claudeRequest($requests, 1)['messages'])->last()['content'])->toContain('Nothing was booked')->toContain('Free times')
        ->and(repliesSent()[0])->toContain('თავისუფალი დროებია')->not->toContain('ჩაგწერეთ');
})->with(['taken' => '2026-12-15', 'beyond days_ahead' => '2027-03-01']);

it('never cancels or moves a visit of another chat', function (string $type) {
    [$shop, $connection, , $doctor] = clinicThatBooks();
    $other = clinicVisit($doctor, '2026-12-17 10:00');
    $requests = claudeAnswers([
        clinicAnswer($type, ['visit' => 1, 'date' => '2026-12-17', 'time' => '11:00']),
        ['language' => 'Georgian', 'reply' => 'ამას ჩვენი გუნდი მოაგვარებს.', 'handoff' => 'requested'],
    ]);

    buyerSends($connection, 'ჩემი ვიზიტი გააუქმეთ, 555123456');

    expect($other->fresh()->status)->toBe(AppointmentStatus::Confirmed)
        ->and($other->fresh()->starts_at->equalTo($other->starts_at))->toBeTrue()
        ->and(json_encode(claudeRequest($requests), JSON_UNESCAPED_UNICODE))->not->toContain($other->patient_name);
})->with(['cancel', 'move']);

it('moves and cancels this chat’s own visit', function () {
    [$shop, $connection] = clinicThatBooks();
    claudeAnswers([
        bookAt('2026-12-16', '10:00'),
        clinicAnswer('move', ['visit' => 1, 'date' => '2026-12-17', 'time' => '11:00']),
        clinicAnswer('cancel', ['visit' => 1, 'date' => '2026-12-17', 'time' => '11:00']),
    ]);

    buyerSends($connection, '10:00-ზე ჩამწერეთ, ანა 555123456');
    buyerSends($connection, 'გადამიტანეთ ხუთშაბათს 11:00-ზე');

    expect(visitsOf($shop)->sole()->starts_at->setTimezone('Asia/Tbilisi')->format('Y-m-d H:i'))->toBe('2026-12-17 11:00');

    buyerSends($connection, 'გააუქმეთ');

    expect(visitsOf($shop)->sole()->status)->toBe(AppointmentStatus::Cancelled)
        ->and(repliesSent()[2])->toContain('გაუქმებულია');
});

it('hands a late cancellation to the team', function () {
    [$shop, $connection] = clinicThatBooks();
    claudeAnswers([bookAt('2026-12-14', '15:00'), clinicAnswer('cancel', ['visit' => 1])]);

    buyerSends($connection, 'ჩამწერეთ დღეს 15:00-ზე, ანა 555123456');
    buyerSends($connection, 'გააუქმეთ');

    expect(visitsOf($shop)->sole()->status)->toBe(AppointmentStatus::Confirmed)
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Requested);
});

it('does not allow more visits from one chat with another phone number', function () {
    [$shop, $connection] = clinicThatBooks(['max_upcoming_per_patient' => 1]);
    claudeAnswers([bookAt('2026-12-15', '10:00'), bookAt('2026-12-16', '10:00', ['phone' => '599 00 00 00'])]);

    buyerSends($connection, 'ხვალ 10:00-ზე ჩამწერეთ, ანა 555123456');
    buyerSends($connection, 'კიდევ, 599000000');

    expect(visitsOf($shop))->toHaveCount(1)
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBeNull();
});

it('asks for the phone number before booking', function () {
    [$shop, $connection] = clinicThatBooks();
    claudeAnswers([bookAt('2026-12-15', '10:00', ['phone' => '123'])]);

    buyerSends($connection, 'ხვალ 10:00-ზე ჩამწერეთ, ანა 123');

    expect(visitsOf($shop))->toHaveCount(0)->and(repliesSent()[0])->toContain('მობილურის ნომერი');
});

it('books as waiting for confirmation when the clinic confirms by hand', function () {
    [$shop, $connection] = clinicThatBooks(['confirmation' => 'manual']);
    claudeAnswers([bookAt('2026-12-15', '10:00')]);

    buyerSends($connection, 'ხვალ 10:00-ზე ჩამწერეთ, ანა 555123456');

    expect(visitsOf($shop)->sole()->status)->toBe(AppointmentStatus::Pending)
        ->and(repliesSent()[0])->toContain('დაგიდასტურებთ')->not->toContain('ჩაგწერეთ');
});

it('never books on an emergency', function () {
    [$shop, $connection] = clinicThatBooks();
    claudeAnswers([[...bookAt('2026-12-15', '10:00'), 'reply' => 'სასწრაფოდ დარეკეთ 112-ზე!', 'handoff' => 'unsure']]);

    buyerSends($connection, 'სახე მისივდება და ვერ ვსუნთქავ, ჩამწერეთ, ანა 555123456');

    expect(visitsOf($shop))->toHaveCount(0)
        ->and(repliesSent()[0])->toContain('112')
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Unsure);
});

it('takes wishes for the team, as before, when booking in the chat is off', function () {
    [$shop, $connection] = clinicThatBooks(['enabled' => false]);
    $requests = claudeAnswers([['reply' => 'კლინიკა დაგიდასტურებთ.', 'handoff' => 'requested']]);

    buyerSends($connection, 'ხვალ 12 საათზე ჩამწერეთ');

    expect(array_keys(claudeRequest($requests)['output_config']['format']['schema']['properties']))->toBe(['language', 'reply', 'handoff', 'lead'])
        ->and(claudeRequest($requests)['system'][0]['text'])->toContain('you cannot book')
        ->and(visitsOf($shop))->toHaveCount(0)
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Requested);
});

it('replaces a reply that claims a booking nothing backs up', function () {
    [$shop, $connection] = clinicThatBooks();
    claudeAnswers([clinicAnswer('none', reply: 'ჩაგწერეთ ხვალ 12:00-ზე.')]);

    buyerSends($connection, 'ხვალ 12:00 იყოს');

    expect(repliesSent()[0])->toContain('ვიზიტი ჯერ არ ჩამიწერია')->not->toContain('ჩაგწერეთ')
        ->and(visitsOf($shop))->toHaveCount(0);
});

it('tells Claude which date a weekday in the patient’s message is', function (string $text, string $date) {
    [, $connection] = clinicThatBooks();
    $requests = claudeAnswers([clinicAnswer('none', reply: 'რომელი დრო გაწყობთ?')]);

    buyerSends($connection, $text);

    expect(collect(claudeRequest($requests)['messages'])->last()['content'])->toContain("({$date})");
})->with([
    ['orshabats minda', '2026-12-14'],
    ['ortshabats 16 saatze', '2026-12-14'],
    ['samshabats igive droze', '2026-12-15'],
    ['ხუთშაბათს შეიძლება?', '2026-12-17'],
    ['shabats ro', '2026-12-19'],
]);

it('shows a clinic’s chat the visits booked from it', function () {
    [$shop, $connection] = clinicThatBooks();
    claudeAnswers([bookAt('2026-12-15', '10:00')]);

    buyerSends($connection, 'ხვალ 10:00-ზე ჩამწერეთ, ანა 555123456');

    $conversation = inShop($shop, fn () => ChatConversation::sole());
    $this->actingAs(staffOf($shop))->get(route('inbox.show', $conversation))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('conversation.appointments.0.time', '10:00'));
});

/*
| What the owner wrote on Shop details reaches Claude, and what Claude cannot answer comes back to the owner.
*/

it('tells Claude the facts the owner wrote about the shop, each on one line', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['settings' => [...$shop->settings,
        'about' => "Women's clothing\nfrom Italy",
        'opening_hours' => 'Daily 11–20',
        'reply_hours' => 'Within an hour',
        'delivery_time_city' => 'The next day',
        'delivery_time_elsewhere' => '2–3 days',
        'delivery_abroad' => 'No',
        'authenticity' => 'All original',
        'warranty' => 'Six months',
        'size_guide' => "S is 36\nM is 38",
        'discounts_note' => 'Prices are fixed',
        'gift_wrapping' => 'Free',
        'preorders' => 'In three weeks',
        'wholesale' => 'From 10 pieces',
        'extra_info' => 'Closed on holidays',
    ]]);
    $requests = claudeAnswers([['reply' => 'კი', 'handoff' => 'none']]);

    buyerSends($connection, 'რამდენ დღეში მომიტანთ?');

    expect(claudeRequest($requests)['system'][0]['text'])
        ->toContain('- What the shop sells: "Women\'s clothing from Italy"')
        ->toContain('- Opening hours: "Daily 11–20"')
        ->toContain('- When the team replies: "Within an hour"')
        ->toContain('- How long delivery takes, in the owner\'s words: in Tbilisi: "The next day"; elsewhere: "2–3 days".')
        ->not->toContain('Delivery times are not given')
        ->toContain('- Delivery abroad: "No"')
        ->toContain('- Whether items are original or authentic: "All original"')
        ->toContain('- Warranty: "Six months"')
        ->toContain('or the shop facts below on whether items are original and on warranty, settle it')
        ->toContain('- Size guide and how items fit (answer size and fit questions from it): "S is 36 M is 38"')
        ->toContain('the only discounted prices are the running sales under "Sales"): "Prices are fixed"')
        ->toContain('- Gift wrapping: "Free"')
        ->toContain('- Pre-orders and custom orders: "In three weeks"')
        ->toContain('- Wholesale: "From 10 pieces"')
        ->toContain('- Anything else the owner wants you to know: "Closed on holidays"');
});

it('leaves out every fact the owner did not write', function () {
    [, $connection] = shopForClaude();
    $requests = claudeAnswers([['reply' => 'კი', 'handoff' => 'none']]);

    buyerSends($connection, 'რა ღირს კაბა?');

    expect(claudeRequest($requests)['system'][0]['text'])
        ->toContain('Delivery times are not given')
        ->toContain('or the shop\'s answers to common questions, settle it')
        ->not->toContain('owner\'s own words')
        ->not->toContain('How long delivery takes')
        ->not->toContain('- Opening hours')
        ->not->toContain('- Warranty')
        ->not->toContain('- Gift wrapping');
});

it('gives the delivery time the owner wrote for one place only', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['settings' => [...$shop->settings, 'delivery_time_city' => 'მეორე დღეს']]);
    $requests = claudeAnswers([['reply' => 'კი', 'handoff' => 'none']]);

    buyerSends($connection, 'როდის მომიტანთ?');

    expect(claudeRequest($requests)['system'][0]['text'])
        ->toContain('in Tbilisi: "მეორე დღეს"; elsewhere: not given (the team confirms the delivery day when it confirms the order).');
});

it('gives Claude all the common questions, however long they are together', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['settings' => [...$shop->settings, 'faq' => [
        ...array_fill(0, 5, ['question' => 'Question?', 'answer' => str_repeat('ა', 980)]),
        ['question' => 'Last one?', 'answer' => 'The very last answer.'],
    ]]]);
    $requests = claudeAnswers([['reply' => 'კი', 'handoff' => 'none']]);

    buyerSends($connection, 'რა ღირს კაბა?');

    expect(claudeRequest($requests)['system'][0]['text'])->toContain('Last one? The very last answer."');
});

it('keeps the question it could not answer for the owner', function () {
    [$shop, $connection] = shopForClaude();
    claudeAnswers(array_fill(0, 2, ['reply' => '', 'handoff' => 'unsure']));

    buyerSends($connection, '  ბათუმის ფილიალი გაქვთ?  ');

    $question = inShop($shop, fn () => AssistantQuestion::sole());
    expect($question->question)->toBe('ბათუმის ფილიალი გაქვთ?')
        ->and($question->chat_conversation_id)->toBe(inShop($shop, fn () => ChatConversation::sole())->id);
});

it('keeps one copy of a question, and only the newest ones', function () {
    [$shop, $connection] = shopForClaude();
    inShop($shop, fn () => AssistantQuestion::factory()->create(['shop_id' => $shop->id, 'question' => 'ბათუმის ფილიალი გაქვთ?']));
    claudeAnswers(array_fill(0, 2, ['reply' => '', 'handoff' => 'unsure']));

    buyerSends($connection, 'ბათუმის ფილიალი გაქვთ?');

    expect(inShop($shop, fn () => AssistantQuestion::count()))->toBe(1);

    [$full, $fullConnection] = shopForClaude();
    inShop($full, fn () => AssistantQuestion::factory()->count(AssistantQuestion::MAX_PER_SHOP)->create(['shop_id' => $full->id]));
    $oldest = inShop($full, fn () => AssistantQuestion::query()->min('id'));
    claudeAnswers(array_fill(0, 2, ['reply' => '', 'handoff' => 'unsure']));

    buyerSends($fullConnection, 'ახალი კითხვა');

    expect(inShop($full, fn () => AssistantQuestion::count()))->toBe(AssistantQuestion::MAX_PER_SHOP)
        ->and(inShop($full, fn () => AssistantQuestion::query()->whereKey($oldest)->exists()))->toBeFalse()
        ->and(inShop($full, fn () => AssistantQuestion::query()->where('question', 'ახალი კითხვა')->exists()))->toBeTrue();
});

it('keeps no question when the chat goes to a person for another reason', function () {
    [$shop, $connection] = shopForClaude();
    claudeAnswers([['reply' => '', 'handoff' => 'return']]);

    buyerSends($connection, 'კაბა არ მომერგო');

    expect(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Return)
        ->and(inShop($shop, fn () => AssistantQuestion::count()))->toBe(0);
});

it('keeps no question from a clinic’s patients', function () {
    [$shop, $connection] = clinicForClaude();
    claudeAnswers(array_fill(0, 2, ['reply' => '', 'handoff' => 'unsure']));

    buyerSends($connection, 'ბავშვებს იღებთ?');

    expect(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Unsure)
        ->and(inShop($shop, fn () => AssistantQuestion::count()))->toBe(0);
});

it('answers an AI responder’s customer from what its AI knows, without any calendar or order', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['name' => 'Glow Studio', 'business_type' => 'responder', 'settings' => ['ai_replies' => true]]);

    inShop($shop, function (): void {
        KnowledgeEntry::create(['title' => 'სახის წმენდა', 'body' => 'ფასი 80 ₾-დან.']);
        KnowledgeEntry::create(['title' => 'პარკინგი', 'body' => 'ეზოში უფასო პარკინგია.']);
    });

    $requests = claudeAnswers([['language' => 'Georgian', 'reply' => 'სახის წმენდა 80 ₾-დან ღირს.', 'handoff' => 'none']]);

    buyerSends($connection, 'რა ღირს სახის წმენდა?');

    $request = claudeRequest($requests);

    expect(repliesSent())->toHaveCount(1)
        ->and($request['system'][0]['text'])->toContain('Glow Studio')
        ->toContain('სახის წმენდა')
        ->toContain('ეზოში უფასო პარკინგია.')
        ->not->toContain('Doctors who take bookings')
        ->not->toContain('112')
        ->and(array_keys($request['output_config']['format']['schema']['properties']))->toBe(['language', 'reply', 'handoff', 'lead']);
});

it('thinks again with the same model before handing over, and answers when the answer was there', function () {
    [$shop, $connection] = shopForClaude();
    $requests = claudeAnswers([
        ['reply' => '', 'handoff' => 'unsure'],
        ['reply' => 'მიტანა 5 ₾ ღირს.', 'handoff' => 'none'],
    ]);

    buyerSends($connection, 'კურიერი რამდენი დამიჯდება?');

    expect($requests)->toHaveCount(2)
        ->and(claudeRequest($requests, 1)['model'])->toBe('claude-haiku-5-5')
        ->and(repliesSent()[0])->toContain('მიტანა 5 ₾ ღირს.')
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBeNull();
});

it('sends only the handover line when it really does not know, not its own “I don’t know”', function () {
    [$shop, $connection] = shopForClaude();
    claudeAnswers(array_fill(0, 2, ['reply' => 'ამაზე ზუსტი ინფორმაცია არ მაქვს.', 'handoff' => 'unsure']));

    buyerSends($connection, 'ბათუმის ფილიალი გაქვთ');

    expect(implode(' ', repliesSent()))->not->toContain('ზუსტი ინფორმაცია არ მაქვს')
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Unsure);
});

it('corrects an offer to tell the customer something that came out as an offer to ask them', function (string $draft, string $sent) {
    expect(GeorgianEditor::polish($draft))->toBe($sent);
})->with([
    'about prices' => ['გსურთ ფასების შესახებაც გკითხოთ?', 'გსურთ ფასების შესახებაც გითხრათ?'],
    'after another sentence' => ['ვებსაიტსაც ვქმნით. გნებავთ, პაკეტებზეც გკითხოთ?', 'ვებსაიტსაც ვქმნით. გნებავთ, პაკეტებზეც გითხრათ?'],
    'may I ask you something stays' => ['შეიძლება რამე გკითხოთ?', 'შეიძლება რამე გკითხოთ?'],
    'a price in another sentence stays' => ['ფასი 99 ₾-ია. გსურთ, რამე გკითხოთ?', 'ფასი 99 ₾-ია. გსურთ, რამე გკითხოთ?'],
]);

describe('double check before sending', function () {
    beforeEach(function () {
        config(['businessos.assistant.double_check' => true]);
    });

    it('sends the reply as corrected by the second read', function () {
        [, $connection] = shopForClaude();
        $requests = claudeAnswers([
            ['reply' => 'The dress is 210 GEL.', 'handoff' => 'none'],
            ['reply' => 'The dress is 120 GEL.', 'handoff' => 'none'],
        ]);

        buyerSends($connection, 'how much is the black dress?');

        expect($requests)->toHaveCount(2)
            ->and(json_encode(claudeRequest($requests, 1)))->toContain('The dress is 210 GEL.')
            ->and(implode("\n", repliesSent()))->toContain('The dress is 120 GEL.')->not->toContain('210');
    });

    it('sends the first reply when the second read cannot be used', function (array|Response $second) {
        [, $connection] = shopForClaude();
        claudeAnswers([['reply' => 'The dress is 120 GEL.', 'handoff' => 'none'], $second]);

        buyerSends($connection, 'how much is the black dress?');

        expect(implode("\n", repliesSent()))->toContain('The dress is 120 GEL.');
    })->with([
        'the API fails' => [fn () => new Response(500, [], '{}')],
        'an empty reply' => [['reply' => '', 'handoff' => 'none']],
        'an unexpected shape' => [fn () => new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'content' => [['type' => 'text', 'text' => 'looks good!']], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]))],
    ]);

    it('checks an AI responder’s answer too', function () {
        [$shop, $connection] = shopForClaude();
        $shop->update(['business_type' => 'responder', 'settings' => ['ai_replies' => true]]);
        $requests = claudeAnswers([
            ['reply' => 'We open at 12.', 'handoff' => 'none', 'language' => 'English'],
            ['reply' => 'We open at 10.', 'handoff' => 'none', 'language' => 'English'],
        ]);

        buyerSends($connection, 'when do you open?');

        expect($requests)->toHaveCount(2)
            ->and(implode("\n", repliesSent()))->toContain('We open at 10.');
    });

    it('does not read a handover again', function () {
        [$shop, $connection] = shopForClaude();
        $shop->update(['business_type' => 'responder', 'settings' => ['ai_replies' => true]]);
        $requests = claudeAnswers([['reply' => '', 'handoff' => 'requested', 'language' => 'English']]);

        buyerSends($connection, 'I would like to book something for Friday');

        expect($requests)->toHaveCount(1);
    });
});

describe('lead scoring from the assistant’s answer', function () {
    it('saves how interested the buyer is, with the reason, and tells the team', function () {
        [$shop, $connection] = shopForClaude();
        $requests = claudeAnswers([['reply' => 'M ზომა გვაქვს.', 'handoff' => 'none', 'lead' => ['level' => 'hot', 'reason' => 'უნდა კაბა M ზომაში', 'signals' => ['wants_to_order', 'asks_payment']]]]);

        buyerSends($connection, 'ეს კაბა მომწონს');

        $customer = inShop($shop, fn () => Customer::sole());
        expect($customer->lead_level)->toBe(LeadLevel::Hot)
            ->and($customer->lead_reason)->toBe('უნდა კაბა M ზომაში')
            ->and($customer->lead_by_person)->toBeFalse()
            ->and(claudeRequest($requests)['system'][0]['text'])->toContain('the "lead" field')
            ->and(claudeRequest($requests)['output_config']['format']['schema']['required'])->toContain('lead')
            ->and(claudeRequest($requests)['output_config']['format']['schema']['properties']['lead']['required'])->toContain('signals');
        Notification::assertSentTimes(LeadNotification::class, 1);
    });

    it('saves it when the same answer hands the chat over, without a second alert', function () {
        [$shop, $connection] = shopForClaude();
        $shop->update(['business_type' => 'responder', 'settings' => ['ai_replies' => true]]);
        claudeAnswers([['language' => 'Georgian', 'reply' => '', 'handoff' => 'requested', 'lead' => ['level' => 'hot', 'reason' => 'ჩაწერა უნდა']]]);

        buyerSends($connection, 'პარასკევს მოვალ');

        expect(inShop($shop, fn () => Customer::sole())->lead_level)->toBe(LeadLevel::Hot)
            ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Requested);
        Notification::assertSentTimes(ChatHandoffNotification::class, 1);
        Notification::assertSentTimes(LeadNotification::class, 0);
    });

    it('keeps the lead when a second look takes over the answer without saying', function () {
        [$shop, $connection] = shopForClaude();
        claudeAnswers([
            ['reply' => '', 'handoff' => 'unsure', 'lead' => ['level' => 'warm', 'reason' => 'asked about delivery']],
            ['reply' => '', 'handoff' => 'unsure'],
        ]);

        buyerSends($connection, 'ბათუმში აგზავნით');

        expect(inShop($shop, fn () => Customer::sole())->lead_level)->toBe(LeadLevel::Warm);
    });

    it('saves it from a clinic’s answer', function () {
        [$shop, $connection] = clinicForClaude();
        claudeAnswers([['language' => 'Georgian', 'reply' => 'გთხოვთ მოგვწეროთ დღე.', 'handoff' => 'none', 'lead' => ['level' => 'warm', 'reason' => 'იკითხა კონსულტაცია']]]);

        buyerSends($connection, 'კონსულტაცია გაქვთ?');

        expect(inShop($shop, fn () => Customer::sole())->lead_level)->toBe(LeadLevel::Warm);
    });

    it('ignores what the double check says about the lead', function () {
        config(['businessos.assistant.double_check' => true]);
        [$shop, $connection] = shopForClaude();
        claudeAnswers([
            ['reply' => 'The dress is 120 GEL.', 'handoff' => 'none', 'lead' => ['level' => 'warm', 'reason' => 'asked about the dress', 'signals' => ['asks_price', 'asks_size', 'asks_delivery']]],
            ['reply' => 'The dress is 120 GEL.', 'handoff' => 'none', 'lead' => ['level' => 'hot', 'reason' => 'something else', 'signals' => ['wants_to_order', 'asks_payment']]],
        ]);

        buyerSends($connection, 'the black dress, is it nice?');

        $customer = inShop($shop, fn () => Customer::sole());
        expect($customer->lead_level)->toBe(LeadLevel::Warm)
            ->and($customer->lead_reason)->toBe('asked about the dress');
    });

    it('leaves a buyer cold when the answer says nothing usable about the lead', function (mixed $lead) {
        [$shop, $connection] = shopForClaude();
        claudeAnswers([['reply' => 'გამარჯობა! რით შემიძლია დაგეხმაროთ?', 'handoff' => 'none', ...($lead === 'absent' ? [] : ['lead' => $lead])]]);

        buyerSends($connection, 'გამარჯობა');

        $customer = inShop($shop, fn () => Customer::sole());
        expect($customer->lead_level)->toBe(LeadLevel::Cold)->and($customer->lead_reason)->toBeNull();
    })->with(['absent' => ['absent'], 'none' => [['level' => 'none', 'reason' => '']], 'nonsense' => [['level' => 'boiling']]]);
});

it('has a ready answer for a message that is only a thank you or a goodbye', function (string $message, ?string $reply) {
    expect(SignOffReplies::for($message)['reply'] ?? null)->toBe($reply);
})->with([
    ['დიდი მადლობა!', 'არაფრის! კარგ დღეს გისურვებთ 😊'],
    ['კარგი, გმადლობთ 😊', 'არაფრის! კარგ დღეს გისურვებთ 😊'],
    ['madloba', 'არაფრის! კარგ დღეს გისურვებთ 😊'],
    ['ნახვამდის', 'ნახვამდის! კარგ დღეს გისურვებთ 😊'],
    ['thank you so much', 'You’re welcome! Have a nice day 😊'],
    ['bye', 'Goodbye! Have a nice day 😊'],
    ['спасибо большое', 'Пожалуйста! Хорошего дня 😊'],
    ['მადლობა, და რა ღირს?', null],
    ['მადლობა მაგრამ ძვირია', null],
    ['thanks, I want the Pro plan', null],
    ['კარგი', null],
    ['ok', null],
    ['👍', null],
]);

it('answers a thank you without asking Claude', function () {
    [, $connection] = shopForClaude();
    $requests = claudeAnswers([]);

    buyerSends($connection, 'დიდი მადლობა!');

    expect($requests)->toHaveCount(0)
        ->and(implode("\n", repliesSent()))->toContain('არაფრის! კარგ დღეს გისურვებთ');
});

it('corrects the wishes the model gets wrong inside a longer answer', function (string $draft, string $sent) {
    expect(GeorgianEditor::polish($draft))->toBe($sent);
})->with([
    ['არაფერს. კარგი დღე გისურვებთ! 😊', 'არაფრის. კარგ დღეს გისურვებთ! 😊'],
    ['კარგი საღამო გისურვებთ', 'კარგ საღამოს გისურვებთ'],
    ['სასიამოვნო დღე გისურვებთ!', 'სასიამოვნო დღეს გისურვებთ!'],
    ['კარგ დღეს გისურვებთ', 'კარგ დღეს გისურვებთ'],
]);

// --- What the assistant knows about each doctor ---

it('tells Claude each doctor’s specialty, languages, experience, short bio and their own price, time and note', function () {
    [$shop, $connection, $service, $doctor] = clinicThatBooks();
    inShop($shop, function () use ($doctor, $service): void {
        $doctor->update([
            'specialty' => 'ორთოდონტი',
            'languages' => ['ka', 'en'],
            'experience_years' => 7,
            'bio' => 'ბიოს დასაწყისი. '.str_repeat('გრძელი ტექსტი ', 60).'ბოლო_სიტყვა',
        ]);
        $doctor->services()->updateExistingPivot($service->id, ['price' => 8000, 'duration_minutes' => 45, 'note' => 'რენტგენი შედის']);
        $service->update(['price' => 5000]);
    });
    $requests = claudeAnswers([clinicAnswer('none', reply: 'კი.')]);

    buyerSends($connection, 'მომიყევით ნინო ბერიძეზე');

    $system = claudeRequest($requests)['system'][0]['text'];
    expect($system)->toContain('ნინო ბერიძე (specialty: ორთოდონტი; speaks: Georgian, English; 7 years of experience; about: ბიოს დასაწყისი.')
        ->toContain('კონსულტაცია (80 ₾, 45 min; რენტგენი შედის)')
        ->not->toContain('ბოლო_სიტყვა')
        ->toContain('only from the doctors listed');
});

it('gives each doctor’s own price when two doctors charge differently, and the service’s when none is set', function () {
    [$shop, $connection, $service, $first] = clinicThatBooks();
    $second = clinicDoctor($shop, [$service], ['name' => 'გიორგი ახალაძე']);
    inShop($shop, function () use ($first, $service): void {
        $service->update(['price' => 5000]);
        $first->services()->updateExistingPivot($service->id, ['price' => 9000]);
    });
    $requests = claudeAnswers([clinicAnswer('none', reply: 'კი.')]);

    buyerSends($connection, 'რა ღირს კონსულტაცია დოქტორ გიორგისთან?');

    $system = claudeRequest($requests)['system'][0]['text'];
    expect($system)->toContain('ნინო ბერიძე (specialty: სტომატოლოგი): კონსულტაცია (90 ₾, 30 min)')->toContain('გიორგი ახალაძე (specialty: სტომატოლოგი): კონსულტაცია (50 ₾, 30 min)');
});

it('does not describe a doctor who takes no bookings, or is switched off, and says nobody does a service nobody does', function () {
    [$shop, $connection, $service] = clinicThatBooks();
    clinicDoctor($shop, [$service], ['name' => 'ფარული ექიმი', 'accepts_bookings' => false, 'bio' => 'საიდუმლო ბიო', 'languages' => ['ru']]);
    clinicDoctor($shop, [$service], ['name' => 'გათიშული ექიმი', 'is_active' => false]);
    inShop($shop, fn () => Service::query()->create(['name' => 'ნაყარი სერვისი', 'duration_minutes' => 30]));
    $requests = claudeAnswers([clinicAnswer('none', reply: 'ვერ ვიცი.')]);

    buyerSends($connection, 'ვინ არის ფარული ექიმი?');

    $system = claudeRequest($requests)['system'][0]['text'];
    expect($system)->not->toContain('ფარული ექიმი')->not->toContain('საიდუმლო ბიო')->not->toContain('გათიშული ექიმი')
        ->toContain('A doctor not listed below is unknown to you')
        ->toContain('A service nobody below does cannot be booked here')
        // The service is still listed with its price; only the doctors' list decides who does it.
        ->toContain('ნაყარი სერვისი');
});

it('lets patients ask who speaks a language by listing the languages of each doctor', function () {
    [$shop, $connection, $service, $doctor] = clinicThatBooks();
    clinicDoctor($shop, [$service], ['name' => 'ანა კვარაცხელია', 'languages' => ['ru', 'en']]);
    inShop($shop, fn () => $doctor->update(['languages' => ['ka']]));
    $requests = claudeAnswers([clinicAnswer('none', reply: 'კი.')]);

    buyerSends($connection, 'ვინ ლაპარაკობს ინგლისურად?');

    expect(claudeRequest($requests)['system'][0]['text'])->toContain('ნინო ბერიძე (specialty: სტომატოლოგი; speaks: Georgian)')->toContain('ანა კვარაცხელია (specialty: სტომატოლოგი; speaks: Russian, English)')->toContain('Who speaks a language: name only the doctors listed with it');
});

it('names each doctor’s next days with a free time with every message', function () {
    [$shop, $connection, $service, $doctor] = clinicThatBooks();
    clinicVisit($doctor, '2026-12-14 10:00', 480);
    $requests = claudeAnswers([clinicAnswer('none', reply: 'კი.')]);

    buyerSends($connection, 'როდის არის თავისუფალი ნინო?');

    $message = collect(claudeRequest($requests)['messages'])->last()['content'];
    // Monday the 14th is full for the day; the next three days are named.
    expect($message)->toContain('Next days with free times, by doctor:')->toContain('ნინო ბერიძე: 2026-12-15, 2026-12-16, 2026-12-17')->not->toContain('2026-12-14,');
});

it('still lists the doctors for questions when booking in the chat is switched off', function () {
    [$shop, $connection, , $doctor] = clinicThatBooks(['enabled' => false]);
    inShop($shop, fn () => $doctor->update(['specialty' => 'თერაპევტი']));
    $requests = claudeAnswers([clinicAnswer('none', reply: 'კი.')]);

    buyerSends($connection, 'ვინ არის ნინო?');

    expect(claudeRequest($requests)['system'][0]['text'])->toContain('ნინო ბერიძე (specialty: თერაპევტი)');
});

it('books at the doctor’s own price when the assistant books', function () {
    [$shop, $connection, $service, $doctor] = clinicThatBooks();
    inShop($shop, function () use ($doctor, $service): void {
        $service->update(['price' => 5000]);
        $doctor->services()->updateExistingPivot($service->id, ['price' => 9000]);
    });
    claudeAnswers([bookAt('2026-12-15', '10:00')]);

    buyerSends($connection, 'ხვალ 10:00-ზე ჩამწერეთ, ანა 555 12 34 56');

    expect(visitsOf($shop)->sole()->price)->toBe(9000);
});

/**
 * A barbershop that books in the chat (see clinicThatBooks).
 *
 * @return array{0: Shop, 1: ChannelConnection}
 */
function barbershopThatBooks(): array
{
    [$shop, $connection] = clinicThatBooks();
    $shop->update(['business_type' => 'appointments', 'address' => 'Chavchavadze Ave 37', 'settings' => [...$shop->settings, 'appointment_kind' => 'barbershop']]);

    return [$shop, $connection];
}

it('writes the booking confirmation of a Georgian chat in Georgian, also when it is typed in Latin letters', function () {
    [$shop, $connection] = barbershopThatBooks();
    claudeAnswers([bookAt('2026-12-15', '10:00', ['name' => 'Ana', 'phone' => '555 12 34 56'])]);

    buyerSends($connection, 'chamicerit xval 10:00-ze, Ana 555 12 34 56');

    expect(visitsOf($shop))->toHaveCount(1)
        ->and(repliesSent()[0])->toContain('ჩაგწერეთ')->toContain('მისამართი')->not->toContain('Address')->not->toContain('You are booked');
});

it('hands the chat of an appointments business with no services to the team', function () {
    [$shop, $connection] = barbershopThatBooks();
    inShop($shop, fn () => Service::query()->update(['is_active' => false]));
    claudeAnswers([['language' => 'English', 'reply' => 'I do not have the service list yet.', 'handoff' => 'none']]);

    buyerSends($connection, 'how much is a haircut');

    expect(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Unsure);
});

it('keeps a chat of an appointments business with services at the assistant when it answers a price', function () {
    [$shop, $connection] = barbershopThatBooks();
    claudeAnswers([['language' => 'English', 'reply' => 'A haircut costs 25 GEL.', 'handoff' => 'none']]);

    buyerSends($connection, 'how much is a haircut');

    expect(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBeNull();
});

it('hands a photo sent to an appointments business to the team instead of reading it', function () {
    [$shop, $connection] = barbershopThatBooks();
    claudeAnswers([['language' => 'English', 'reply' => 'Nice photo.', 'handoff' => 'none']]);
    Http::fake(['cdn.example.com/*' => Http::response('', 404)]);

    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => 'igsid-1'], 'recipient' => ['id' => $connection->external_id], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => 'm_'.fake()->uuid(), 'text' => 'I want this haircut', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example.com/cut.jpg']]]],
        ]]]],
    ]);

    expect(repliesSent())->not->toContain('Nice photo.')
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Unsure);
});

it('mends a wrong weekday in a reply in code, without asking Claude again', function () {
    [, $connection] = clinicThatBooks();
    $requests = claudeAnswers([clinicAnswer('none', reply: 'ხვალ, ოთხშაბათს, 15 დეკემბერს, რომელი დრო გაწყობთ?')]);

    buyerSends($connection, 'ხვალ მინდა');

    expect(count($requests))->toBe(1)
        ->and(repliesSent()[0])->toContain('სამშაბათს')->not->toContain('ოთხშაბათს');
});

it('asks Claude once more when a reply names a time that is in no data', function () {
    [, $connection] = clinicThatBooks();
    $requests = claudeAnswers([
        clinicAnswer('none', reply: 'ხვალ 13:17 თავისუფალია.'),
        clinicAnswer('none', reply: 'რომელი დრო გაწყობთ ხვალ?'),
    ]);

    buyerSends($connection, 'ხვალ რომელი დროა თავისუფალი?');

    expect(count($requests))->toBe(2)
        ->and(json_encode(claudeRequest($requests, 1), JSON_UNESCAPED_UNICODE))->toContain('13:17')->toContain('was not sent')
        ->and(repliesSent()[0])->toContain('რომელი დრო გაწყობთ')->not->toContain('13:17');
});

it('hands the chat to the team with a safe line when the second reply fails the guard too', function () {
    [$shop, $connection] = clinicThatBooks();
    claudeAnswers([
        clinicAnswer('none', reply: 'ხვალ 13:17 თავისუფალია.'),
        clinicAnswer('none', reply: 'ჩვენ არ ვთავაზობთ ასეთ მომსახურებას.'),
    ]);

    buyerSends($connection, 'ხვალ რომელი დროა თავისუფალი?');

    expect(repliesSent()[0])->toContain('თქვენი შეტყობინება ჩვენს გუნდს აქვს')->not->toContain('13:17')
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Unsure)
        ->and(ReplyGuard::regenerationsToday($shop->id))->toBeGreaterThan(0);
});

it('asks once more when a return is handed over without stating the written return conditions', function () {
    [$shop, $connection] = shopForClaude();
    $shop->update(['settings' => [...$shop->settings, 'return_policy' => '14 days, tag on']]);
    $requests = claudeAnswers([
        ['language' => 'English', 'reply' => '', 'handoff' => 'return'],
        ['language' => 'English', 'reply' => 'You can return it within 14 days with the tag on.', 'handoff' => 'return'],
    ]);

    buyerSends($connection, 'I bought a dress last week and it does not fit. Can I return it?');

    expect(count($requests))->toBe(2)
        ->and(repliesSent()[0])->toContain('14 days')
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe(HandoffReason::Return);
});

it('lists sold-out sizes next to the sizes in stock without the reply guard handing the chat over', function () {
    [$shop, $connection] = shopForClaude();
    $requests = claudeAnswers([['language' => 'English', 'reply' => 'Size 38 is sold out. We have sizes 37, 39 and 40 in stock.', 'handoff' => 'none']]);

    buyerSends($connection, 'Do you have the dress in size 38?');

    expect(count($requests))->toBe(1)
        ->and(repliesSent()[0])->toContain('37, 39 and 40')
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBeNull();
});

it('keeps a finished order ready when the buyer only confirms it, but not when they want something else', function (string $message, HandoffReason $reason) {
    [$shop, $connection] = shopForClaude();
    claudeAnswers([
        finishedDressOrder('შავი საღამოს კაბა, M — 120 ₾ + მიტანა 5 ₾ = 125 ₾.'),
        ['reply' => 'შეკვეთა უკვე გადაცემულია ჩვენს გუნდს.', 'handoff' => 'requested'],
    ]);

    buyerSends($connection, 'შავი კაბა M, 592159966, თბილისი, ჭავჭავაძის 12, გადმორიცხვით');
    buyerSends($connection, $message);

    expect(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBe($reason);
})->with([
    'a confirmation' => ['კი, დაადასტურეთ შეკვეთა', HandoffReason::OrderReady],
    'a cancellation' => ['აღარ მინდა, გააუქმეთ შეკვეთა', HandoffReason::Requested],
]);

it('moves the visit on a plain yes even when Claude only answers in words', function () {
    [$shop, $connection] = clinicThatBooks();
    claudeAnswers([
        bookAt('2026-12-15', '12:00'),
        clinicAnswer('find_times', ['date' => '2026-12-15', 'time' => '16:00', 'visit' => 1]),
        ['language' => 'Georgian', 'reply' => 'სამშაბათს 16:00 თავისუფალია. გადავიტანოთ?', 'handoff' => 'none'],
        clinicAnswer('none', [], 'კარგი, გადატანას ვცდილობთ და დაგიდასტურებთ.'),
    ]);

    buyerSends($connection, 'სამშაბათს 12:00, ანა 555123456');
    buyerSends($connection, 'უკაცრავად, შეიძლება 16:00-ზე გადავიტანოთ?');
    buyerSends($connection, 'კი');

    expect(visitsOf($shop)->map(fn (Appointment $visit): string => ClinicTime::local($shop, $visit->starts_at)->format('H:i'))->all())->toBe(['16:00'])
        ->and(repliesSent()[2])->toContain('გადავიტანეთ')->not->toContain('ვცდილობთ');
});

it('answers an evening hour written as 7:30 instead of giving the chat to the team', function () {
    [$shop, $connection] = clinicThatBooks();
    claudeAnswers([
        ['language' => 'Georgian', 'reply' => 'ხვალ 18:00-მდე ვმუშაობთ. რომელ სერვისზე გსურთ ჩაწერა?', 'handoff' => 'none'],
        clinicAnswer('none', [], '19:30-ზე უკვე დაკეტილი ვართ. რომელ სერვისზე გსურთ ჩაწერა?'),
    ]);

    buyerSends($connection, 'სამუშაოს მერე მინდა მოსვლა');
    buyerSends($connection, '7:30-ზე იყოს');

    expect(repliesSent()[1])->toContain('19:30-ზე უკვე დაკეტილი ვართ')
        ->and(inShop($shop, fn () => ChatConversation::sole())->handoff_reason)->toBeNull();
});
