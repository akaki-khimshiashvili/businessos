<?php

use App\Services\Assistant\RuleBasedChatAssistant;

it('hands over when the buyer asks for a person', function (string $message) {
    expect(RuleBasedChatAssistant::asksForPerson($message))->toBeTrue();
})->with([
    'ოპერატორი',
    'ოპერატორი მინდა',
    'ოპერატორთან დამაკავშირეთ',
    'ოპერატორთან მინდა დალაპარაკება',
    'მინდა ოპერატორთან საუბარი',
    'ადამიანს შეიძლება ველაპარაკო?',
    'ცოცხალი ადამიანი მიპასუხეთ',
    'ადამიანი?',
    'მენეჯერთან დამაკავშირეთ',
    'კონსულტანტთან მინდა საუბარი',
    'თანამშრომელს დამალაპარაკეთ',
    'operatori minda',
    'adamiantan minda saubari',
    'operator',
    'Operator please',
    'can I talk to a human?',
    'I want to speak to a manager',
    'connect me to an agent',
    'talk to someone',
    'შეიძლება ვინმეს დაველაპარაკო?',
    'ვინმესთან საუბარი შეიძლება?',
    'vinmes davelaparako?',
    'позовите оператора',
    'хочу поговорить с человеком',
]);

it('leaves a question that only mentions people to the assistant', function (string $message) {
    expect(RuleBasedChatAssistant::asksForPerson($message))->toBeFalse();
})->with([
    'რამდენი თანამშრომელი შემიძლია დავამატო?',
    'თანამშრომელი მინდა დავამატო',
    'ჩემს მენეჯერს შეეძლება ჩატების ნახვა?',
    'AI ადამიანივით წერს?',
    'AI ადამიანივით ლაპარაკობს?',
    'ბოტი ხარ თუ ადამიანი?',
    'კონსულტანტი აღარ დამჭირდება?',
    'რამდენ ადამიანზეა პაკეტი?',
    'ramdeni adamiani sheidzleba daamato?',
    'is this an AI agent for Instagram?',
    'how many managers can I add?',
    'сколько стоит менеджер чатов?',
    'რა ღირს?',
]);
