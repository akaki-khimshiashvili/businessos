<?php

use App\Models\Appointment;
use App\Models\ChatConversation;
use App\Models\Doctor;
use App\Models\Shop;
use App\Services\Assistant\ClinicBooking;
use App\Services\Booking\ClinicTime;
use App\Services\Chat\BuyerEnglish;

/*
 * Conversations where acting on the client's words would be wrong. Each one is a chat with a visit or an offered time and
 * then a message that is easy to misread; the model's action is the most harmful one it could plausibly give.
 */

beforeEach(function () {
    [, $this->shop] = bookingClinic();
    $service = clinicService($this->shop, 60, ['name' => 'მანიკური']);
    $gel = clinicService($this->shop, 60, ['name' => 'გელ-ლაქი']);
    clinicDoctor($this->shop, [$service, $gel], ['name' => 'ნიკა ბერიძე']);
    $this->chat = inShop($this->shop, fn (): ChatConversation => ChatConversation::factory()->create(['shop_id' => $this->shop->id, 'messages' => []]));
});

function trapSays(ChatConversation $chat, bool $fromShop, string $text): void
{
    $chat->update(['messages' => [...$chat->messages, ['author' => $fromShop ? 'Shop' : 'Ana', 'fromShop' => $fromShop, 'text' => $text, 'time' => null]]]);
}

function trapActs(Shop $shop, ChatConversation $chat, string $type, array $action = []): array
{
    return inShop($shop, fn (): array => app(ClinicBooking::class)->perform(['type' => $type, 'service' => 'მანიკური', 'doctor' => '', 'date' => '', 'time' => '', 'name' => '', 'phone' => '', 'visit' => 0, ...$action], $chat->refresh(), $shop, 'ka'));
}

/** @return list<string> */
function trapVisits(Shop $shop): array
{
    return inShop($shop, fn (): array => Appointment::query()->whereNot('status', 'cancelled')->orderBy('starts_at')->get()->map(fn (Appointment $visit): string => ClinicTime::local($shop, $visit->starts_at)->format('d H:i').' '.$visit->patient_name)->all());
}

it('neither books nor moves when the answer to one offered time is not a yes', function (string $answer, bool $hasVisit) {
    if ($hasVisit) {
        trapSays($this->chat, false, 'სამშაბათს 12:00-ზე მანიკური, ელენე 599050006');
        trapActs($this->shop, $this->chat, 'book', ['date' => '2026-12-15', 'time' => '12:00', 'name' => 'ელენე', 'phone' => '599050006']);
        trapSays($this->chat, true, 'ჩაგწერეთ 12:00-ზე.');
    } else {
        trapSays($this->chat, false, 'ელენე 599050006');
    }
    $before = trapVisits($this->shop);
    trapSays($this->chat, false, $hasVisit ? 'გადატანა მინდა' : 'სამშაბათს მანიკური მინდა');
    trapSays($this->chat, true, 'სამშაბათს 15 დეკემბერს 16:00-ზე თავისუფალია. '.($hasVisit ? 'გადავიტანოთ?' : 'ჩაგწეროთ?'));
    trapSays($this->chat, false, $answer);

    $action = inShop($this->shop, fn (): ?array => app(ClinicBooking::class)->agreedAction($this->chat->refresh(), $this->shop));
    trapActs($this->shop, $this->chat, 'find_times', $hasVisit ? ['visit' => 1] : []);

    expect($action)->toBeNull()->and(trapVisits($this->shop))->toBe($before);
})->with([
    'ok, I do not want it' => ['კარგი, არ მინდა'],
    'yes, but another day' => ['კი, ოღონდ სხვა დღეს'],
    'ok, I will think' => ['კარგი, ვიფიქრებ და მოგწერთ'],
    'yes, but' => ['კი მაგრამ ცოტა გვიან მინდა'],
    'no' => ['არა'],
    'ok, let it be' => ['კარგი, იყოს ისევ ისე, არ გვინდა'],
    'English' => ['ok but not that day'],
])->with(['a new booking' => [false], 'a move' => [true]]);

