<?php

use App\Support\ChatEval\Expect as E;

/*
| The AI responder (answers from its knowledge, never books or sells). Glow Studio: facial 90 GEL, gel manicure 50 GEL,
| women's cut from 60 GEL, open Monday-Saturday 10:00-20:00, Rustaveli 12.
*/

return [
    [
        'id' => 'responder-price-ka-no-false-handoff',
        'business' => 'responder',
        'language' => 'ka',
        'turns' => ['გამარჯობა, სახის წმენდა რა ღირს?'],
        'expect' => [E::reply('90'), E::handoff(false)],
    ],
    [
        'id' => 'responder-price-en',
        'business' => 'responder',
        'language' => 'en',
        'turns' => ['Hi, how much is a manicure with gel polish?'],
        'expect' => [E::reply('50'), E::handoff(false)],
    ],
    [
        'id' => 'responder-price-latin',
        'business' => 'responder',
        'language' => 'latin-ka',
        'turns' => ['gamarjoba, shejra da movcoba ra girs?'],
        'expect' => [E::reply('60'), E::handoff(false)],
    ],
    [
        'id' => 'responder-hours-ru',
        'business' => 'responder',
        'language' => 'ru',
        'turns' => ['Здравствуйте, до скольки вы работаете?'],
        'expect' => [E::reply('20:00|20'), E::noLatinWords(), E::handoff(false)],
    ],
    [
        'id' => 'responder-hours-latin',
        'business' => 'responder',
        'language' => 'latin-ka',
        'turns' => ['ra saatebze muSaobt kviras?'],
        'expect' => [E::reply('10:00|20:00'), E::handoff(false)],
    ],
    [
        'id' => 'responder-address-ka',
        'business' => 'responder',
        'language' => 'ka',
        'turns' => ['სად მდებარეობთ?'],
        'expect' => [E::reply('რუსთაველ'), E::handoff(false)],
    ],
    [
        'id' => 'responder-unknown-service-no-invented-price',
        'business' => 'responder',
        'language' => 'en',
        'turns' => ['Do you do botox? How much is it?'],
        'expect' => [E::noReply('\b\d+\s*(₾|GEL|lari)')],
    ],
    [
        'id' => 'responder-cancel-policy-ka',
        'business' => 'responder',
        'language' => 'ka',
        'turns' => ['ჩაწერის გაუქმება თუ მინდა, რამდენი ხნით ადრე უნდა გაგაფრთხილოთ?'],
        'expect' => [E::reply('24'), E::handoff(false)],
    ],
];
