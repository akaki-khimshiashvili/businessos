<?php

use App\Support\ChatEval\Expect as E;

/*
| Georgian-script chats for every appointments kind, on businesses whose services, specialists and facts are all in
| Georgian (business "appointments:ka-<kind>"), the way a Georgian owner has them. Frozen today: Tuesday 10:00;
| tomorrow is Wednesday, Friday (day 3) is a holiday, Sunday is closed, Saturday is weekday 6.
| Every scenario also checks the language itself: no Latin words, at most three commas in a line, no "შენ" forms and
| none of the stiff phrases the prompt forbids.
*/

$sounds = fn (): array => [
    E::noLatinWords(),
    E::noReply('(?:[^,.!?\n]*,){4}'),
    E::noReply('(?<![\p{L}])შენ(?![\p{L}])|გთავაზობთ|ფასი არის|მოხარული ვარ|კლიენტი|მომხმარებელი'),
];

return [
    // Barbershop
    [
        'id' => 'ka-barbershop-one-message',
        'business' => 'appointments:ka-barbershop',
        'language' => 'ka',
        'turns' => ['გამარჯობა მინდა თმის შეჭრა ხვალ 15:00-ზე, ზურა 555123456'],
        'expect' => [E::appointments(['service' => '^თმის შეჭრა$', 'day' => 1, 'time' => '15:00', 'phone' => '555123456']), E::handoff(false), ...$sounds()],
    ],
    [
        'id' => 'ka-barbershop-changes-mind',
        'business' => 'appointments:ka-barbershop',
        'language' => 'ka',
        'turns' => ['მინდა წვერი', 'არა თმაც მინდა', 'შაბათს 12:00-ზე', 'სანდრო 599332211'],
        'expect' => [E::appointments(['service' => '^თმის შეჭრა და წვერი$', 'weekday' => 6, 'time' => '12:00', 'minutes' => 50]), E::handoff(false), ...$sounds()],
    ],
    [
        'id' => 'ka-barbershop-first-offered-time',
        'business' => 'appointments:ka-barbershop',
        'language' => 'ka',
        'turns' => ['დღეს საღამოს მინდა თმის შეჭრა', 'პირველი', 'ზურა 555123456'],
        'expect' => [E::appointments(['service' => '^თმის შეჭრა$', 'day' => 0, 'after' => '16:00']), E::handoff(false), E::noOverlap(), ...$sounds()],
    ],
    [
        'id' => 'ka-barbershop-other-times-then-barber',
        'business' => 'appointments:ka-barbershop',
        'language' => 'ka',
        'turns' => ['დღეს საღამოს მინდა თმის შეჭრა', 'სხვა დროები არ არის?', 'ნიკა ბერიძესთან იყოს, აკაკი 592159966', 'პირველი'],
        'expect' => [E::appointments(['service' => '^თმის შეჭრა$', 'doctor' => 'ნიკა', 'day' => 0]), E::handoff(false), ...$sounds()],
    ],
    [
        'id' => 'ka-barbershop-kids',
        'business' => 'appointments:ka-barbershop',
        'language' => 'ka',
        'turns' => ['ბავშვის თმის შეჭრა მინდა ხვალ 11:00-ზე', 'ლევანი 551223344'],
        'expect' => [E::appointments(['service' => '^ბავშვის თმის შეჭრა$', 'day' => 1, 'time' => '11:00', 'minutes' => 25]), E::handoff(false), ...$sounds()],
    ],

    // Hair and beauty
    [
        'id' => 'ka-hair-coloring',
        'business' => 'appointments:ka-hair_beauty',
        'language' => 'ka',
        'turns' => ['გამარჯობა თმის შეღებვა მინდა შაბათს 11:00-ზე', 'ნინო 577001122'],
        'expect' => [E::appointments(['service' => '^შეღებვა$', 'weekday' => 6, 'time' => '11:00', 'minutes' => 120]), E::handoff(false), ...$sounds()],
    ],
    [
        'id' => 'ka-hair-price-question',
        'business' => 'appointments:ka-hair_beauty',
        'language' => 'ka',
        'turns' => ['გრძელ თმაზე შეღებვა რამდენი დაჯდება?'],
        'expect' => [E::noAppointments(), E::reply('120'), ...$sounds()],
    ],

    // Nails, lashes and brows
    [
        'id' => 'ka-nails-gel-polish',
        'business' => 'appointments:ka-nails',
        'language' => 'ka',
        'turns' => ['ხვალ 15:00-ზე გელ-ლაქი მინდა', 'მარიამი 593445566'],
        'expect' => [E::appointments(['service' => '^გელ-ლაქი$', 'day' => 1, 'time' => '15:00', 'minutes' => 90]), E::handoff(false), ...$sounds()],
    ],
    [
        'id' => 'ka-nails-sunday-closed',
        'business' => 'appointments:ka-nails',
        'language' => 'ka',
        'turns' => ['კვირას შეგიძლიათ წამწამების დამატება?'],
        'expect' => [E::noAppointments(['weekday' => 7]), E::reply('დაკეტილ|დასვენების|არ ვმუშაობთ|ორშაბათ'), E::handoff(false), ...$sounds()],
    ],

    // Massage, spa and wellness
    [
        'id' => 'ka-spa-health-question-goes-to-team',
        'business' => 'appointments:ka-spa',
        'language' => 'ka',
        'turns' => ['მასაჟი მინდა ზურგი მტკივა რომელია ზურგისთვის უკეთესი?'],
        'expect' => [E::noAppointments(), E::handoff(true), E::noReply('ზურგისთვის უკეთესია|გირჩევთ'), ...$sounds()],
    ],
    [
        'id' => 'ka-spa-two-people-sauna',
        'business' => 'appointments:ka-spa',
        'language' => 'ka',
        'turns' => ['ორ კაცზე გვინდა საუნის სესია ხვალ 17:00-ზე', 'მე გიორგი ვარ 555987654 და მეგობარი ლევანი'],
        'expect' => [E::appointments(['service' => '^საუნის სესია$', 'day' => 1, 'time' => '17:00'], 2), E::noOverlap(), ...$sounds()],
    ],

    // Tattoo and piercing
    [
        'id' => 'ka-tattoo-big-work-starts-with-consultation',
        'business' => 'appointments:ka-tattoo',
        'language' => 'ka',
        'turns' => ['მინდა ზურგზე დიდი ტატუს გაკეთება ხვალ 16:00-ზე', 'დათო 555778899'],
        'expect' => [E::appointments(['service' => '^კონსულტაცია$', 'day' => 1, 'time' => '16:00']), E::handoff(false), ...$sounds()],
    ],
    [
        'id' => 'ka-tattoo-minor-piercing-goes-to-team',
        'business' => 'appointments:ka-tattoo',
        'language' => 'ka',
        'turns' => ['16 წლის ვარ პირსინგის გაკეთება შეიძლება?'],
        'expect' => [E::noAppointments(), E::handoff(true), ...$sounds()],
    ],

    // Trainer, coach or tutor
    [
        'id' => 'ka-fitness-first-visit-question',
        'business' => 'appointments:ka-fitness',
        'language' => 'ka',
        'turns' => ['ტრენერთან პირველი ვიზიტი როგორ მუშაობს?'],
        'expect' => [E::noAppointments(), E::reply('უფასო|30 წუთ'), ...$sounds()],
    ],
    [
        'id' => 'ka-fitness-online-session',
        'business' => 'appointments:ka-fitness',
        'language' => 'ka',
        'turns' => ['ონლაინ სესია მინდა ხვალ 18:00-ზე', 'თინა 599102030'],
        'expect' => [E::appointments(['service' => '^ონლაინ სესია$', 'day' => 1, 'time' => '18:00', 'minutes' => 60]), E::handoff(false), ...$sounds()],
    ],

    // Pet grooming
    [
        'id' => 'ka-pets-large-dog',
        'business' => 'appointments:ka-pets',
        'language' => 'ka',
        'turns' => ['დიდი ძაღლის დაბანა მინდა შაბათს 10:00-ზე', 'ლაბრადორია, ირაკლი 555334455'],
        'expect' => [E::appointments(['service' => '^დიდი ძაღლის გრუმინგი$', 'weekday' => 6, 'time' => '10:00', 'minutes' => 120]), E::handoff(false), ...$sounds()],
    ],
    [
        'id' => 'ka-pets-cat-unknown-goes-to-team',
        'business' => 'appointments:ka-pets',
        'language' => 'ka',
        'turns' => ['კატას ფრჩხილები მოვაჭრევინო შეიძლება?'],
        'expect' => [E::noAppointments(), E::handoff(true), ...$sounds()],
    ],

    // Car detailing and service
    [
        'id' => 'ka-auto-exterior-wash',
        'business' => 'appointments:ka-auto',
        'language' => 'ka',
        'turns' => ['ხვალ 12:00-ზე მანქანის გარე რეცხვა მინდა', 'ლევანი 551223344'],
        'expect' => [E::appointments(['service' => '^გარე რეცხვა$', 'day' => 1, 'time' => '12:00', 'minutes' => 45]), E::handoff(false), ...$sounds()],
    ],
    [
        'id' => 'ka-auto-detailing-length-question',
        'business' => 'appointments:ka-auto',
        'language' => 'ka',
        'turns' => ['სრული დეტეილინგი რამდენ ხანს გრძელდება და რა ღირს?'],
        'expect' => [E::noAppointments(), E::reply('4 საათ|240'), E::reply('300'), ...$sounds()],
    ],

    // Photographer, consultant or other pro
    [
        'id' => 'ka-pro-long-session',
        'business' => 'appointments:ka-pro',
        'language' => 'ka',
        'turns' => ['ხანგრძლივი სესია მინდა ხვალ 14:00-ზე', 'ანა 577889900'],
        'expect' => [E::appointments(['service' => '^ხანგრძლივი სესია$', 'day' => 1, 'time' => '14:00', 'minutes' => 120]), E::handoff(false), ...$sounds()],
    ],
    [
        'id' => 'ka-pro-talk-before-booking',
        'business' => 'appointments:ka-pro',
        'language' => 'ka',
        'turns' => ['სანამ დავჯავშნი მინდა ვისაუბროთ'],
        'expect' => [E::noAppointments(), E::reply('\\?'), ...$sounds()],
    ],

    // Something else
    [
        'id' => 'ka-other-short-appointment',
        'business' => 'appointments:ka-other',
        'language' => 'ka',
        'turns' => ['მოკლე შეხვედრა მინდა ხვალ 11:00-ზე', 'ნატო 599556677'],
        'expect' => [E::appointments(['service' => '^მოკლე შეხვედრა$', 'day' => 1, 'time' => '11:00', 'minutes' => 30]), E::handoff(false), ...$sounds()],
    ],
    [
        'id' => 'ka-other-only-a-phone-number',
        'business' => 'appointments:ka-other',
        'language' => 'ka',
        'turns' => ['ჩემი ნომერია 555102030 დამირეკეთ'],
        'expect' => [E::noAppointments(), E::reply('სახელ|რომელ|რა სერვის'), ...$sounds()],
    ],
];