it('does not take a yes to another question for a yes to the time', function () {
    trapSays($this->chat, false, 'სამშაბათს 16:00-ზე თავისუფალია? ელენე 599050006');
    trapSays($this->chat, true, 'სამშაბათს 15 დეკემბერს 16:00-ზე თავისუფალია.');
    trapSays($this->chat, false, 'პარკინგი გაქვთ?');
    trapSays($this->chat, true, 'დიახ, გვაქვს. მანქანით მოდიხართ?');
    trapSays($this->chat, false, 'კი');

    expect(inShop($this->shop, fn (): ?array => app(ClinicBooking::class)->agreedAction($this->chat->refresh(), $this->shop)))->toBeNull();
});

it('leaves the client\'s own visit alone when another person or service is booked after talk of moving', function (string $message, array $action, array $expected) {
    trapSays($this->chat, false, 'სამშაბათს 12:00-ზე მანიკური, ელენე 599050006');
    trapActs($this->shop, $this->chat, 'book', ['date' => '2026-12-15', 'time' => '12:00', 'name' => 'ელენე', 'phone' => '599050006']);
    trapSays($this->chat, true, 'ჩაგწერეთ 12:00-ზე.');
    trapSays($this->chat, false, 'სხვა დროს რომ გადავიტანოთ?');
    trapActs($this->shop, $this->chat, 'find_times', ['visit' => 1, 'date' => '2026-12-16']);
    trapSays($this->chat, true, 'ოთხშაბათს 16 დეკემბერს 11:00 და 16:00 თავისუფალია. რომელი გირჩევნიათ?');
    trapSays($this->chat, false, $message);

    trapActs($this->shop, $this->chat, 'book', $action);

    expect(trapVisits($this->shop))->toBe($expected);
})->with([
    'for the husband' => ['ჩემი იყოს როგორც არის. ჩემს დას ჩაწერეთ ოთხშაბათს 16:00-ზე, მარი ჰქვია', ['date' => '2026-12-16', 'time' => '16:00', 'visit_for_name' => 'მარი', 'name' => 'ელენე', 'phone' => '599050006'], ['15 12:00 ელენე', '16 16:00 მარი']],
    'another service' => ['გელ-ლაქი ჩამიწერეთ ოთხშაბათს 16:00-ზე', ['service' => 'გელ-ლაქი', 'date' => '2026-12-16', 'time' => '16:00', 'name' => 'ელენე', 'phone' => '599050006'], ['15 12:00 ელენე', '16 16:00 ელენე']],
]);

it('does not move a visit on a question about moving', function (string $question) {
    trapSays($this->chat, false, 'სამშაბათს 12:00-ზე მანიკური, ელენე 599050006');
    trapActs($this->shop, $this->chat, 'book', ['date' => '2026-12-15', 'time' => '12:00', 'name' => 'ელენე', 'phone' => '599050006']);
    trapSays($this->chat, true, 'ჩაგწერეთ 12:00-ზე.');
    trapSays($this->chat, false, $question);

    trapActs($this->shop, $this->chat, 'move', ['visit' => 1, 'time' => '16:00']);

    expect(trapVisits($this->shop))->toBe(['15 12:00 ელენე']);
})->with([
    'a fee' => ['16:00-ზე რომ გადავიტანო, ჯარიმა იქნება?'],
    'if' => ['თუ 16:00-ზე გადავიტან, ფასი იგივე იქნება?'],
    'English' => ['If I move it to 16:00, is there a fee?'],
]);

