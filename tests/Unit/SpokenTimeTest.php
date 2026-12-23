<?php

use App\Services\Assistant\SpokenTime;

it('reads the day from today, tomorrow and the words after it', function (string $text, ?int $days) {
    expect(SpokenTime::daysAhead($text))->toBe($days);
})->with([
    'the day after tomorrow' => ['ზეგ დილის 11ზე წვერი მინდა', 2],
    'in Latin letters' => ['zeg 12ze minda', 2],
    'in English' => ['the day after tomorrow at 4', 2],
    'three days ahead' => ['მაზეგ მოვალ', 3],
    'tomorrow' => ['ხვალ 5ზე', 1],
    'a polite question' => ['ზეგ ხომ არ გაქვთ დრო?', 2],
    'two different days' => ['ხვალ ან ზეგ', null],
    'a day that does not suit' => ['ზეგ ვერ მოვალ', null],
    'part of another word' => ['ზეგავლენა აქვს?', null],
    'a weekday' => ['ხუთშაბათს', null],
]);

it('reads a Georgian half hour as half past the hour before', function (string $text, ?string $read, ?string $start) {
    expect(SpokenTime::halfHourStart($text, $read))->toBe($start);
})->with([
    'half of the fifth' => ['ხვალ ხუთის ნახევარზე', '17:30', '16:30'],
    'with no time from the model' => ['ხუთის ნახევარზე', null, '16:30'],
    'half of the first' => ['პირველის ნახევარზე', '13:30', '12:30'],
    'half of the twelfth' => ['თორმეტის ნახევარზე', '12:30', '11:30'],
    'in the morning' => ['დილის ათის ნახევარზე', '10:30', '09:30'],
    'with a digit' => ['5-ის ნახევარზე', '17:30', '16:30'],
    'in Latin letters' => ['xval otxis naxevarze', '16:30', '15:30'],
    'already right' => ['ხუთის ნახევარზე', '16:30', '16:30'],
    'five and a half is not a half of the fifth' => ['ხუთსა და ნახევარზე', '17:30', null],
    'half an hour' => ['ნახევარი საათი', null, null],
    'a time that does not suit' => ['ხუთის ნახევარზე ვერ მოვალ', '18:00', null],
]);

it('reads the one clock time written in digits', function (string $text, ?string $time) {
    expect(SpokenTime::clockTime($text))->toBe($time);
})->with([
    ['hi makeup minda saturday 13:00', '13:00'],
    ['ხვალ 9:30-ზე', '09:30'],
    ['xvl 3ze tmis shechra minda', '15:00'],
    ['ხვალ 11-ზე', '11:00'],
    ['5 საათზე', '17:00'],
    ['15-16 თებერვალი', null],
    ['3-ზე ან 4-ზე', null],
    ['5-ზე მეტი ადამიანი ვართ', null],
    ['პეკინის 5-ზე ხართ?', null],
    ['20% ფასდაკლება 2-ზე მეტი სერვისისთვის', null],
    ['13:00-ის შემდეგ', null],
    ['13:00-მდე', null],
    ['after 13:00', null],
    ['11:00 ან 12:00', null],
    ['13:00-ზე არ მაწყობს', null],
    ['ხვალ დილით', null],
]);

it('knows a request for one more visit from a change or a question', function (string $text, bool $more) {
    expect(SpokenTime::asksForOneMore($text))->toBe($more);
})->with([
    ['შაბათს 12:00-ზეც მინდა მაკიაჟი', true],
    ['კიდევ ერთი ვიზიტი მინდა შაბათს 12:00-ზე', true],
    ['I also want a haircut on Saturday at 12:00', true],
    ['შაბათს 12:00-ზე მინდა', false],
    ['შაბათს 12:00-ზეც შეიძლება?', false],
    ['რაც შეიძლება მალე მინდა', false],
]);
