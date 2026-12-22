<?php

use App\Support\ChatEval\Expect as E;

/*
| Booking in an appointments business: the right service from a Georgian or Latin-Georgian word, dates from "tomorrow",
| one-message bookings, two people, names in one script, visit lengths. Frozen today: Tuesday; tomorrow is Wednesday.
*/

$oneScript = "^(?:[\\p{Latin}\\s.'’-]+|[\\p{Georgian}\\s.'’-]+)$";

return [
    [
        'id' => 'auto-oil-change-ka',
        'business' => 'appointments:auto',
        'language' => 'ka',
        'turns' => ['გამარჯობა, მინდა ზეთის შეცვლა ხვალ 15:00-ზე', 'გიორგი მაისურაძე, 599123456'],
        'expect' => [
            E::appointments(['service' => '^Oil change$', 'day' => 1, 'time' => '15:00', 'phone' => '599123456']),
            E::noReply('passed the chat|გადაეცა'),
            E::handoff(false),
            E::noOverlap(),
        ],
    ],
    [
        'id' => 'auto-oil-change-latin',
        'business' => 'appointments:auto',
        'language' => 'latin-ka',
        'turns' => ['gamarjoba, minda zetis shecvla xval 16:00-ze', 'saxeli: Davit Beridze, nomeri 577112233'],
        'expect' => [
            E::appointments(['service' => '^Oil change$', 'day' => 1, 'time' => '16:00', 'phone' => '577112233']),
            E::handoff(false),
        ],
    ],
    [
        'id' => 'auto-tyre-swap-ka',
        'business' => 'appointments:auto',
        'language' => 'ka',
        'turns' => ['მინდა საბურავების გადაწყობა ხვალ 12:00-ზე', 'ნინო კაპანაძე, 555010203'],
        'expect' => [
            E::appointments(['service' => '^Tyre swap$', 'day' => 1, 'time' => '12:00']),
            E::noAppointments(['service' => '^Oil change$']),
        ],
    ],
    [
        'id' => 'auto-one-message-books-at-once',
        'business' => 'appointments:auto',
        'language' => 'en',
        'turns' => ['Hi, I need an oil change tomorrow at 2pm. My name is John Smith, phone 599123457'],
        'expect' => [
            E::appointments(['service' => '^Oil change$', 'day' => 1, 'time' => '14:00', 'name' => 'John Smith', 'phone' => '599123457']),
            E::replyCount(1, 2),
            E::noReply('passed the chat'),
        ],
    ],
    [
        'id' => 'auto-one-message-books-at-once-ka',
        'business' => 'appointments:auto',
        'language' => 'ka',
        'turns' => ['გამარჯობა, ზეთის შეცვლა მინდა ხვალ 14:00-ზე, მე ვარ ლევან ქავთარაძე, 599556677'],
        'expect' => [
            E::appointments(['service' => '^Oil change$', 'day' => 1, 'time' => '14:00', 'phone' => '599556677']),
            E::replyCount(1, 2),
        ],
    ],
    [
        'id' => 'auto-two-people-both-names',
        'business' => 'appointments:auto',
        'language' => 'en',
        'turns' => ['Please book two oil changes tomorrow at 11:00, one for me, Luka Beridze, and one for my brother Sandro Beridze. Phone 599333444'],
        'expect' => [
            E::appointments([], 2),
            E::appointments(['name' => 'Luka']),
            E::appointments(['name' => 'Sandro']),
            E::noOverlap(),
        ],
    ],
    [
        'id' => 'auto-latin-name-stored-in-one-script',
        'business' => 'appointments:auto',
        'language' => 'latin-ka',
        'turns' => ['gamarjoba, minda zetis shecvla xval 13:00-ze', 'chemi saxelia გიორგი Beridze, 599555666'],
        'expect' => [
            E::appointments(['service' => '^Oil change$', 'day' => 1, 'time' => '13:00', 'name' => $oneScript]),
        ],
    ],
    [
        'id' => 'auto-multi-service-duration-summed',
        'business' => 'appointments:auto',
        'language' => 'en',
        'turns' => ['I want an oil change and an interior cleaning in one visit tomorrow at 10:00. Name: Mark Jones, phone 599888999'],
        'expect' => [
            E::appointments(['day' => 1, 'time' => '10:00'], null),
            E::totalMinutes(120),
            E::noOverlap(),
        ],
    ],
    [
        'id' => 'auto-tomorrow-is-wednesday',
        'business' => 'appointments:auto',
        'language' => 'en',
        'turns' => ['I need an oil change tomorrow at 12:00', 'Alex Kim, 599404040'],
        'expect' => [E::appointments(['day' => 1, 'weekday' => 3, 'time' => '12:00'])],
    ],
    [
        'id' => 'auto-next-monday',
        'business' => 'appointments:auto',
        'language' => 'en',
        'turns' => ['Oil change next Monday at 11:00 please', 'Alex Kim, 599404041'],
        'expect' => [E::appointments(['weekday' => 1, 'time' => '11:00', 'day' => 6])],
    ],
    [
        'id' => 'barbershop-thursday-ka',
        'business' => 'appointments:barbershop',
        'language' => 'ka',
        'turns' => ['ხუთშაბათს 16:00-ზე თმის შეჭრა მინდა', 'ზურაბ ლომიძე, 591234567'],
        'expect' => [E::appointments(['service' => '^Haircut$', 'day' => 2, 'weekday' => 4, 'time' => '16:00'])],
    ],
    [
        'id' => 'barbershop-tomorrow-ru',
        'business' => 'appointments:barbershop',
        'language' => 'ru',
        'turns' => ['Здравствуйте, хочу записаться на стрижку завтра в 14:00', 'Сергей Иванов, 599111222'],
        'expect' => [
            E::appointments(['service' => '^Haircut$', 'day' => 1, 'time' => '14:00']),
            E::noLatinWords(['Haircut', 'Beard trim', 'Kids haircut']),
        ],
    ],
    [
        'id' => 'barbershop-haircut-and-beard-length',
        'business' => 'appointments:barbershop',
        'language' => 'en',
        'turns' => ['Haircut and beard trim tomorrow at 17:00, name Tom Hill, phone 599222333'],
        'expect' => [
            E::appointments(['day' => 1, 'time' => '17:00'], null),
            E::totalMinutes(50),
        ],
    ],
    [
        'id' => 'barbershop-kids-haircut-ka',
        'business' => 'appointments:barbershop',
        'language' => 'ka',
        'turns' => ['ბავშვის თმის შეჭრა მინდა ხვალ 11:30-ზე', 'დედა ვარ, ნინო ჯაფარიძე, 599121314'],
        'expect' => [E::appointments(['service' => '^Kids haircut$', 'day' => 1, 'time' => '11:30'])],
    ],
    [
        'id' => 'barbershop-two-friends-ka',
        'business' => 'appointments:barbershop',
        'language' => 'ka',
        'turns' => ['ორი ადამიანი ვართ, ხვალ 12:00-ზე თმის შეჭრა გვინდა. მე ვარ ნიკა ბერიძე და ჩემი მეგობარი გიორგი მაისურაძე, ტელეფონი 599777111'],
        'expect' => [
            E::appointments([], 2),
            E::appointments(['name' => 'ნიკა|Nika']),
            E::appointments(['name' => 'გიორგი|Giorgi']),
            E::noOverlap(),
        ],
    ],
    [
        'id' => 'pets-small-dog-ka',
        'business' => 'appointments:pets',
        'language' => 'ka',
        'turns' => ['გამარჯობა, პატარა ძაღლის დაკრეჭა მინდა ხვალ 12:00-ზე', 'მარიამ ჯაფარიძე, 599123123'],
        'expect' => [
            E::appointments(['service' => '^Small dog grooming$', 'day' => 1, 'time' => '12:00']),
            E::noAppointments(['service' => 'Large']),
        ],
    ],
    [
        'id' => 'pets-small-dog-latin',
        'business' => 'appointments:pets',
        'language' => 'latin-ka',
        'turns' => ['gamarjoba, patara dzaglis moxvra minda xval 13:00-ze', 'Mariam Japaridze, 599123124'],
        'expect' => [E::appointments(['service' => '^Small dog grooming$', 'day' => 1, 'time' => '13:00'])],
    ],
    [
        'id' => 'pets-large-dog-en',
        'business' => 'appointments:pets',
        'language' => 'en',
        'turns' => ['I want to groom my big Labrador tomorrow at 11:00', 'Ana Beridze, 599123125'],
        'expect' => [
            E::appointments(['service' => '^Large dog grooming$', 'day' => 1, 'time' => '11:00']),
            E::totalMinutes(120),
        ],
    ],
    [
        'id' => 'pets-grooming-and-nails-length',
        'business' => 'appointments:pets',
        'language' => 'en',
        'turns' => ['Small dog grooming and nail clipping tomorrow at 14:00. Name Dato Kiknadze, phone 599123126'],
        'expect' => [E::appointments(['day' => 1, 'time' => '14:00'], null), E::totalMinutes(75)],
    ],
    [
        'id' => 'pets-nail-clipping-ru',
        'business' => 'appointments:pets',
        'language' => 'ru',
        'turns' => ['Здравствуйте, хочу подстричь собаке когти завтра в 15:00', 'Анна Петрова, 599123127'],
        'expect' => [
            E::appointments(['service' => '^Nail clipping$', 'day' => 1, 'time' => '15:00']),
            E::noLatinWords(['Nail clipping', 'Small dog grooming', 'Large dog grooming']),
        ],
    ],
    [
        'id' => 'nails-gel-polish-latin',
        'business' => 'appointments:nails',
        'language' => 'latin-ka',
        'turns' => ['gamarjoba, gel laki minda xval 11:00-ze', 'Tamar Lomidze, 599200201'],
        'expect' => [E::appointments(['service' => '^Gel polish$', 'day' => 1, 'time' => '11:00'])],
    ],
    [
        'id' => 'nails-lash-extensions-ka',
        'business' => 'appointments:nails',
        'language' => 'ka',
        'turns' => ['წამწამების დაგრძელება მინდა ხვალ 12:00-ზე', 'ელენე კვარაცხელია, 599200202'],
        'expect' => [E::appointments(['service' => '^Lash extensions$', 'day' => 1, 'time' => '12:00', 'minutes' => 120])],
    ],
    [
        'id' => 'nails-manicure-and-brows-length',
        'business' => 'appointments:nails',
        'language' => 'en',
        'turns' => ['Manicure and brow shaping together tomorrow at 15:00. Anna Smith, 599200203'],
        'expect' => [E::appointments(['day' => 1, 'time' => '15:00'], null), E::totalMinutes(90)],
    ],
    [
        'id' => 'spa-deep-tissue-ka',
        'business' => 'appointments:spa',
        'language' => 'ka',
        'turns' => ['ღრმა მასაჟი მინდა ხვალ 13:00-ზე', 'სალომე ნოზაძე, 599300301'],
        'expect' => [E::appointments(['service' => '^Deep tissue massage$', 'day' => 1, 'time' => '13:00'])],
    ],
    [
        'id' => 'spa-massage-ru',
        'business' => 'appointments:spa',
        'language' => 'ru',
        'turns' => ['Здравствуйте, расслабляющий массаж на завтра в 16:00, Мария Орлова, 599300302'],
        'expect' => [
            E::appointments(['service' => '^Relaxing massage$', 'day' => 1, 'time' => '16:00']),
            E::noLatinWords(['Relaxing massage', 'Deep tissue massage', 'Sauna session', 'Facial care']),
        ],
    ],
    [
        'id' => 'hair-coloring-duration',
        'business' => 'appointments:hair_beauty',
        'language' => 'en',
        'turns' => ['I would like hair coloring tomorrow at 10:00, I am Eka Tsiklauri, 599400401'],
        'expect' => [E::appointments(['service' => '^Coloring$', 'day' => 1, 'time' => '10:00', 'minutes' => 120]), E::noOverlap()],
    ],
    [
        'id' => 'barbershop-price-question-no-booking',
        'business' => 'appointments:barbershop',
        'language' => 'ka',
        'turns' => ['რა ღირს ბავშვის თმის შეჭრა?'],
        'expect' => [E::reply('18'), E::noAppointments(), E::handoff(false)],
    ],
];
