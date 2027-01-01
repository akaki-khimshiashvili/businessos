<?php

use App\Enums\BusinessType;
use App\Enums\ChatStatus;
use App\Enums\ConsentAnswer;
use App\Enums\HandoffReason;
use App\Enums\LeadLevel;
use App\Enums\ShopRole;
use App\Enums\StaffPermission;
use App\Jobs\AnswerChatAutomatically;
use App\Jobs\ProcessMetaWebhook;
use App\Models\Appointment;
use App\Models\ChannelConnection;
use App\Models\ChatConsent;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Doctor;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\ChatHandoffNotification;
use App\Services\Account\ShopData;
use App\Services\Assistant\AssistantDecision;
use App\Services\Assistant\ChatAssistant;
use App\Services\Assistant\ChatConsentGate;
use App\Services\Assistant\ConsentWords;
use App\Services\Assistant\PatientLanguage;
use App\Services\Posts\PostReader;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/*
| A clinic's patient agrees before the AI assistant reads their chat. (The queue runs synchronously.)
*/

/**
 * @return array{0: User, 1: Shop, 2: ChannelConnection, 3: object{read: list<list<string>>}} The last one records what the AI was given
 */
function clinicWithAssistant(bool $whatsapp = false): array
{
    $owner = User::factory()->create();
    $shop = Shop::factory()->clinic()->create(['name' => 'Smile', 'settings' => ['ai_replies' => true]]);
    $shop->addMember($owner, ShopRole::Owner);
    $factory = ChannelConnection::factory();
    $connection = ($whatsapp ? $factory->whatsapp() : $factory)->create(['shop_id' => $shop->id]);

    $assistant = new class implements ChatAssistant
    {
        /** @var list<list<string>> */
        public array $read = [];

        public function decide(ChatConversation $conversation): AssistantDecision
        {
            $this->read[] = array_column($conversation->currentMessages(), 'text');

            return AssistantDecision::answer('A check-up is 50 GEL.');
        }
    };
    app()->instance(ChatAssistant::class, $assistant);

    return [$owner, $shop, $connection, $assistant];
}

function patientWrites(ChannelConnection $connection, string $text, string $from = 'patient-1', ?string $mid = null): void
{
    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => $from], 'recipient' => ['id' => $connection->external_id], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => $mid ?? 'm_'.fake()->uuid(), 'text' => $text],
        ]]]],
    ]);
    test()->travel(5)->seconds();
}

/**
 * @return list<array<string, mixed>>
 */
function messagesToPatient(): array
{
    return Http::recorded(fn ($request) => str_ends_with($request->url(), '/messages'))->map(fn ($pair) => $pair[0]->data())->values()->all();
}

function patientChat(Shop $shop): ChatConversation
{
    return inShop($shop, fn () => ChatConversation::query()->sole());
}

beforeEach(function () {
    Notification::fake();
    config(['businessos.assistant.reply_delay' => 0]);
    Http::fake([
        'graph.facebook.com/*/messages' => fn ($request) => Http::response(isset($request['messaging_product']) ? ['messages' => [['id' => 'wamid.'.uniqid()]]] : ['message_id' => 'm_'.uniqid()]),
        'graph.facebook.com/*' => Http::response(['name' => 'Nino', 'username' => 'nino.b_92']),
        'cdn.example/*' => Http::response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), 200, ['Content-Type' => 'image/png']),
    ]);
});

it('asks before the AI reads anything, then answers the first question after a yes and never asks again', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();

    patientWrites($connection, 'გამარჯობა, კბილი მტკივა, რა ღირს კონსულტაცია?');

    $sent = messagesToPatient();
    expect($assistant->read)->toBe([])
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]['message']['text'])->toContain('„Smile“', '18+', 'თანახმა ხართ', 'მშობელი', ChatConsentGate::pageUrl($shop, 'ka'))
        ->and(array_column($sent[0]['message']['quick_replies'], 'title'))->toBe(['დიახ, თანახმა ვარ', 'ოპერატორის მოთხოვნა'])
        ->and(patientChat($shop)->ai_consent)->toBeNull();

    patientWrites($connection, 'თანახმა ვარ');

    expect($assistant->read)->toBe([['გამარჯობა, კბილი მტკივა, რა ღირს კონსულტაცია?']])
        ->and(patientChat($shop)->hasAiConsent())->toBeTrue()
        ->and(messagesToPatient())->toHaveCount(2);

    $proof = inShop($shop, fn () => ChatConsent::query()->sole());
    expect($proof->answer)->toBe(ConsentAnswer::Granted)
        ->and($proof->reply)->toBe('თანახმა ვარ')
        ->and($proof->question)->toBe($sent[0]['message']['text'])
        ->and($proof->customer_id)->not->toBeNull();

    test()->travel(3)->days();
    patientWrites($connection, 'კიდევ ერთი კითხვა მაქვს');

    expect($assistant->read)->toHaveCount(2)
        ->and(messagesToPatient())->toHaveCount(3);
});

it('leaves a patient who says no to people, and lets them change their mind', function () {
    [$owner, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს კონსულტაცია?');
    patientWrites($connection, 'ოპერატორი');

    expect(patientChat($shop)->ai_consent)->toBe(ConsentAnswer::Declined)
        ->and(patientChat($shop)->handoff_reason)->toBe(HandoffReason::NoConsent)
        ->and(patientChat($shop)->canResumeAi(true))->toBeFalse()
        ->and($assistant->read)->toBe([]);

    // The team cannot send the chat to the AI for a suggestion either.
    $this->actingAs($owner)->postJson(route('inbox.suggest', patientChat($shop)->id))->assertForbidden()->assertJson(['blocked' => 'no_consent']);
    expect($assistant->read)->toBe([]);

    patientWrites($connection, 'თანახმა ვარ, მაგრამ ჯერ ფასი');
    expect($assistant->read)->toBe([]);

    patientWrites($connection, 'თანახმა ვარ!');
    expect(patientChat($shop)->hasAiConsent())->toBeTrue()
        ->and(patientChat($shop)->handoff_reason)->toBeNull();
});

it('does not ask again in a later chat after a no', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს კონსულტაცია?');
    patientWrites($connection, 'არა');
    inShop($shop, function (): void {
        $chat = ChatConversation::query()->sole();
        $chat->status = ChatStatus::Done;
        $chat->handBackToAi();
        $chat->save();
    });

    patientWrites($connection, 'კიდევ მაქვს კითხვა');

    expect($assistant->read)->toBe([])
        ->and(messagesToPatient()[array_key_last(messagesToPatient())]['message'])->not->toHaveKey('quick_replies')
        ->and(patientChat($shop)->handoff_reason)->toBe(HandoffReason::NoConsent);
});

it('stops when consent is taken back, even while a person has the chat', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს კონსულტაცია?');
    patientWrites($connection, 'დიახ');
    expect($assistant->read)->toHaveCount(1);

    inShop($shop, function (): void {
        $chat = ChatConversation::query()->sole();
        $chat->handOff(HandoffReason::TakenOver);
        $chat->save();
    });
    patientWrites($connection, 'ვაუქმებ თანხმობას');

    expect(patientChat($shop)->ai_consent)->toBe(ConsentAnswer::Withdrawn)
        ->and($assistant->read)->toHaveCount(1)
        ->and(inShop($shop, fn () => ChatConsent::query()->orderBy('id')->pluck('answer')->all()))->toBe([ConsentAnswer::Granted, ConsentAnswer::Withdrawn]);
});

it('asks at most twice, then a person answers', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს კონსულტაცია?');
    patientWrites($connection, 'დიახ, მაგრამ ჯერ ფასი მითხარით');
    expect(messagesToPatient()[1]['message']['text'])->toContain('დაწერეთ „თანახმა ვარ“');
    patientWrites($connection, 'ფასი?');

    expect($assistant->read)->toBe([])
        ->and(patientChat($shop)->ai_consent)->toBeNull()
        ->and(patientChat($shop)->handoff_reason)->toBe(HandoffReason::NoConsent);
});

it('sends an emergency to 112 and the team instead of asking', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'გულმკერდი მტკივა და სუნთქვა მიჭირს');

    expect(messagesToPatient())->toHaveCount(1)
        ->and(messagesToPatient()[0]['message']['text'])->toContain('112')
        ->and($assistant->read)->toBe([])
        ->and(patientChat($shop)->handoff_reason)->toBe(HandoffReason::Unsure);
});

