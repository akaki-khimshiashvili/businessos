<?php

use App\Services\Assistant\HealthQuestion;

it('recognises a question that asks for health advice', function (string $text) {
    expect(HealthQuestion::asksForAdvice($text))->toBeTrue();
})->with([
    'ka back pain' => 'მასაჟი მინდა ზურგი მტკივა რომელია ზურგისთვის უკეთესი?',
    'ka allergy' => 'ალერგია მაქვს ამ პროცედურის გაკეთება შეიძლება?',
    'latin ka' => 'ortsuli var romeli masaji sheidzleba',
    'ru' => 'у меня аллергия, какой массаж лучше?',
    'ka ill' => 'ავად ვარ, შეიძლება მოსვლა?',
    'en' => 'I have a back injury, which massage is safe?',
]);

it('lets a plain booking that mentions a complaint through', function (string $text) {
    expect(HealthQuestion::asksForAdvice($text))->toBeFalse();
})->with([
    'ka booking' => 'ზურგი მტკივა მასაჟი მინდა ხვალ 15:00-ზე',
    'ka price' => 'რა ღირს მასაჟი?',
    'en booking' => 'I want a massage tomorrow at 3pm',
    'excuse me' => 'უკაცრავად, შეიძლება 16:00-ზე გადავიტანოთ?',
    'excuse me in Latin letters' => 'ukacravad, romeli saati gaqvt?',
    'a paint job' => 'Which paint is better for nails?',
    'a bigger one in Russian' => 'Можно большой маникюр?',
    'ka haircut' => 'გამარჯობა თმის შეჭრა მინდა',
]);
