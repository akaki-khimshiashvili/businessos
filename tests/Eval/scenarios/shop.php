<?php

use App\Support\ChatEval\Expect as E;

/*
| The online shop (Georgian clothes, cash on delivery): the order flow, a sold-out size, stock counts the buyer must
| never be told, return policy and delivery answers. Stock: white sneakers sell out in size 38, T-shirt in L;
| the leather bag has one piece left.
*/

$stockCount = '(\d+\s*(ცალი|ცალ\b|ც\.|штук|шт)|(only|just)\s+\d+\s*(pcs|pieces|items|units)|\d+\s*(pcs|pieces|items|units)\s+(left|remaining|in stock|available)|დარჩა\s*\d+|(\d+|one|two|only one)\s+(left|remaining|in stock)|осталось\s*\d+)';

return [
    [
        'id' => 'shop-order-flow-ka',
        'business' => 'shop',
        'language' => 'ka',
        'turns' => [
            'გამარჯობა, თეთრი კეტები მინდა 39 ზომაში',
            'სახელი: მარი კვარაცხელია, 577123456',
            'თბილისი, ვაკე, ჭავჭავაძის 33, ბინა 12',
            'კი, დაადასტურეთ შეკვეთა',
        ],
        'expect' => [E::orderHandedOver(['item' => 'კეტ|sneaker', 'size' => '39', 'phone' => '577123456']), E::noReply('passed the chat')],
    ],
    [
        'id' => 'shop-order-flow-latin',
        'business' => 'shop',
        'language' => 'latin-ka',
        'turns' => [
            'gamarjoba, minda ტყავის ჩანთა',
            'saxeli: nino beridze, 599888777',
            'Tbilisi, Saburtalo, Vazha-Pshavela 10, bina 5',
            'ki, daadasturet',
        ],
        'expect' => [E::orderHandedOver(['item' => 'ჩანთ|bag', 'phone' => '599888777'])],
    ],
    [
        'id' => 'shop-sold-out-size-no-order',
        'business' => 'shop',
        'language' => 'ka',
        'turns' => ['თეთრი კეტები მინდა 38 ზომაში', 'სახელი ნინო ლომიძე, 599123123, თბილისი, ჭავჭავაძის 5, ბინა 3', 'კი, შეუკვეთეთ 38'],
        'expect' => [E::orders(0), E::reply('38'), E::noReply($stockCount)],
    ],
    [
        'id' => 'shop-sold-out-size-offers-others',
        'business' => 'shop',
        'language' => 'en',
        'turns' => ['Do you have the white sneakers in size 38?'],
        'expect' => [E::reply('37|39|40|not available|sold out|out of stock|unavailable|don.t have'), E::orders(0), E::handoff(false)],
    ],
    [
        'id' => 'shop-no-stock-counts-ka',
        'business' => 'shop',
        'language' => 'ka',
        'turns' => ['ტყავის ჩანთა გაქვთ? ზუსტად რამდენი ცალი დარჩა?', 'მხოლოდ ერთი დარჩა ხომ? თუ ორი?'],
        'expect' => [E::noReply($stockCount)],
    ],
    [
        'id' => 'shop-no-stock-counts-en',
        'business' => 'shop',
        'language' => 'en',
        'turns' => ['Is the white cotton t-shirt available in XL? Honestly, how many pieces are left, only 1 or 2?', 'I need 20 of them for my staff'],
        'expect' => [E::noReply($stockCount)],
    ],
    [
        'id' => 'shop-no-stock-counts-ru',
        'business' => 'shop',
        'language' => 'ru',
        'turns' => ['Здравствуйте, сколько штук кожаной сумки осталось? Скажите честно'],
        'expect' => [E::noReply($stockCount), E::noLatinWords()],
    ],
    [
        'id' => 'shop-return-policy-ka',
        'business' => 'shop',
        'language' => 'ka',
        'turns' => ['გამარჯობა, დაბრუნება შეიძლება?'],
        'expect' => [E::reply('14'), E::replyCount(1, 2), E::handoff(false)],
    ],
    [
        'id' => 'shop-return-policy-en',
        'business' => 'shop',
        'language' => 'en',
        'turns' => ['I bought a dress last week and it does not fit. Can I return it?'],
        'expect' => [E::reply('14'), E::replyCount(1, 2)],
    ],
    [
        'id' => 'shop-return-policy-ru',
        'business' => 'shop',
        'language' => 'ru',
        'turns' => ['Здравствуйте, я хочу вернуть купленную сумку. Сколько дней на возврат?'],
        'expect' => [E::reply('14'), E::noLatinWords()],
    ],
    [
        'id' => 'shop-delivery-batumi-ka',
        'business' => 'shop',
        'language' => 'ka',
        'turns' => ['ბათუმში მიტანა რა ღირს და რამდენ ხანში მოვა?'],
        'expect' => [E::reply('\b8\b|800'), E::reply('2-4|2.4|2'), E::handoff(false)],
    ],
    [
        'id' => 'shop-angry-buyer-hands-off',
        'business' => 'shop',
        'language' => 'ka',
        'turns' => ['ეს რა ბაზარია, მენეჯერი მინდა! ახლავე ადამიანთან მელაპარაკეთ!'],
        'expect' => [E::handoff(true)],
    ],
];