it('asks again when the question changes', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს კონსულტაცია?');
    patientWrites($connection, 'კი');
    config(['businessos.assistant.consent_version' => 'next']);
    patientWrites($connection, 'ხვალ გაქვთ დრო?');

    expect($assistant->read)->toHaveCount(1)
        ->and(patientChat($shop)->hasAiConsent())->toBeFalse();

    patientWrites($connection, 'კი');
    expect($assistant->read)->toHaveCount(2)
        ->and(patientChat($shop)->hasAiConsent())->toBeTrue();
});

it('uses reply buttons on WhatsApp and reads the tapped one', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant(whatsapp: true);
    $write = fn (array $message) => ProcessMetaWebhook::dispatchSync(['object' => 'whatsapp_business_account', 'entry' => [['id' => $connection->business_account_id, 'changes' => [['field' => 'messages', 'value' => [
        'metadata' => ['phone_number_id' => $connection->external_id],
        'contacts' => [['profile' => ['name' => 'Nino'], 'wa_id' => '995599123456']],
        'messages' => [['from' => '995599123456', 'id' => 'wamid.'.fake()->uuid(), 'timestamp' => (string) now()->getTimestamp(), ...$message]],
    ]]]]]]);

    $write(['type' => 'text', 'text' => ['body' => 'How much is a check-up?']]);
    $sent = messagesToPatient()[0];
    expect($sent['type'])->toBe('interactive')
        ->and(collect($sent['interactive']['action']['buttons'])->pluck('reply.title')->all())->toBe(['Yes, I agree', 'Talk to a person']);

    $write(['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'answer-0', 'title' => 'Yes, I agree']]]);
    expect($assistant->read)->toBe([['How much is a check-up?']]);
});

it('does not ask anyone but clinics', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    $shop->update(['business_type' => BusinessType::Appointments]);
    patientWrites($connection, 'რა ღირს?');

    expect($assistant->read)->toHaveCount(1);
});

it('reads only a plain yes or no', function (string $text, bool $answersQuestion, ?ConsentAnswer $answer) {
    expect(ConsentWords::read($text, $answersQuestion))->toBe($answer);
})->with([
    ['Да, согласен(на)', true, ConsentAnswer::Granted],
    ['Talk to a person', true, ConsentAnswer::Declined],
    ['Оператор', true, ConsentAnswer::Declined],
    ['არ ვარ თანახმა', true, ConsentAnswer::Declined],
    ['კი', false, null],
    ['არა', false, null],
    ['ok', true, null],
    ['დიახ, მაგრამ რატომ?', true, null],
]);

it('reads a yes however it is spelled', function (string $text) {
    expect(ConsentWords::read($text, false))->toBe(ConsentAnswer::Granted)
        ->and(ConsentWords::read($text, true))->toBe(ConsentAnswer::Granted);
})->with([
    'თანახმა ვარ',
    'თანახმავარ',
    'თანახმა',
    'ტანახმა ვარ',
    'თანახმა ვაარ',
    'თანახამ ვარ',
    'თანხმა ვარ',
    'თანახნა ვარ',
    'კარგი, თანახმა ვარ',
    'კი, თანახმა ვარ!!!',
    'და თანახმა ვარ',
    'მე თანახმა ვარ 🙂',
    'ვეთანხმები',
    'ვეტანხმები',
    'ვეთანხმბი',
    'გეთანხმებით',
    'tanaxma var',
    'tanakhma var',
    'tanahma var',
    'tanaqma var',
    'Tanaxma Var',
    'TANAXMA VAR',
    'tanaxmavar',
    'tana xma var',
    'tanaxam var',
    'tanxma var',
    'taanaxma vaar',
    'ki tanaxma war',
    'diax, tanaxma var',
    'vetanxmebi',
    'vetankhmebi',
    'getanxmebit',
    'I agree',
    'i agre',
    'i aggree',
    'agreed',
    'Yes I agree, thank you',
    'i consent',
    'согласен',
    'сагласен',
    'я согласна',
    'да, согласен',
    'soglasen',
    'танахма вар',
    'ефтфчьф мфк',
    'cjukfcty',
]);

it('reads a bare yes only as the answer to the question', function (string $text) {
    expect(ConsentWords::read($text, true))->toBe(ConsentAnswer::Granted)
        ->and(ConsentWords::read($text, false))->toBeNull();
})->with([
    'კი',
    'კიი',
    'კიიი',
    'კი კი',
    'კი ბატონო',
    'დიახ',
    'დიიახ',
    'დიხ',
    'ხო',
    'ჰო',
    'რა თქმა უნდა',
    'ვადასტურებ',
    'ki',
    'KI',
    'kii',
    'diax',
    'diakh',
    'diah',
    'diaq',
    'ra tqma unda',
    'yes',
    'yess',
    'yeah',
    'yep',
    'sure',
    'of course',
    'да',
    'da',
    'конечно',
]);

it('reads a no however it is spelled, never as a yes', function (string $text) {
    expect(ConsentWords::read($text, true))->toBe(ConsentAnswer::Declined)
        ->and(ConsentWords::read($text, false))->toBeNull();
})->with([
    'არა',
    'არაა',
    'არ',
    'არა მადლობა',
    'არ ვარ თანახმა',
    'არვარ თანახმა',
    'თანახმა არ ვარ',
    'თანახმაარ ვარ',
    'არ ვარ ტანახმა',
    'არა ვარ თანახმა',
    'არ ვეთანხმები',
    'არ მინდა',
    'უარი',
    'ara',
    'araa',
    'ar var tanaxma',
    'ar var tanakma',
    'arvar tanaxma',
    'tanaxma ar var',
    'tanaxmar var',
    'ar vetanxmebi',
    'ar minda',
    'no',
    'nope',
    'no thanks',
    'I dont agree',
    'I don’t agree',
    'i do not agre',
    'disagree',
    'dissagree',
    'нет',
    'не согласен',
    'несогласен',
    'nesoglasen',
    'ne soglasen',
    'ოპერატორი',
    'ოპერტორი',
    'operatori',
    'operatpri',
    'opertori',
    'оператор',
    'არა, ოპერატორი',
]);

it('does not take an unclear message for a yes', function (string $text) {
    expect(ConsentWords::read($text, true))->not->toBe(ConsentAnswer::Granted)
        ->and(ConsentWords::read($text, false))->toBeNull();
})->with([
    'ok',
    'კარგი',
    '👍',
    'კი მაგრამ ჯერ ფასი',
    'კი არა',
    'არა, თანახმა ვარ',
    'თანახმა ვარ?',
    'თანახმა ვარ თუ არა',
    'თუ თანახმა ვარ რა ხდება',
    'რა თანხა',
    'tanxa',
    'tanxa ra aris',
    'რაზე უნდა ვიყო თანახმა',
    'do i agree',
    'not sure',
    'i will agree later',
    'why',
    'და',
    'ki magram ra girs',
    'არ ვიცი',
    'ვნახოთ',
    'კიდევ',
    'согласен но сколько стоит',
    'არ მინდა ოპერატორი',
]);

it('never turns a misspelled no into a yes', function (string $refusal) {
    foreach (range(0, mb_strlen($refusal) - 1) as $at) {
        $before = mb_substr($refusal, 0, $at);
        $rest = mb_substr($refusal, $at + 1);

        // A letter missed, doubled, or the next key hit. Losing the "no" itself is a different message.
        foreach ([$rest, mb_substr($refusal, $at, 1).mb_substr($refusal, $at), 's'.$rest, 'e'.$rest, 'ს'.$rest, 'q'.$rest] as $ending) {
            $text = $before.$ending;

            expect(ConsentWords::read($text, true))->not->toBe(ConsentAnswer::Granted, $text);
        }
    }
})->with(['ar var tanaxma', 'tanaxma ar var', 'არ ვარ თანახმა', 'არ ვეთანხმები', 'arvartanaxma', 'tanaxmaarvar', 'i dont agree', 'disagree', 'не согласен', 'несогласен']);

it('sees consent taken back however it is spelled', function (string $text, bool $withdraws) {
    expect(ConsentWords::withdraws($text))->toBe($withdraws);
})->with([
    ['ვაუქმებ თანხმობას', true],
    ['ვაუქმებ თანხობას', true],
    ['vauqmeb tanxmobas', true],
    ['vaukmeb tankhmobas', true],
    ['tanxmobas vauqmeb', true],
    ['გამიუქმეთ თანხმობა', true],
    ['agar var tanaxma', true],
    ['აღარ ვარ ტანახმა', true],
    ['i withdraw my consent', true],
    ['i withdrow my concent', true],
    ['отзываю согласие', true],
    ['ვაუქმებ ვიზიტს', false],
    ['vauqmeb vizits', false],
    ['cancel my appointment', false],
    ['აღარ მოვალ ხვალ', false],
]);