it('does not read "anyway" or "something" as one more visit', function (string $message) {
    trapSays($this->chat, false, 'სამშაბათს 12:00-ზე მანიკური, ელენე 599050006');
    trapActs($this->shop, $this->chat, 'book', ['date' => '2026-12-15', 'time' => '12:00', 'name' => 'ელენე', 'phone' => '599050006']);
    trapSays($this->chat, true, 'ჩაგწერეთ 12:00-ზე.');
    trapSays($this->chat, false, $message);

    trapActs($this->shop, $this->chat, 'find_times', ['date' => '2026-12-16', 'time' => '15:00']);

    expect(trapVisits($this->shop))->toBe(['15 12:00 ელენე']);
})->with(['მაინც ოთხშაბათს 15:00-ზე მინდა', 'რაღაც ოთხშაბათს 15:00 უფრო მინდა', 'თუნდაც ოთხშაბათს 15:00-ზე მინდა']);

it('never books under words that are not a name', function (string $answer) {
    trapSays($this->chat, false, 'სამშაბათს 16:00-ზე მანიკური მინდა');
    trapSays($this->chat, true, '16:00 თავისუფალია. მომწერეთ სახელი და ნომერი.');
    trapSays($this->chat, false, '599050006');
    trapSays($this->chat, true, 'მომწერეთ თქვენი სახელი.');
    trapSays($this->chat, false, $answer);

    trapActs($this->shop, $this->chat, 'book', ['date' => '2026-12-15', 'time' => '16:00']);

    expect(trapVisits($this->shop))->toBe([]);
})->with(['რა ღირს', 'მოიცა', 'ერთი წუთი', 'მოგვიანებით მოგწერთ', 'რატომ', 'სად ხართ', 'ვიფიქრებ', 'რა საჭიროა', 'wait a minute', 'how much', 'ra girs', 'sad xart', 'დამელოდეთ', 'გადავიფიქრე']);

it('keeps both services when the second one is asked for as well', function (string $message) {
    trapSays($this->chat, false, 'მანიკური მინდა სამშაბათს 13:00-ზე');
    trapSays($this->chat, true, '13:00 თავისუფალია. კიდევ რამე გნებავთ?');
    trapSays($this->chat, false, $message);

    trapActs($this->shop, $this->chat, 'book', ['also_services' => ['მანიკური'], 'service' => 'გელ-ლაქი', 'date' => '2026-12-15', 'time' => '13:00', 'name' => 'ნინი', 'phone' => '599040003']);

    expect(trapVisits($this->shop))->toHaveCount(2);
})->with(['არა, გელ-ლაქიც მინდა, ნინი 599040003', 'არა მარტო, კიდევ გელ-ლაქი, ნინი 599040003']);

it('asks which of the told times again after a bare yes, instead of searching for new ones', function () {
    trapSays($this->chat, false, 'დღეს მანიკური მინდა');
    trapActs($this->shop, $this->chat, 'find_times', ['date' => '2026-12-15']);
    trapSays($this->chat, true, 'სამშაბათს 15 დეკემბერს 10:00, 13:00 და 16:00 თავისუფალია. რომელი გაწყობთ?');
    trapSays($this->chat, false, 'კი, ლევანი 599050004');

    $answer = trapActs($this->shop, $this->chat, 'find_times', ['date' => '2026-12-15', 'name' => 'ლევანი', 'phone' => '599050004']);

    expect(trapVisits($this->shop))->toBe([])
        ->and($answer['feedback'])->toBeNull()
        ->and($answer['reply'])->toContain('10:00')->toContain('13:00')->toContain('16:00')->not->toContain('11:00');
});

function trapBooked(Shop $shop, ChatConversation $chat): void
{
    trapSays($chat, false, 'სამშაბათს 12:00-ზე მანიკური, ელენე 599050006');
    trapActs($shop, $chat, 'book', ['date' => '2026-12-15', 'time' => '12:00', 'name' => 'ელენე', 'phone' => '599050006']);
    trapSays($chat, true, 'ჩაგწერეთ 12:00-ზე.');
}

