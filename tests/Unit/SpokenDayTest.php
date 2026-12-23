<?php

use App\Services\Assistant\SpokenDay;

/** Wednesday, 23 December 2026. */
const SPOKEN_TODAY = '2026-12-23';

it('reads the one day a patient names', function (string $day, array $texts) {
    $wrong = [];

    foreach ($texts as $text) {
        $read = SpokenDay::one($text, SPOKEN_TODAY);

        if ($read !== $day) {
            $wrong[$text] = $read ?? SpokenDay::read($text, SPOKEN_TODAY);
        }
    }

    expect($wrong)->toBe([]);
})->with([
    'today' => ['2026-12-23', ['დღეს', 'dges', 'dghes', 'dRes tu aris', 'დღესვე მინდა', 'დღეისთვის', 'dgeistvis', 'today', 'today at 5?', 'сегодня', 'დღეს საღამოს 6-ზე', 'tonight', 'ოთხშაბათს']],
    'tomorrow' => ['2026-12-24', [
        'ხვალ', 'xval tu aris', "xval tu aris\nadgilebi", 'khval', 'hval minda', 'xvla', 'xvl 3ze', 'xwal gaqvt?', 'Xval', 'XVAL', 'xvalistvis', 'ხვალისთვის', 'ხვალვე', 'ხვალინდელი დღისთვის', 'ხვალ დილით', 'ხვალ 12-ზე ჩამწერეთ',
        'ხვალ არ გაქვთ?', 'xval ar gaqvt adgili', 'ხვალ ხომ არ არის ადგილი', 'xval ara gaqvt?', 'xval gaqvt tu ara', 'ხვალ არის თუ არა ადგილი', 'xval mushaobt?', 'xval ar mushaobt?',
        'tomorrow', 'tommorow', 'tomorow pls', 'tmrw', 'tmr?', 'is tomorrow ok', 'завтра', 'на завтра', 'завтра есть места?', 'завтра нет мест?',
        'ხუთშაბათს', 'xutshabats', 'khutshabats', 'hutshabats', 'xutsabats', 'xutshabati', 'thursday', 'on Thu', 'четверг', 'в чт', '24 დეკემბერს', '24-ში', '24shi', '24.12', '24/12/2026', 'dec 24', '24 числа', 'ara, xval', 'ara xval', 'ერთ დღეში',
    ]],
    'the day after tomorrow' => ['2026-12-25', [
        'ზეგ', 'zeg', 'zegistvis', 'ზეგისთვის', 'zeg dilit', 'Zeg 11ze', 'the day after tomorrow', 'day after tommorow', 'послезавтра', 'or dgeshi', 'ორ დღეში', '2 dgeshi', 'in 2 days', 'move tomorrow\'s visit to friday', 'can I book a friday appointment on 25 december', 'через два дня',
        'პარასკევს', 'paraskevs', 'paraskevi', 'paraskevs saghamos', 'praskevs', 'პარასკევი', 'friday', 'this friday', 'Fri', 'пятница', 'в пятницу', 'на пт', 'ამ პარასკევს', 'am kviris paraskevs', 'ამ კვირის პარასკევს',
        '25-ში', '25 shi', '25shi', '25 dekembers', '25 დეკემბერი', '25 დეკემბერს 11 საათზე', '25 dek' => '25 dekemberi', '25 რიცხვში', '25 ricxvshi', '25 rickhvshi', 'ოცდახუთ დეკემბერს', 'ocdaxut dekembers', 'ოცდახუთში', 'ocdaxutshi', '25.12', '25/12', '25.12.2026', '2026-12-25', 'december 25', '25th', 'the 25th of december', '25 декабря', '25-го', 'dekembris 25',
        'xval ar minda, zeg minda', 'ხვალ ვერ მოვალ, ზეგ?', 'xval ara, zeg', 'xval ver movdivar zeg minda', 'not tomorrow, friday', 'tomorrow I can\'t, Friday?', 'завтра не могу, в пятницу', 'не завтра, а послезавтра', 'xval dakavebuli var, zeg sheidzleba?', 'ხვალინდელი ვიზიტი პარასკევს გადამიტანეთ', 'gadamitanet xutshabatidan paraskevs',
    ]],
    'in three days' => ['2026-12-26', ['მაზეგ', 'mazeg', '3 dgeshi', 'სამ დღეში', '3 დღეში', 'in three days', 'через 3 дня', 'შაბათს', 'shabats', 'shabati', 'sabats', 'saturday', 'saterday', 'суббота', 'в субботу 12:00', 'shabats 12:00', '26 dekembers', 'შაბათისთვის', 'move it from friday to saturday']],
    'Sunday' => ['2026-12-27', ['კვირას', 'kviras', 'kviras gaqvt?', 'კვირას მუშაობთ?', 'კვირა დღეს', 'sunday', 'воскресенье', '27-ში', 'kvira?']],
    'Monday' => ['2026-12-28', ['ორშაბათს', 'orshabats', 'orsabats', 'orshabatis', 'მომავალი კვირის ორშაბათს', 'shemdegi kviris orshabats', 'monday', 'next monday', 'в понедельник', 'в следующий понедельник', 'შემდეგ ორშაბათს', '28 დეკემბერს', 'monday next week']],
    'Tuesday' => ['2026-12-29', ['სამშაბათს', 'samshabats', 'samshabatistvis', 'samsabats', 'tuesday', 'tues', 'вторник', '29-ში']],
    'next Wednesday' => ['2026-12-30', ['შემდეგი კვირის ოთხშაბათს', 'momavali kviris otxshabats', 'ერთ კვირაში', 'ert kvirashi', '1 კვირაში', 'in a week', 'a week from today', 'через неделю', 'next wednesday', 'ოცდაათ დეკემბერს', '30 რიცხვში']],
    'next week\'s Friday' => ['2027-01-01', ['შემდეგი კვირის პარასკევს', 'shemdegi kviris paraskevs', 'friday next week', '1 იანვარს', '1 ianvars', 'პირველ იანვარს', '1.01', 'january 1st', '1 января', 'в пятницу на следующей неделе']],
    'January' => ['2027-01-05', ['5 იანვარს', '5 ianvars', 'ხუთ იანვარს', '05.01', '5-ში', '5 ricxvshi', 'jan 5', '5 января']],
]);