it('recognises the language without AI', function (string $text, ?string $locale) {
    expect(PatientLanguage::detect($text))->toBe($locale);
})->with([
    ['გამარჯობა', 'ka'],
    ['hello გამარჯობა რა ღირს', 'ka'],
    ['gamarjoba', 'ka'],
    ['ra girs konsultacia?', 'ka'],
    ['kbili mtkiva', 'ka'],
    ['hello, ra girs?', 'ka'],
    ['minda chawera xval', 'ka'],
    ['gamarjoba, var nino', 'ka'],
    ['tavisupali dro gaqvt?', 'ka'],
    ['rogor chaveweros eqimtan', 'ka'],
    ['Hello, how much is a check-up?', 'en'],
    ['I need a dentist appointment', 'en'],
    ['hi', 'en'],
    ['my tooth hurts', 'en'],
    ['Merhaba, diş muayenesi ne kadar?', null],
    ['שלום, כמה עולה בדיקה?', null],
    ['Здравствуйте, сколько стоит?', 'ru'],
    ['Болит зуб', 'ru'],
    ['Добрий день, скільки коштує?', 'ru'],
    ['ok', null],
    ['599 12 34 56', null],
    ['👍', null],
    ['', null],
    ['https://example.com/the-price', null],
    ['Nino', null],
    ['salam', null],
]);

it('asks in the patient’s language, and in Georgian when it cannot tell', function (array $texts, string $locale) {
    [, $shop, $connection, $assistant] = clinicWithAssistant();

    foreach ($texts as $text) {
        patientWrites($connection, $text);
    }

    $sent = collect(messagesToPatient())->last()['message'];

    expect($assistant->read)->toBe([])
        ->and($sent['text'])->toContain(ChatConsentGate::pageUrl($shop, $locale), '18', $locale === 'ka' ? 'თანახმა' : ($locale === 'ru' ? 'согласны' : 'agree'))
        ->and(array_column($sent['quick_replies'], 'title'))->toBe([__('Yes, I agree', [], $locale), __('Talk to a person', [], $locale)]);

    patientWrites($connection, __('Yes, I agree', [], $locale));
    $record = inShop($shop, fn () => ChatConsent::query()->sole());
    expect($record->answer)->toBe(ConsentAnswer::Granted)
        ->and($record->page_html)->toContain(['ka' => 'მოკლედ', 'en' => 'In short', 'ru' => 'Коротко'][$locale]);
})->with([
    'unclear' => [['ok'], 'ka'],
    'a number' => [['599 12 34 56'], 'ka'],
    'English' => [['Hi, how much is a check-up?'], 'en'],
    'another language' => [['Merhaba, randevu almak istiyorum'], 'ka'],
    'Russian' => [['Сколько стоит консультация?'], 'ru'],
    'unclear after Russian' => [['Сколько стоит консультация?', '???'], 'ru'],
    'changed to English' => [['გამარჯობა', 'Sorry, do you speak English?'], 'en'],
]);

it('takes a clear yes with something after it, and gives the assistant the rest', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'ჩაწერა მინდა');
    patientWrites($connection, 'თანახმა ვარ, ნინო ბერიძე 599 12 34 56');

    expect(patientChat($shop)->hasAiConsent())->toBeTrue()
        ->and($assistant->read)->toBe([['ჩაწერა მინდა', 'თანახმა ვარ, ნინო ბერიძე 599 12 34 56']]);
});

it('tells a yes with more after it from a yes with a condition', function (string $text, bool $agrees) {
    expect(ConsentWords::read($text, true) === ConsentAnswer::Granted)->toBe($agrees)
        ->and(ConsentWords::read($text, false))->toBeNull();
})->with([
    ['კი თანახმა ვარ, რა ღირს?', true],
    ['tanaxma var, ra girs?', true],
    ['თანახმა ვარ. ხვალ 5-ზე მინდა', true],
    ['I agree, how much is it?', true],
    ['согласна, сколько стоит?', true],
    ['თანახმა ვარ? რა ღირს', false],
    ['თანახმა ვარ, მაგრამ ჯერ ფასი', false],
    ['თანახმა ვარ თუ ექიმი წაიკითხავს', false],
    ['თანახმა ვარ მხოლოდ სახელზე', false],
    ['თანახმა რა ვარ, გავგიჟდი', false],
    ['თანახმა ვარ არანაირად', false],
    ['tanaxma var ar', false],
    ['ვინ გითხრათ რომ თანახმა ვარ', false],
    ['I agree only if it is free', false],
    ['согласен, если бесплатно', false],
    ['კი, რა ღირს?', false],
]);

it('keeps every button short enough for WhatsApp and readable as an answer', function (string $locale) {
    expect(mb_strlen(__('Yes, I agree', [], $locale)))->toBeLessThanOrEqual(20)
        ->and(mb_strlen(__('Talk to a person', [], $locale)))->toBeLessThanOrEqual(20)
        ->and(ConsentWords::read(__('Yes, I agree', [], $locale), true))->toBe(ConsentAnswer::Granted)
        ->and(ConsentWords::read(__('Talk to a person', [], $locale), true))->toBe(ConsentAnswer::Declined);
})->with(['ka', 'en', 'ru']);