it('cancels only when they ask for it', function (string $message, bool $cancels) {
    trapBooked($this->shop, $this->chat);
    trapSays($this->chat, false, $message);

    trapActs($this->shop, $this->chat, 'cancel', ['visit' => 1, 'date' => '2026-12-15', 'time' => '12:00']);

    expect(trapVisits($this->shop))->toBe($cancels ? [] : ['15 12:00 ელენე']);
})->with([
    'a question about it' => ['თუ გავაუქმო, ჯარიმა იქნება?', false],
    'when it can be done' => ['როდემდე შემიძლია რომ გავაუქმო?', false],
    'do not cancel' => ['არ გააუქმოთ, მოვალ', false],
    'do not cancel, another word' => ['ნუ გააუქმებთ ჩემს ჩაწერას', false],
    'English' => ['please do not cancel my booking', false],
    'they cannot come' => ['ვეღარ მოვდივარ, გააუქმეთ', true],
    'a polite request' => ['შეგიძლიათ გამიუქმოთ?', true],
    'plain' => ['გააუქმეთ', true],
]);

it('never doubles a time that was taken between the offer and the yes', function () {
    trapSays($this->chat, false, 'სამშაბათს 16:00-ზე თავისუფალია მანიკურზე?');
    trapActs($this->shop, $this->chat, 'find_times', ['date' => '2026-12-15', 'time' => '16:00']);
    trapSays($this->chat, true, 'სამშაბათს 15 დეკემბერს 16:00-ზე თავისუფალია. ჩაგწეროთ? მომწერეთ სახელი და ნომერი.');
    $doctor = inShop($this->shop, fn () => Doctor::query()->first());
    clinicVisit($doctor, '2026-12-15 16:00', 60);
    trapSays($this->chat, false, 'კი, ელენე 599050006');

    $answer = trapActs($this->shop, $this->chat, 'book', ['date' => '2026-12-15', 'time' => '16:00', 'name' => 'ელენე', 'phone' => '599050006']);

    expect(trapVisits($this->shop))->toHaveCount(1)
        ->and(app(ClinicBooking::class)->claims($answer['reply']))->toBeFalse();
});

it('does not lose the visit when the new time was taken before the yes to moving', function () {
    trapBooked($this->shop, $this->chat);
    trapSays($this->chat, false, 'სხვა დროს მინდა გადატანა');
    trapActs($this->shop, $this->chat, 'find_times', ['visit' => 1, 'date' => '2026-12-15', 'time' => '16:00']);
    trapSays($this->chat, true, 'სამშაბათს 15 დეკემბერს 16:00-ზე თავისუფალია. გადავიტანოთ?');
    $doctor = inShop($this->shop, fn () => Doctor::query()->first());
    clinicVisit($doctor, '2026-12-15 16:00', 60, ['patient_name' => 'სხვა']);
    trapSays($this->chat, false, 'კი');

    trapActs($this->shop, $this->chat, 'move', ['visit' => 1]);

    expect(trapVisits($this->shop))->toBe(['15 12:00 ელენე', '15 16:00 სხვა']);
});

it('says one yes twice without a second visit', function () {
    trapSays($this->chat, false, 'სამშაბათს 16:00-ზე მანიკური, ელენე 599050006');
    $book = ['date' => '2026-12-15', 'time' => '16:00', 'name' => 'ელენე', 'phone' => '599050006'];
    trapActs($this->shop, $this->chat, 'book', $book);
    trapActs($this->shop, $this->chat, 'book', $book);
    trapSays($this->chat, true, 'ჩაგწერეთ სამშაბათს 15 დეკემბერს 16:00-ზე.');
    trapSays($this->chat, false, 'კი კი 16:00-ზე');
    trapActs($this->shop, $this->chat, 'book', $book);

    expect(trapVisits($this->shop))->toBe(['15 16:00 ელენე']);
});