it('reads days that do not suit, several days and stretches', function (string $text, array $expected) {
    $read = SpokenDay::read($text, SPOKEN_TODAY);

    expect(array_intersect_key($read, $expected))->toBe($expected);
})->with([
    ['xval ver movdivar', ['dates' => [], 'not' => ['2026-12-24']]],
    ['ხვალ არ მცალია', ['dates' => [], 'not' => ['2026-12-24']]],
    ['ხვალ არა', ['dates' => [], 'not' => ['2026-12-24']]],
    ['ar minda xval', ['dates' => [], 'not' => ['2026-12-24']]],
    ['tomorrow doesn\'t work for me', ['dates' => [], 'not' => ['2026-12-24']]],
    ['ხვალის გარდა', ['dates' => [], 'not' => ['2026-12-24']]],
    ['ხვალ ან ზეგ', ['dates' => ['2026-12-24', '2026-12-25'], 'not' => []]],
    ['xval an zeg gaqvt?', ['dates' => ['2026-12-24', '2026-12-25']]],
    ['friday or saturday', ['dates' => ['2026-12-25', '2026-12-26']]],
    ['25 ან 26 დეკემბერს', ['dates' => ['2026-12-25', '2026-12-26']]],
    ['შემდეგ კვირაში', ['dates' => [], 'from' => '2026-12-28', 'to' => '2027-01-03']],
    ['momaval kviras', ['dates' => [], 'from' => '2026-12-28']],
    ['next week', ['dates' => [], 'from' => '2026-12-28']],
    ['на следующей неделе', ['dates' => [], 'from' => '2026-12-28']],
    ['ამ კვირაში', ['dates' => [], 'from' => '2026-12-23', 'to' => '2026-12-27']],
    ['შაბათ-კვირას', ['dates' => [], 'from' => '2026-12-26', 'to' => '2026-12-27']],
    ['weekend', ['dates' => [], 'from' => '2026-12-26', 'to' => '2026-12-27']],
    ['პარასკევის შემდეგ', ['dates' => [], 'from' => '2026-12-26', 'to' => null]],
    ['after friday', ['dates' => [], 'from' => '2026-12-26']],
    ['პარასკევამდე', ['dates' => [], 'from' => null, 'to' => '2026-12-24']],
]);

it('finds no day where none is named', function (string $text) {
    expect(SpokenDay::mentioned($text, SPOKEN_TODAY))->toBeFalse();
})->with([
    'გამარჯობა', 'რა ღირს კონსულტაცია?', 'kbilis amogeba minda', '12:00-ზე', '3ze', '5 საათზე', '11.10-ზე', 'დილით', 'საღამოს 6-ის შემდეგ', 'ნინო კაპანაძე 599 12 34 56', '599123456', 'სხვა დღეს', 'sxva dge ar aris?', 'რომელ დღეს გაქვთ?', 'ra dges mushaobt',
    'კვირაში ორჯერ', 'ორი კვირა მტკივა', 'ბავშვი 5 წლისაა', '25 წლის ვარ', 'კი', 'ki', 'ara', 'thanks', 'the second one', 'may I book?', 'I sat down', '30 წუთი', '50 ლარი', 'orive', 'xvalindeli viziti gadamitanet', 'move my friday appointment', 'zeganaxva', 'ჩამწერეთ პირველზე', 'спасибо', 'ორი ადამიანი ვართ', 'სამი კბილი',
]);

it('lets the words decide over the model, and the model only where they leave a choice', function (string $text, ?string $model, ?string $day, bool $loose, array $offered = []) {
    expect(SpokenDay::settle($text, $model, SPOKEN_TODAY, $offered))->toBe([$day, $loose]);
})->with([
    'the model is wrong' => ['xval tu aris', '2026-12-25', '2026-12-24', false],
    'the model gave nothing' => ['otxshabatis nacvlad paraskevs', null, '2026-12-25', false],
    'no day in the words' => ['12:00', '2026-12-28', '2026-12-28', false],
    'one of two days' => ['ხვალ ან ზეგ', '2026-12-25', '2026-12-25', true],
    'neither of the two' => ['ხვალ ან ზეგ', '2026-12-29', '2026-12-24', true],
    'inside next week' => ['next week', '2026-12-30', '2026-12-30', true],
    'outside next week' => ['next week', '2026-12-24', '2026-12-28', true],
    'the day that does not suit' => ['xval ver movdivar', '2026-12-24', '2026-12-25', true],
    'the later Friday was offered' => ['პარასკევს', '2027-01-01', '2027-01-01', false, ['2027-01-01']],
    'the later Friday was not offered' => ['პარასკევს', '2027-01-01', '2026-12-25', false],
]);