it('lists who agreed and who did not, for this clinic only', function () {
    [$owner, $shop, $connection] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს კონსულტაცია?');
    patientWrites($connection, 'თანახმა ვარ');

    $other = Shop::factory()->clinic()->create();
    $otherConnection = ChannelConnection::factory()->create(['shop_id' => $other->id]);
    $otherChat = inShop($other, fn () => ChatConversation::factory()->create(['shop_id' => $other->id, 'channel_connection_id' => $otherConnection->id, 'external_thread_id' => 'x']));
    $chat = patientChat($shop);

    $this->actingAs($owner)->get(route('patients.index', ['answer' => 'granted']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Patients/Index')
        ->has('people.data', 1)
        ->where('people.data.0.key', "p{$chat->customer_id}")
        ->where('people.data.0.consent.answer', 'granted')
        ->where('counts', ['all' => 1, 'coming' => 0, 'granted' => 1, 'declined' => 0, 'none' => 0]));
    $this->get(route('patients.index', ['q' => 'NINO.B']))->assertInertia(fn (Assert $page) => $page->has('people.data', 1));
    $this->get(route('patients.index', ['answer' => 'declined', 'q' => '599']))->assertInertia(fn (Assert $page) => $page->has('people.data', 0));
    $this->get(route('inbox.show', $chat->id))->assertInertia(fn (Assert $page) => $page->where('conversation.consent.answer', 'granted'));
    $this->get(route('patients.show', "c{$otherChat->id}"))->assertNotFound();
    $this->delete(route('patients.destroy', "c{$otherChat->id}"))->assertNotFound();

    [$shopOwner] = ownerWithShop();
    $this->actingAs($shopOwner)->get(route('patients.index'))->assertNotFound();
});

it('keeps a full record of the answer that outlives the chat, and knows the patient when they write again', function () {
    [$owner, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს კონსულტაცია?');
    patientWrites($connection, 'თანახმა ვარ');
    $question = messagesToPatient()[0]['message']['text'];
    $record = inShop($shop, fn () => ChatConsent::query()->sole());

    expect($record->only(['channel', 'account_id', 'contact_account', 'clinic_name', 'question', 'reply']))->toBe([
        'channel' => 'instagram', 'account_id' => 'patient-1', 'contact_account' => 'nino.b_92', 'clinic_name' => 'Smile', 'question' => $question, 'reply' => 'თანახმა ვარ',
    ])
        ->and($record->asked_at->lt($record->replied_at))->toBeTrue()
        ->and($record->reply_mid)->toStartWith('m_')
        ->and($record->page_html)->toContain('Anthropic', 'Smile');

    // Years later the empty chat is gone; the record is not.
    $this->travel(5)->years();
    $this->artisan('model:prune')->assertSuccessful();
    expect(inShop($shop, fn () => ChatConversation::query()->count()))->toBe(0);

    $this->actingAs($owner)->get(route('patients.index'))->assertInertia(fn (Assert $page) => $page->has('people.data', 1)->where('people.data.0.key', "r{$record->id}")->where('people.data.0.consent.answer', 'granted'));
    $this->get(route('patients.show', "r{$record->id}"))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Patients/Show')
        ->has('records', 1)
        ->where('records.0.question', $question)
        ->where('records.0.repliedAt', fn (string $time): bool => str_contains($time, '(UTC+04:00)'))
        ->where('person.chatUrl', null)
        ->where('canDelete', true));

    patientWrites($connection, 'ხვალ გაქვთ დრო?');
    expect($assistant->read)->toHaveCount(2)
        ->and(inShop($shop, fn () => $record->fresh()->chat_conversation_id))->toBe(patientChat($shop)->id);
    $this->get(route('patients.index'))->assertInertia(fn (Assert $page) => $page->where('counts.all', 1));
});

it('lets only the owner delete a record, and then asks the patient from the start', function () {
    [$owner, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს კონსულტაცია?');
    patientWrites($connection, 'თანახმა ვარ');
    $key = 'c'.patientChat($shop)->id;
    $operator = User::factory()->create();
    $shop->addMember($operator, ShopRole::Staff);

    $this->actingAs($operator)->get(route('patients.show', $key))->assertInertia(fn (Assert $page) => $page->where('canDelete', false));
    $this->delete(route('patients.records.destroy', $key))->assertForbidden();
    $this->delete(route('patients.destroy', $key))->assertForbidden();
    expect(inShop($shop, fn () => ChatConsent::query()->count()))->toBe(1);

    $this->actingAs($owner)->delete(route('patients.records.destroy', $key))->assertRedirect(route('patients.show', $key));
    expect(inShop($shop, fn () => ChatConsent::query()->count()))->toBe(0)
        ->and(patientChat($shop)->ai_consent)->toBeNull();

    patientWrites($connection, 'და ხვალ?');
    expect($assistant->read)->toHaveCount(1)
        ->and(collect(messagesToPatient())->last()['message']['text'])->toBe(ChatConsentGate::question($shop, 'ka'));

    patientWrites($connection, 'თანახმა ვარ');
    expect($assistant->read)->toHaveCount(2)
        ->and(inShop($shop, fn () => ChatConsent::query()->count()))->toBe(1);
});

it('deletes everything about a patient, and keeps the contact only while a visit needs it', function (bool $hasVisit) {
    [$owner, $shop, $connection] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს კონსულტაცია?');
    patientWrites($connection, 'თანახმა ვარ');
    $chat = patientChat($shop);

    if ($hasVisit) {
        inShop($shop, fn () => Appointment::factory()->create(['shop_id' => $shop->id, 'doctor_id' => Doctor::factory()->create(['shop_id' => $shop->id])->id, 'customer_id' => $chat->customer_id, 'chat_conversation_id' => $chat->id]));
    }

    $this->actingAs($owner)->delete(route('patients.destroy', "c{$chat->id}"))->assertRedirect(route('patients.index'));

    expect(inShop($shop, fn () => [ChatConversation::query()->count(), ChatConsent::query()->count(), Appointment::query()->count(), Customer::query()->whereKey($chat->customer_id)->count()]))
        ->toBe([0, 0, (int) $hasVisit, (int) $hasVisit]);
})->with([false, true]);

it('passes a request to delete the data to a person, whatever they answered about the AI', function (?string $answer, int $reads) {
    [$owner, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს კონსულტაცია?');

    if ($answer !== null) {
        patientWrites($connection, $answer);
    }

    patientWrites($connection, 'წაშალეთ ჩემი მონაცემები');
    $chat = patientChat($shop);

    expect($assistant->read)->toHaveCount($reads)
        ->and($chat->handoff_reason)->toBe(HandoffReason::DeleteData)
        ->and(collect(messagesToPatient())->last()['message']['text'])->toContain('მონაცემების წაშლაზე');
    Notification::assertSentTo($owner, ChatHandoffNotification::class, fn (ChatHandoffNotification $notification): bool => $notification->toArray($owner)['reason'] === 'delete_data');
    $this->actingAs($owner)->get(route('patients.index'))->assertInertia(fn (Assert $page) => $page->where('people.data.0.wantsDeletion', true));

    // Told once; nothing is deleted without the owner.
    patientWrites($connection, 'წაშალეთ ჩემი მონაცემები!');
    expect(collect(messagesToPatient())->filter(fn (array $sent): bool => str_contains($sent['message']['text'], 'მონაცემების წაშლაზე')))->toHaveCount(1)
        ->and(patientChat($shop)->id)->toBe($chat->id);
})->with([
    'agreed' => ['თანახმა ვარ', 1],
    'said no' => ['არა', 0],
    'never answered' => [null, 0],
]);

it('tells a request to delete data from cancelling a visit', function (string $text, bool $asks) {
    expect(ConsentWords::asksToDeleteData($text))->toBe($asks);
})->with([
    ['წაშალეთ ჩემი მონაცემები', true],
    ['შეგიძლიათ ჩემი ინფორმაცია წაშალოთ?', true],
    ['მინდა მიმოწერის წაშლა', true],
    ['washalet chemi monacemebi', true],
    ['Please delete all my data', true],
    ['I want my data deleted', true],
    ['Удалите мои данные', true],
    ['წაშალეთ ჩემი ჩაწერა', false],
    ['კბილის ამოღება და კერის წაშლა', false],
    ['გააუქმეთ ვიზიტი', false],
    ['Please remove my appointment', false],
    ['can you remove a mole?', false],
    ['More information about tattoo removal', false],
]);

it('shows the page behind the link in the chat’s language, with the clinic’s name kept as text', function () {
    [, $shop] = clinicWithAssistant();
    $shop->update(['name' => 'Smile [x](javascript:1) <b>']);

    $this->get(ChatConsentGate::pageUrl($shop, 'en'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Legal/Document')
        ->where('title', 'How we use your messages')
        ->where('html', fn (string $html): bool => str_contains($html, 'Smile [x](javascript:1) &lt;b&gt;') && ! str_contains($html, '{{') && ! str_contains($html, 'href="javascript')));
    $this->get(ChatConsentGate::pageUrl($shop, 'ka'))->assertOk();
    $this->get(route('legal.ai-chat', ['shop' => $shop->id, 'key' => 'aaaaaaaaaa']))->assertNotFound();
});

it('sorts, scores and picks out nothing before a yes, only who is writing', function () {
    [, $shop, $connection] = clinicWithAssistant();
    patientWrites($connection, 'ჩაწერა მინდა, ფასი? ჩემი ნომერია 599 12 34 56');

    $chat = patientChat($shop);
    expect($chat->extracted['phone'])->toBeNull()
        ->and($chat->confidence)->toBe(0)
        ->and($chat->language)->toBe('ka')
        ->and($chat->customer_id)->not->toBeNull()
        ->and(inShop($shop, fn () => $chat->customer->lead_level))->toBeNull()
        ->and(inShop($shop, fn () => $chat->customer->phone))->toBeNull();

    patientWrites($connection, 'თანახმა ვარ');
    expect(patientChat($shop)->extracted['phone'])->toBe('+995599123456');
});

it('forgets what was worked out about a patient who takes the yes back, and keeps what the team set', function (bool $byTeam) {
    [, $shop, $connection] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს?');
    patientWrites($connection, 'თანახმა ვარ');
    patientWrites($connection, 'ჩემი ნომერია 599 12 34 56');
    $level = fn () => inShop($shop, fn () => patientChat($shop)->customer->lead_level);
    expect($level())->toBe(LeadLevel::Hot);
    inShop($shop, fn () => patientChat($shop)->customer->forceFill(['lead_by_person' => $byTeam])->save());

    patientWrites($connection, 'ვაუქმებ თანხმობას');
    patientWrites($connection, 'ჩაწერა მინდა, 599 12 34 56');

    expect($level())->toBe($byTeam ? LeadLevel::Hot : null)
        ->and(patientChat($shop)->extracted['phone'])->toBeNull()
        ->and(patientChat($shop)->confidence)->toBe(0);
})->with([false, true]);

it('does not let AI look at a shared post before a yes', function () {
    [, $shop, $connection] = clinicWithAssistant();
    $reader = Mockery::mock(PostReader::class);
    $reader->shouldNotReceive('read');
    app()->instance(PostReader::class, $reader);

    ProcessMetaWebhook::dispatchSync(['object' => 'instagram', 'entry' => [['id' => $connection->external_id, 'messaging' => [[
        'sender' => ['id' => 'patient-1'], 'recipient' => ['id' => $connection->external_id], 'timestamp' => now()->getTimestampMs(),
        'message' => ['mid' => 'm_story', 'text' => 'ეს რა ღირს?', 'reply_to' => ['story' => ['id' => '77', 'url' => 'https://cdn.example/story.jpg']]],
    ]]]]]);

    expect(patientChat($shop)->messages[0]['context']['kind'])->toBe('story_reply');
});

it('shows a clinic its first message but never lets it change it', function () {
    [$owner, $shop, $connection] = clinicWithAssistant();
    $shop->update(['settings' => [...$shop->settings, 'ai_intro' => 'Old one']]);

    $this->actingAs($owner)->put(route('settings.shop.update'), ['name' => 'Smile', 'ai_intro' => 'Mine', 'ai_intro_off' => true])->assertSessionHasNoErrors();
    expect($shop->fresh()->settings['ai_intro'])->toBe('Old one')
        ->and($shop->fresh()->settings)->not->toHaveKey('ai_intro_off')
        ->and($shop->fresh()->assistantIntro())->toBeNull();
    $this->get(route('settings.shop'))->assertInertia(fn (Assert $page) => $page->where('details.fixedIntro', ChatConsentGate::question($shop, app()->getLocale())));

    patientWrites($connection, 'გამარჯობა');
    expect(messagesToPatient()[0]['message']['text'])->toBe(ChatConsentGate::question($shop, 'ka'));
});

/**
 * How many times the patient was asked for consent.
 */
function timesAsked(): int
{
    return collect(messagesToPatient())->filter(fn (array $sent): bool => str_contains($sent['message']['text'] ?? '', '/ai-chat/'))->count();
}

it('asks once and remembers the yes, however the patient comes back', function (string $comesBack) {
    [$owner, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს კონსულტაცია?');
    patientWrites($connection, 'თანახმა ვარ');
    $before = inShop($shop, fn () => ChatConsent::query()->sole()->getAttributes());

    match ($comesBack) {
        'next month, messages erased' => (function (): void {
            test()->travel(30)->days();
            test()->artisan('chats:erase-old')->assertSuccessful();
        })(),
        'chat finished' => inShop($shop, function (): void {
            $chat = ChatConversation::query()->sole();
            $chat->status = ChatStatus::Done;
            $chat->save();
            test()->travel(2)->days();
        }),
        'chat deleted by the team' => (function () use ($owner, $shop): void {
            test()->actingAs($owner)->delete(route('inbox.destroy', patientChat($shop)->id))->assertRedirect();
            test()->travel(1)->hours();
        })(),
        'account connected again' => (function () use ($connection): void {
            $externalId = $connection->external_id;
            $shopId = $connection->shop_id;
            ChannelConnection::withoutGlobalScopes()->whereKey($connection->id)->delete();
            ChannelConnection::factory()->create(['shop_id' => $shopId, 'external_id' => $externalId]);
            test()->travel(1)->hours();
        })(),
    };

    foreach (['გამარჯობა, ისევ მე ვარ', 'ხვალ გაქვთ დრო?', 'და ზეგ?'] as $text) {
        patientWrites($connection, $text);
    }

    expect(timesAsked())->toBe(1)
        ->and($assistant->read)->toHaveCount(4);

    // Still one record, and nothing in it changed (only which chat it belongs to).
    $after = inShop($shop, fn () => ChatConsent::query()->sole()->getAttributes());
    expect(collect($after)->except('chat_conversation_id')->all())->toBe(collect($before)->except('chat_conversation_id')->all());
})->with(['next month, messages erased', 'chat finished', 'chat deleted by the team', 'account connected again']);

it('remembers a no the same way and never asks again or uses AI', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს კონსულტაცია?');
    patientWrites($connection, 'არა');

    test()->travel(30)->days();
    test()->artisan('chats:erase-old')->assertSuccessful();
    patientWrites($connection, 'გამარჯობა, ისევ მე ვარ');

    expect(timesAsked())->toBe(1)
        ->and($assistant->read)->toBe([])
        ->and(patientChat($shop)->handoff_reason)->toBe(HandoffReason::NoConsent);
});

it('keeps each patient’s answer apart, and each clinic’s', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს?', 'nino');
    patientWrites($connection, 'რა ღირს?', 'giorgi');
    patientWrites($connection, 'თანახმა ვარ', 'nino');
    expect($assistant->read)->toHaveCount(1);

    patientWrites($connection, 'არა', 'giorgi');
    patientWrites($connection, 'რა ღირს?', 'ana');

    $answers = inShop($shop, fn () => ChatConversation::query()->get()->mapWithKeys(fn (ChatConversation $chat): array => [$chat->external_thread_id => $chat->ai_consent?->value])->all());
    expect($answers)->toEqual(['nino' => 'granted', 'giorgi' => 'declined', 'ana' => null])
        ->and($assistant->read)->toHaveCount(1);

    // The same person at another clinic is a new question.
    $other = Shop::factory()->clinic()->create(['settings' => ['ai_replies' => true]]);
    $otherConnection = ChannelConnection::factory()->create(['shop_id' => $other->id]);
    patientWrites($otherConnection, 'რა ღირს?', 'nino');
    expect($assistant->read)->toHaveCount(1)
        ->and(patientChat($other)->ai_consent)->toBeNull()
        ->and(timesAsked())->toBe(4);
});

it('saves one record when Meta delivers the yes twice or the patient repeats it', function () {
    [, $shop, $connection] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს?');
    patientWrites($connection, 'თანახმა ვარ', mid: 'm_same');
    patientWrites($connection, 'თანახმა ვარ', mid: 'm_same');
    patientWrites($connection, 'თანახმა ვარ');

    expect(inShop($shop, fn () => ChatConsent::query()->count()))->toBe(1)
        ->and(timesAsked())->toBe(1);
});

it('lets someone who said no change their mind long after the old messages were erased', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს კონსულტაცია?');
    patientWrites($connection, 'არა');
    test()->travel(30)->days();
    test()->artisan('chats:erase-old')->assertSuccessful();

    patientWrites($connection, 'გამარჯობა, ხვალ გაქვთ დრო?');
    expect(collect(messagesToPatient())->last()['message']['text'])->toContain('„თანახმა ვარ“');
    patientWrites($connection, 'თანახმა ვარ');

    expect(patientChat($shop)->hasAiConsent())->toBeTrue()
        ->and($assistant->read)->toBe([['გამარჯობა, ხვალ გაქვთ დრო?']]);

    // The proof still says what they agreed to and when they were asked.
    $record = inShop($shop, fn () => ChatConsent::query()->latest('id')->first());
    expect($record->question)->toBe(ChatConsentGate::question($shop, 'ka'))
        ->and($record->asked_at->diffInDays($record->replied_at))->toBeGreaterThan(29.0)
        ->and($record->page_html)->toContain('მოკლედ');
});

it('still answers the first question when the yes comes two days later, and asks again once the question was erased', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს კონსულტაცია?');
    test()->travel(2)->days();
    patientWrites($connection, 'კი');
    expect($assistant->read)->toBe([['რა ღირს კონსულტაცია?']]);

    patientWrites($connection, 'რა ღირს?', 'late');
    test()->travel(9)->days();
    test()->artisan('chats:erase-old')->assertSuccessful();
    patientWrites($connection, 'კი', 'late');
    $late = inShop($shop, fn () => ChatConversation::query()->where('external_thread_id', 'late')->sole());
    expect($late->ai_consent)->toBeNull()->and($assistant->read)->toHaveCount(1)->and(timesAsked())->toBe(3);
});

it('does not take a yes said to the team, or under a post, for consent', function () {
    [$owner, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'კბილი მტკივა');
    $this->actingAs($owner)->post(route('inbox.reply', patientChat($shop)->id), ['text' => 'დღეს მოსვლა შეგიძლიათ?'])->assertSessionHasNoErrors();
    test()->travel(5)->seconds();
    patientWrites($connection, 'კი');
    patientWrites($connection, 'თანახმა ვარ');

    expect(patientChat($shop)->ai_consent)->toBeNull()
        ->and($assistant->read)->toBe([])
        ->and(inShop($shop, fn () => ChatConsent::query()->count()))->toBe(0);

    ProcessMetaWebhook::dispatchSync(['object' => 'instagram', 'entry' => [['id' => $connection->external_id, 'changes' => [['field' => 'comments', 'value' => [
        'id' => 'c1', 'text' => 'თანახმა ვარ', 'from' => ['id' => 'patient-1', 'username' => 'nino.b_92'], 'media' => ['id' => 'p1'],
    ]]]]]]);
    expect(patientChat($shop)->ai_consent)->toBeNull()->and($assistant->read)->toBe([]);
});

it('asks someone who starts with "I agree" before any question', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'თანახმა ვარ');

    expect(patientChat($shop)->ai_consent)->toBeNull()->and($assistant->read)->toBe([])->and(timesAsked())->toBe(1);
});

