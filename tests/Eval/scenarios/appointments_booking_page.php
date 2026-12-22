<?php

use App\Support\ChatEval\Expect as E;

/*
| The assistant offers the business's own booking page as another way to book, once, without sending the client away.
| Frozen today: Tuesday 10:00.
*/

return [
    [
        'id' => 'page-offered-when-booking-starts',
        'business' => 'appointments:ka-barbershop',
        'language' => 'ka',
        'turns' => ['გამარჯობა მინდა თმის შეჭრა ხვალ'],
        'expect' => [E::reply('/book/'), E::handoff(false)],
    ],
    [
        'id' => 'page-offered-once-and-booking-still-done',
        'business' => 'appointments:ka-nails',
        'language' => 'ka',
        'turns' => ['მინდა მანიკური შაბათს 12:00-ზე', 'მარიამი 555123456'],
        'expect' => [E::appointments(['weekday' => 6, 'time' => '12:00', 'phone' => '555123456']), E::reply('/book/', 0), E::noReply('/book/', 1), E::handoff(false)],
    ],
    [
        'id' => 'page-asked-how-to-book-online-english',
        'business' => 'appointments:ka-spa',
        'language' => 'en',
        'turns' => ['Can I book online myself?'],
        'expect' => [E::reply('/book/'), E::handoff(false)],
    ],
    [
        'id' => 'page-not-offered-for-a-price-question',
        'business' => 'appointments:ka-barbershop',
        'language' => 'ka',
        'turns' => ['რა ღირს წვერი?'],
        'expect' => [E::reply('ლარი'), E::noReply('/book/')],
    ],
];
