<?php

use App\Services\Assistant\GeorgianEditor;

it('puts stiff Georgian about times the way people say it', function (string $draft, string $polished) {
    expect(GeorgianEditor::polish($draft))->toBe($polished);
})->with([
    'offering times' => ['სხვა დროებიდან გთავაზობთ 17:30-ს და 18:30-ს, ნიკასთან.', 'სხვა დროებიდან გვაქვს 17:30 და 18:30, ნიკასთან.'],
    'a comma before the time' => ['ხვალ, ოთხშაბათს 10 თებერვალს, 14:00-ზე თავისუფალია.', 'ხვალ, ოთხშაბათს 10 თებერვალს 14:00-ზე თავისუფალია.'],
    'a list of times stays' => ['10 თებერვალს 11:00, 12:00 და 14:00 გვაქვს.', '10 თებერვალს 11:00, 12:00 და 14:00 გვაქვს.'],
]);