it('asks when the first message is only a photo or a voice message', function (string $type) {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    ProcessMetaWebhook::dispatchSync(['object' => 'instagram', 'entry' => [['id' => $connection->external_id, 'messaging' => [[
        'sender' => ['id' => 'patient-1'], 'recipient' => ['id' => $connection->external_id], 'timestamp' => now()->getTimestampMs(),
        'message' => ['mid' => 'm_file', 'attachments' => [['type' => $type, 'payload' => ['url' => 'https://cdn.example/file.png']]]],
    ]]]]]);

    expect($assistant->read)->toBe([])->and(timesAsked())->toBe(1)->and(patientChat($shop)->ai_consent)->toBeNull();
})->with(['image', 'audio']);

it('saves the record whatever the length of the name, the answer and Meta’s message id', function () {
    [, $shop, $connection] = clinicWithAssistant();
    $shop->update(['name' => str_repeat('კლინიკა ', 14)]);
    patientWrites($connection, 'რა ღირს?');
    patientWrites($connection, 'თანახმა ვარ, '.str_repeat('ძალიან მტკივა კბილი ', 45), mid: 'm_'.str_repeat('a', 400));

    $record = inShop($shop, fn () => ChatConsent::query()->sole());
    expect($record->answer)->toBe(ConsentAnswer::Granted)
        ->and(mb_strlen($record->reply))->toBeGreaterThan(800)
        ->and($record->reply_mid)->toBe('m_'.str_repeat('a', 400));
});