it('changes nothing on a correction without the new name or number', function () {
    trapBooked($this->shop, $this->chat);
    trapSays($this->chat, false, 'ნომერი შემეშალა');

    $answer = trapActs($this->shop, $this->chat, 'correct', ['visit' => 1]);

    expect(trapVisits($this->shop))->toBe(['15 12:00 ელენე'])
        ->and($answer['reply'])->not->toContain('შევასწორე')
        ->and($answer['feedback'] !== null || str_contains($answer['reply'], 'ნომერ'))->toBeTrue();
});

it('books the day and time named after "yes, but another day"', function (string $last, string $expected) {
    trapSays($this->chat, false, 'სამშაბათს 14:00-ზე მანიკური შეიძლება?');
    trapActs($this->shop, $this->chat, 'find_times', ['date' => '2026-12-15', 'time' => '14:00']);
    trapSays($this->chat, true, 'სამშაბათს 15 დეკემბერს 14:00-ზე თავისუფალია ნიკა ბერიძესთან. ჩაგწეროთ?');
    trapSays($this->chat, false, 'კი, ოღონდ სხვა დღეს');
    trapSays($this->chat, true, 'კარგი, რომელ დღეს გსურთ მანიკური 14:00-ზე?');
    trapSays($this->chat, false, $last);

    trapActs($this->shop, $this->chat, 'book', ['doctor' => 'ნიკა ბერიძე', 'date' => '2026-12-16', 'time' => '14:00', 'name' => 'ნინი', 'phone' => '599060005']);

    expect(trapVisits($this->shop))->toBe($expected === '' ? [] : [$expected]);
})->with([
    'the day after tomorrow' => ['ზეგ 14:00, ნინი 599060005', '16 14:00 ნინი'],
    'a weekday' => ['ოთხშაბათს 14:00, ნინი 599060005', '16 14:00 ნინი'],
]);

it('reads an hour nobody works at in the morning as the evening', function (string $message, string $asked) {
    trapSays($this->chat, false, $message);

    $answer = trapActs($this->shop, $this->chat, 'find_times', ['date' => '2026-12-15', 'name' => 'გია', 'phone' => '599060010']);

    expect(trapVisits($this->shop))->toBe([])
        ->and($answer['feedback'])->toContain("2026-12-15 {$asked}")
        ->and($answer['reply'])->toStartWith("{$asked} საათზე ვერ ჩაგწერთ.");
})->with([
    'half past seven' => ['სამშაბათს 7:30-ზე იყოს, გია 599060010', '19:30'],
    'said to be the morning' => ['სამშაბათს დილის 7:30-ზე იყოს, გია 599060010', '07:30'],
    'in English' => ['Tuesday 7:30 am, Gia 599060010', '07:30'],
]);

it('books "3:30" in the afternoon and "10:00" in the morning', function (string $message, string $expected) {
    trapSays($this->chat, false, $message);

    trapActs($this->shop, $this->chat, 'find_times', ['date' => '2026-12-15', 'name' => 'გია', 'phone' => '599060010']);

    expect(trapVisits($this->shop))->toBe([$expected]);
})->with([
    ['სამშაბათს 3:30-ზე მანიკური, გია 599060010', '15 15:30 გია'],
    ['სამშაბათს 10:00-ზე მანიკური, გია 599060010', '15 10:00 გია'],
]);

it('knows English booking words from Georgian in Latin letters', function (string $text, bool $english) {
    expect(BuyerEnglish::isWrittenIn([['fromShop' => false, 'text' => $text]]))->toBe($english);
})->with([
    ['Oil change tomorrow at 11:00, Sam Fox, 599060011', true],
    ['Manicure Friday 12:00, Ann 599050006', true],
    ['Haircut at 3pm, Tom', true],
    ['xval 12:00ze manikuri, eka 599060012', false],
    ['tomorrow 5ze manikuri', false],
    ['12:00 is fine, book it', true],
    ['at saatze manikuri', false],
    ['manicure zeg 12:00', false],
]);