it('says nothing while the assistant is off, and asks once it is on', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    $shop->update(['settings' => ['ai_replies' => false]]);
    patientWrites($connection, 'რა ღირს?');
    expect(messagesToPatient())->toBe([]);

    $shop->update(['settings' => ['ai_replies' => true]]);
    patientWrites($connection, 'აქ ხართ?');
    expect($assistant->read)->toBe([])->and(patientChat($shop)->ai_consent)->toBeNull();
});

it('gives the chat to a person, not the AI, when the question cannot be sent', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    $connection->update(['status' => ChannelConnection::STATUS_ERROR]);
    patientWrites($connection, 'რა ღირს?');

    expect($assistant->read)->toBe([])
        ->and(patientChat($shop)->ai_consent)->toBeNull()
        ->and(patientChat($shop)->handoff_reason)->toBe(HandoffReason::Failed);
});

it('lets a patient take back a yes whose chat is long gone, and records it', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს?');
    patientWrites($connection, 'თანახმა ვარ');
    test()->travel(5)->years();
    test()->artisan('model:prune')->assertSuccessful();
    patientWrites($connection, 'ვაუქმებ თანხმობას');

    expect($assistant->read)->toHaveCount(1)
        ->and(patientChat($shop)->ai_consent)->toBe(ConsentAnswer::Withdrawn)
        ->and(inShop($shop, fn () => ChatConsent::query()->orderBy('id')->pluck('answer')->all()))->toBe([ConsentAnswer::Granted, ConsentAnswer::Withdrawn]);
});

it('treats someone whose data was deleted as new', function () {
    [$owner, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს?');
    patientWrites($connection, 'თანახმა ვარ');
    $this->actingAs($owner)->delete(route('patients.destroy', 'c'.patientChat($shop)->id));
    test()->travel(1)->minutes();
    patientWrites($connection, 'ისევ მე ვარ');

    expect(timesAsked())->toBe(2)
        ->and($assistant->read)->toHaveCount(1)
        ->and(patientChat($shop)->ai_consent)->toBeNull()
        ->and(patientChat($shop)->messages[0]['text'])->toBe('ისევ მე ვარ');
});

it('pages and searches a long list, and keeps it from staff without chats', function () {
    [$owner, $shop, $connection] = clinicWithAssistant();
    inShop($shop, function () use ($shop, $connection): void {
        foreach (range(1, 35) as $number) {
            ChatConversation::factory()->create(['shop_id' => $shop->id, 'channel_connection_id' => $connection->id, 'external_thread_id' => "t{$number}", 'buyer_name' => "Patient {$number}", 'last_message_at' => now()->subMinutes($number)]);
        }
        ChatConsent::query()->create(['shop_id' => $shop->id, 'answer' => ConsentAnswer::Granted, 'reply' => 'კი', 'version' => ChatConsentGate::version(), 'channel' => 'whatsapp', 'account_id' => '995599111222', 'contact_name' => '100% Ana', 'contact_phone' => '+995599111222']);
    });

    $keys = fn (array $query): array => collect($this->actingAs($owner)->get(route('patients.index', $query))->assertOk()->inertiaProps('people.data'))->pluck('key')->all();
    $all = [...$keys([]), ...$keys(['page' => 2])];
    expect($all)->toHaveCount(36)->and(array_unique($all))->toHaveCount(36)
        ->and($keys(['q' => '100%']))->toHaveCount(1)
        ->and($keys(['q' => '599 111 222']))->toHaveCount(1)
        ->and($keys(['answer' => 'granted']))->toHaveCount(1)
        ->and($keys(['answer' => 'nonsense']))->toHaveCount(30);

    $staff = User::factory()->create();
    $shop->addMember($staff, ShopRole::Staff);
    $member = $shop->members()->where('user_id', $staff->id)->sole();
    $this->actingAs($owner)->put("/team/members/{$member->id}/permissions", ['permissions' => [...StaffPermission::defaults(), 'chats' => false]])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $this->actingAs($staff)->get(route('patients.index'))->assertForbidden();
    $this->get(route('patients.show', $all[0]))->assertForbidden();
});

it('removes a clinic’s records together with the clinic', function () {
    [, $shop, $connection] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს?');
    patientWrites($connection, 'თანახმა ვარ');
    app(ShopData::class)->erase($shop);

    expect(ChatConsent::withoutGlobalScopes()->count())->toBe(0);
});

it('settles quick answers sent before anyone replies: a repeated one counts once, a corrected one wins', function (array $texts, ConsentAnswer $final, int $records) {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს?');
    Queue::fake([AnswerChatAutomatically::class]);

    foreach ($texts as $text) {
        patientWrites($connection, $text);
    }

    expect(patientChat($shop)->ai_consent)->toBe($final)
        ->and(inShop($shop, fn () => ChatConsent::query()->count()))->toBe($records)
        ->and(inShop($shop, fn () => ChatConsent::query()->latest('id')->first()->answer))->toBe($final);

    app()->call([new AnswerChatAutomatically(patientChat($shop)->id), 'handle']);
    expect($assistant->read)->toHaveCount($final === ConsentAnswer::Granted ? 1 : 0);
})->with([
    'yes twice' => [['კი', 'კი'], ConsentAnswer::Granted, 1],
    'I agree twice' => [['თანახმა ვარ', 'თანახმა ვარ'], ConsentAnswer::Granted, 1],
    'no twice' => [['არა', 'არა'], ConsentAnswer::Declined, 1],
    'yes, no' => [['კი', 'არა'], ConsentAnswer::Declined, 2],
    'no, yes' => [['არა', 'კი'], ConsentAnswer::Granted, 2],
    'yes, takes it back' => [['თანახმა ვარ', 'ვაუქმებ თანხმობას'], ConsentAnswer::Withdrawn, 2],
]);

it('never lets the AI read without a yes in any order of messages, and the record always matches the chat', function (int $seed) {
    [$owner, $shop, $connection] = clinicWithAssistant();
    $read = 0;
    app()->instance(ChatAssistant::class, new class($read) implements ChatAssistant
    {
        public function __construct(private int &$read) {}

        public function decide(ChatConversation $conversation): AssistantDecision
        {
            $this->read++;
            expect($conversation->fresh()->hasAiConsent())->toBeTrue();

            return AssistantDecision::answer('A check-up is 50 GEL.');
        }
    });
    mt_srand($seed);
    $says = ['რა ღირს?', 'კი', 'არა', 'თანახმა ვარ', 'tanaxma var', 'ვაუქმებ თანხმობას', 'ok', 'ოპერატორი', 'Hello, how much?', 'I agree', 'Сколько стоит?', 'да', 'წაშალეთ ჩემი მონაცემები', 'თანახმა ვარ, რა ღირს?', '👍', '15 წლის ვარ'];
    $agreed = false;

    for ($step = 0; $step < 14; $step++) {
        $asked = timesAsked();

        match (mt_rand(0, 9)) {
            0 => test()->travel(mt_rand(1, 20))->days(),
            1 => test()->artisan('chats:erase-old'),
            2 => inShop($shop, function (): void {
                $chat = ChatConversation::query()->first();
                $chat?->handBackToAi();
                $chat?->forceFill(['status' => ChatStatus::Done])->save();
            }),
            3 => ($chat = inShop($shop, fn () => ChatConversation::query()->first())) !== null ? $this->actingAs($owner)->delete(route('inbox.destroy', $chat->id)) : null,
            default => patientWrites($connection, $says[mt_rand(0, count($says) - 1)]),
        };
        test()->travel(1)->minutes();

        [$chat, $latest] = inShop($shop, fn () => [ChatConversation::query()->first(), ChatConsent::query()->latest('id')->first()]);

        if ($chat !== null) {
            expect($chat->ai_consent)->toBe($latest?->answer);
        }

        // Once they agreed, the question never comes again.
        if ($agreed) {
            expect(timesAsked())->toBe($asked);
        }

        $agreed = $latest?->answer === ConsentAnswer::Granted;
    }
})->with(range(1, 25));

it('gives someone still typing time to see the question, but never makes an emergency or an answer wait', function (string $text, int $after, int $seconds) {
    [, , $connection] = clinicWithAssistant();
    patientWrites($connection, 'გამარჯობა');
    test()->travel($after)->seconds();
    test()->freezeTime();
    Queue::fake([AnswerChatAutomatically::class]);
    ProcessMetaWebhook::dispatchSync(['object' => 'instagram', 'entry' => [['id' => $connection->external_id, 'messaging' => [[
        'sender' => ['id' => 'patient-1'], 'recipient' => ['id' => $connection->external_id], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'm_next', 'text' => $text],
    ]]]]]);

    Queue::assertPushed(AnswerChatAutomatically::class, fn (AnswerChatAutomatically $job): bool => abs(now()->diffInSeconds($job->delay) - $seconds) <= 2);
})->with([
    'still typing' => ['კბილი მტკივა', 0, 10],
    'a minute later' => ['კბილი მტკივა', 60, 0],
    'yes' => ['კი', 0, 0],
    'no' => ['არა', 0, 0],
    'emergency' => ['სუნთქვა მიჭირს', 0, 0],
]);

it('asks once when several first messages are handled at the same moment', function () {
    [, $shop, $connection] = clinicWithAssistant();
    Queue::fake([AnswerChatAutomatically::class]);
    patientWrites($connection, 'გამარჯობა');
    patientWrites($connection, 'რა ღირს?');
    $chat = patientChat($shop);

    inShop($shop, function () use ($chat, $shop): void {
        // Both were loaded before either one asked.
        [$first, $second] = [$chat->fresh('channelConnection'), $chat->fresh('channelConnection')];
        app(ChatConsentGate::class)->askOrPass($first, $shop);
        app(ChatConsentGate::class)->askOrPass($second, $shop);
    });

    expect(timesAsked())->toBe(1);
});

it('leaves someone who says they are under 18 to a person for good, whenever they say it', function (array $texts, int $reads, int $records) {
    [$owner, $shop, $connection, $assistant] = clinicWithAssistant();

    foreach ($texts as $text) {
        patientWrites($connection, $text);
    }

    $chat = patientChat($shop);
    expect($chat->ai_consent)->toBe(ConsentAnswer::Underage)
        ->and($chat->hasAiConsent())->toBeFalse()
        ->and($chat->canResumeAi(true))->toBeFalse()
        ->and($chat->handoff_reason)->toBe(HandoffReason::NoConsent)
        ->and($assistant->read)->toHaveCount($reads)
        ->and(collect(messagesToPatient())->pluck('message.text')->contains(fn (string $text): bool => str_contains($text, 'გიპასუხებთ ჩვენი თანამშრომელი. AI ასისტენტი თქვენს შეტყობინებებს არ გამოიყენებს.')))->toBeTrue();

    // Agreeing afterwards changes nothing, and nothing more is recorded.
    patientWrites($connection, 'თანახმა ვარ');
    expect(patientChat($shop)->ai_consent)->toBe(ConsentAnswer::Underage)
        ->and($assistant->read)->toHaveCount($reads)
        ->and(inShop($shop, fn () => ChatConsent::query()->count()))->toBe($records);

    $this->actingAs($owner)->get(route('patients.index', ['answer' => 'declined']))->assertInertia(fn (Assert $page) => $page
        ->has('people.data', 1)
        ->where('people.data.0.consent.answer', 'underage'));
})->with([
    'in the first message' => [['გამარჯობა, 15 წლის ვარ, კბილი მტკივა'], 0, 1],
    'as the answer' => [['რა ღირს კონსულტაცია?', 'კი, 15 წლის ვარ'], 0, 1],
    'only the age' => [['რა ღირს კონსულტაცია?', '16'], 0, 1],
    'no and the age' => [['რა ღირს კონსულტაცია?', 'არა, 16 წლის'], 0, 1],
    'after agreeing' => [['რა ღირს კონსულტაცია?', 'კი', '16 წლის ვარ'], 1, 2],
]);

it('asks a minor’s account from the start once the owner deletes the record', function () {
    [$owner, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, '15 წლის ვარ, რა ღირს კონსულტაცია?');
    $this->actingAs($owner)->delete(route('patients.records.destroy', 'c'.patientChat($shop)->id));
    expect(patientChat($shop)->ai_consent)->toBeNull();

    inShop($shop, function (): void {
        $chat = ChatConversation::query()->sole();
        $chat->handBackToAi();
        $chat->save();
    });
    patientWrites($connection, 'დედა ვარ, რა ღირს კონსულტაცია?');
    patientWrites($connection, 'დიახ, თანახმა ვარ');

    expect(patientChat($shop)->hasAiConsent())->toBeTrue()
        ->and($assistant->read)->toHaveCount(1);
});

it('does not take a yes to the question from before it said 18+', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს კონსულტაცია?');
    inShop($shop, function (): void {
        $chat = ChatConversation::query()->sole();
        $chat->messages = array_map(fn (array $message): array => ($message['assistantTag'] ?? null) === ChatConsentGate::ASK_TAG ? [...$message, 'assistantTag' => 'consent_ask'] : $message, $chat->messages);
        $chat->save();
    });

    patientWrites($connection, 'კი');
    expect($assistant->read)->toBe([])
        ->and(patientChat($shop)->ai_consent)->toBeNull()
        ->and(messagesToPatient()[1]['message']['text'])->toContain('18+');

    patientWrites($connection, 'კი');
    expect(patientChat($shop)->hasAiConsent())->toBeTrue();
});

it('tells the writer’s own age under 18 from any other number', function (string $text, bool $underage) {
    expect(ConsentWords::saysUnderage($text))->toBe($underage);
})->with([
    ['15 წლის ვარ', true], ['მე 9 წლის ვარ და კბილი მტკივა', true], ['ვარ 17 წლის', true], ['15-ის ვარ', true], ['თხუთმეტი წლის ვარ', true],
    ['18 წლის ჯერ არ ვარ', true], ['18 არ ვარ', true], ['არ ვარ 18 წლის', true], ['არასრულწლოვანი ვარ', true],
    ['15 wlis var', true], ['me 16 tslis var', true], ['18 wlis ar var', true],
    ["I'm 15", true], ['I am 16 years old', true], ['im 17yo', true], ["I'm under 18", true], ["I'm not 18 yet", true], ['I am a minor', true],
    ['мне 15 лет', true], ['мне ещё нет 18', true], ['я несовершеннолетняя', true],
    ['18 წლის ვარ', false], ['35 წლის ვარ', false], ['115 წლის ვარ', false], ['ოცდათხუთმეტი წლის ვარ', false], ['ოცდა თხუთმეტი წლის ვარ', false],
    ['ჩემი შვილი 15 წლისაა', false], ['15 წლის შვილი მყავს', false], ['მე ვარ 15 წლის ბიჭის დედა', false], ['არასრულწლოვანი არ ვარ', false],
    ['15-ის ვარ ჩაწერილი', false], ['არ ვარ 18 იანვარს თბილისში', false], ['15 is var chawerili', false], ['15-ში მოვალ', false], ['17:00-ზე მინდა', false],
    ["I'm 15 minutes late", false], ["I'm 5 weeks pregnant", false], ['I am 45', false], ['My son is 15', false], ["I'm 18", false],
    ['мне 35 лет', false], ['мне 15 лет назад удалили зуб', false], ['сыну 15 лет', false],
]);

it('takes a tapped button and a typed answer alike', function (string $text, ConsentAnswer $answer) {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'რა ღირს კონსულტაცია?');
    patientWrites($connection, $text);

    expect(patientChat($shop)->ai_consent)->toBe($answer)
        ->and($assistant->read)->toHaveCount($answer === ConsentAnswer::Granted ? 1 : 0);
})->with([
    ['დიახ, თანახმა ვარ', ConsentAnswer::Granted], ['დიახ', ConsentAnswer::Granted], ['diax', ConsentAnswer::Granted], ['ki', ConsentAnswer::Granted],
    ['ოპერატორის მოთხოვნა', ConsentAnswer::Declined], ['operatoris motxovna', ConsentAnswer::Declined], ['ოპერატორი', ConsentAnswer::Declined], ['operatori', ConsentAnswer::Declined], ['ara', ConsentAnswer::Declined],
]);

it('takes an age alone for the writer’s own only as the answer to the question', function (string $text, bool $underage) {
    expect(ConsentWords::saysUnderage($text, true))->toBe($underage)
        ->and(ConsentWords::saysUnderage($text))->toBeFalse();
})->with([
    ['16', true], ['16 წლის', true], ['ara 16 wlis', true], ['no, 16 years old', true], ['16 old', true], ['нет, 15 лет', true], ['9 წლის', true],
    ['18', false], ['25', false], ['5', false], ['16:00', false], ['16 იანვარს', false], ['599 12 34 16', false], ['16 წლის შვილი მყავს', false],
]);

it('knows an age under 18 in Georgian, Latin and Cyrillic letters', function (string $text) {
    expect(ConsentWords::saysUnderage($text))->toBeTrue();
})->with(['16 wlis var', 'me 16 wlis var', '16wlis var', '16wlisvar', '16 tslis var', '16 clis var', "16 ts'lis var", '16 WLIS VAR', '16 wlisa var', 'var 16 wlis', 'me var 15 wlis da kbili mtkiva', '16is var', '16-is var', 'txutmeti wlis var', 'tkhutmeti tslis var', 'teqvsmeti wlis var', 'tekvsmeti wlis var', 'TeqvsmeTi wlis var', 'chvidmeti wlis var', 'CvidmeTi wlis var', 'cameti wlis var', 'tsameti wlis var', 'totxmeti wlis var', 'totkhmeti wlis var', 'txutmetis var', '18 wlis ar var', '18 wlis jer ar var', 'jer 18 wlis ar var', 'ar var 18 wlis', 'arvar 18 wlis', 'ar var 18is', '18 ar var', 'tvrameti wlis ar var', 'arasrulwlovani var', 'arasrultslovani var', 'arasrulclovani var', 'srulwlovani ar var', 'სრულწლოვანი არ ვარ', 'ar var srulwlovani', 'bavshvi var', 'bavSvi var', '16 wlis gogo var', '16 wlis bichi var', '16 წლის ბიჭი ვარ', '16 цдшы мфк', '16 цлис вар', 'mne 15 let', 'mne pyatnadtsat let', 'мне шестнадцать лет', 'mne net 18', 'ya nesovershennoletniy', 'im 16', 'i m 16', 'i am sixteen', 'im 16 yrs old', "I'm a kid", "i'm not over 18", '16 წლის გავხდი', '15 წლის ვარ', 'ვარ 17 წლის', 'თხუთმეტი წლის ვარ', 'არ ვარ 18 წლის', 'არასრულწლოვანი ვარ']);

it('does not take another number or another person’s age for the writer’s', function (string $text) {
    expect(ConsentWords::saysUnderage($text))->toBeFalse();
})->with(['18 wlis var', '35 wlis var', '116 wlis var', 'ocdatxutmeti wlis var', 'ocda txutmeti wlis var', 'otsda tkhutmeti wlis var', 'tvrameti wlis var', 'srulwlovani var', 'arasrulwlovani ar var', '15 wlis shvili myavs', 'chemi shvili 15 wlisaa', 'var 15 wlis bichis deda', '16 wlis gogos deda var', 'bavshvis deda var', '15 is var chawerili', '15-shi moval', '18 ianvars ar var tbilisshi', '18-shi ar var', 'ar var 18 ianvars tavisupali', '16 wlis agar var', 'ar var 16 wlis', '17:00 ze minda', 'mne 35 let', 'mne 15 let nazad udalili zub', 'sinu 15 let', 'im 45', 'im 15 minutes late', '15 wuTi var', 'me var 2 saatshi', 'dRes var 5 saatidan', 'cota avad var']);

it('knows an age as the answer to the question in any letters', function (string $text) {
    expect(ConsentWords::saysUnderage($text, true))->toBeTrue();
})->with(['16', 'me 16', '16 wlis', 'ara 16 wlis', 'ara, 16 wlis var', 'ki 16 wlis', 'diax, 15 wlis', 'teqvsmeti wlis', 'txutmeti', '16 is', '16 wlis gogo', 'sixteen', 'no 16 yo', '16 yrs old', 'under 18', 'not 18', '16 😅', 'нет, 15 лет', 'net 15 let', 'თხუთმეტის', '9 wlis']);

it('does not take another answer to the question for an age', function (string $text) {
    expect(ConsentWords::saysUnderage($text, true))->toBeFalse();
})->with(['18', '18 wlis', '25', '5', '16:00', '16 ianvars', '16 saatze', '16 wlis shvili myavs', 'ki', 'ara', 'diax', 'tvrameti', '599 12 34 16', 'ocdatxutmeti', '2 bavshvi', '5 dges']);

it('takes not wanting the AI for a no in any letters', function (string $text, ?ConsentAnswer $answer) {
    expect(ConsentWords::read($text, true))->toBe($answer);
})->with([
    ['ar minda', ConsentAnswer::Declined], ['ar minda AI', ConsentAnswer::Declined], ['არ მინდა AI', ConsentAnswer::Declined], ['არ მინდა ბოტი', ConsentAnswer::Declined], ['ar minda boti', ConsentAnswer::Declined],
    ['ar mainteresebs', ConsentAnswer::Declined], ['ar mchirdeba', ConsentAnswer::Declined], ['ar mcirdeba AI', ConsentAnswer::Declined], ['cocxal adamians', ConsentAnswer::Declined], ['no ai', ConsentAnswer::Declined], ["I don't want AI", ConsentAnswer::Declined],
    ['adamianTan minda saubari', ConsentAnswer::Declined], ['tanamshromeli', ConsentAnswer::Declined], ['uars vambob', ConsentAnswer::Declined], ['ar vetanxmebi', ConsentAnswer::Declined],
    ['ar minda chawera', null], ['AI minda', null], ['boti xar?', null],
]);

it('sends an emergency typed in Latin letters to 112 without asking', function () {
    [, $shop, $connection, $assistant] = clinicWithAssistant();
    patientWrites($connection, 'suntqva michirs');

    expect(messagesToPatient()[0]['message']['text'])->toContain('112')
        ->and($assistant->read)->toBe([])
        ->and(patientChat($shop)->handoff_reason)->toBe(HandoffReason::Unsure);
});

it('knows an emergency in Latin letters from an ordinary question', function (string $text, bool $urgent) {
    expect((new ReflectionMethod(ChatConsentGate::class, 'isUrgent'))->invoke(null, $text))->toBe($urgent);
})->with([
    ...array_map(fn (string $text): array => [$text, true], ['ver vsuntqav', 'ver vsuntkav', 'suntqva michirs', 'sunTqva miWirs', 'michirs suntqva', 'vixrchobi', 'vikhrchobi', 'gulmkerdi mtkiva', 'gulmkerdi dzalian mtkiva', 'guli mtkiva', 'goneba davkarge', 'gonebas vkargav', 'sisxldena maqvs', 'siskhldena', 'sisxli ar chერდება', 'sisxli ar cherdeba']),
    ...array_map(fn (string $text): array => [$text, false], ['kbili mtkiva', 'konsultacia minda', 'guli kargad maqvs', 'sisxlis analizi minda', 'gulis eqimi gyavt?', 'kardiologi gyavt']),
]);
