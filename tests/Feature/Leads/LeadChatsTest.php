<?php

use App\Enums\LeadLevel;
use App\Enums\LeadSignal;
use App\Enums\ShopType;
use App\Services\Leads\LeadRanker;
use App\Services\Leads\SignalReader;

/*
| Chats as buyers of Georgian clothing and shoe shops write them, with the level a shop owner would give each. Words only,
| no AI. "chosen": a product with a size or color was found in the chat; "named": a product without one.
*/

/**
 * @param  list<string>  $messages
 */
function levelOfChat(array $messages, ?string $product = null, bool $address = false): LeadLevel
{
    $reader = app(SignalReader::class);
    $signals = [];

    foreach ($messages as $minute => $text) {
        foreach ($reader->read($text, ShopType::Clothing) as $signal) {
            $signals[$signal->value] = ['at' => now()->addMinutes($minute)->toIso8601String()];
        }
    }

    $extra = [
        LeadSignal::ChoseProduct->value => $product === 'chosen',
        LeadSignal::NamedProduct->value => $product === 'named',
        LeadSignal::GaveAddress->value => $address,
        LeadSignal::KeepsReplying->value => count($messages) >= 3,
    ];

    foreach (array_keys(array_filter($extra)) as $value) {
        $signals[$value] ??= ['at' => now()->toIso8601String()];
    }

    $ranker = app(LeadRanker::class);

    return $ranker->level($ranker->score($signals, ShopType::Clothing, now()->addMinutes(count($messages))));
}

it('sees a buyer ready to order', function (array $messages, ?string $product = null, bool $address = false) {
    expect(levelOfChat($messages, $product, $address))->toBe(LeadLevel::Hot);
})->with([
    'takes it in a size' => [['ამ კაბას ავიღებ M ზომაში'], 'chosen'],
    'latin, takes it' => [['avigeb am kabas, M zoma'], 'chosen'],
    'colloquial, takes it' => [['wavigeb shavs, L'], 'chosen'],
    'orders and asks how to pay' => [['შევუკვეთავ', 'სად ჩავრიცხო თანხა?']],
    'latin, account number' => [['minda shekveta', 'angarishis nomeri momweret']],
    'phone and address' => [['599 12 34 56, ჭავჭავაძის 12'], null, true],
    'phone after choosing and asking delivery' => [['მიტანა რამდენი დღეა?', 'ჩემი ნომერია 599123456'], 'chosen'],
    'order with a phone' => [['დამიტოვეთ 38 ზომა, 555 11 22 33'], 'chosen'],
    'send it to me with address' => [['გამომიგზავნეთ ეს ფეხსაცმელი'], 'named', true],
    'urgent order' => [['ხვალ მჭირდება, ვიყიდი'], 'chosen'],
    'price, then order' => [['ფასი?', 'კარგით, ავიღებ'], 'chosen'],
    'price, size, delivery, then payment' => [['fasi', 'zoma M gaqvt?', 'mitana batumshi?', 'baratit shemidzlia gadaxda?']],
    'instalments for shoes' => [['განვადებით შეიძლება?', '42 ზომა მინდა'], 'chosen'],
    'english order' => [["I'll take it in black", 'how can I pay?']],
    'russian order' => [['хочу заказать это платье, размер M'], 'chosen'],
    'russian payment' => [['беру? как оплатить', 'доставка в Батуми есть?'], 'chosen'],
    'said no, then changed their mind' => [['აღარ მინდა', 'კარგი, მაინც ავიღებ, რა ანგარიშზე ჩავრიცხო?'], 'chosen'],
    'not the red one, the black one' => [['წითელი არ მინდა, შავი მინდა', 'შევუკვეთავ შავს'], 'chosen'],
    'birthday order' => [['დაბადების დღისთვის მინდა ყიდვა'], 'chosen'],
    'a confirmed order' => [['შავი ჩექმა 40 ზომაში მინდა', 'დაადასტურეთ'], 'chosen'],
    'casual yes' => [['აბა ეგ იყოს რა 39 ზომა, ჩემი იქნება'], 'chosen'],
    'russian, takes it and asks where to pay' => [['Беру белые кеды 39', 'Куда деньги перевести?'], 'chosen'],
    'how to order' => [['როგორ შევუკვეთო?', 'მიტანა ღირს რამე?'], 'named'],
]);

it('sees a buyer who is considering', function (array $messages, ?string $product = null, bool $address = false) {
    expect(levelOfChat($messages, $product, $address))->toBe(LeadLevel::Warm);
})->with([
    'price, delivery and size' => [['ფასი?', 'მიტანა რამდენ დღეშია?', 'ზომა M გაქვთ?']],
    'latin: fasi mitana zoma' => [['gamarjoba fasi?', 'mitana?', 'zoma?']],
    'all in one message' => [['ფასი, მიტანა და ზომები მომწერეთ']],
    'size and delivery' => [['S ზომა გაქვთ?', 'რეგიონში აგზავნით?']],
    'price of a chosen product' => [['ეს კაბა M ზომაში რა ღირს?'], 'chosen'],
    'delivery for a named product' => [['ბათუმში გზავნით?'], 'named'],
    'only a phone number' => [['599 12 34 56']],
    'only says they want to order' => [['შეკვეთა მინდა']],
    'only asks how to pay' => [['ბარათით გადახდა შეიძლება?']],
    'chosen but thinks it is expensive' => [['M ზომა რა ღირს?', 'ძვირია', 'მიტანა უფასოა?'], 'chosen'],
    'chosen and will think' => [['37 ზომა გაქვთ?', 'მიტანა რა ღირს?', 'ვიფიქრებ და მოგწერთ'], 'chosen'],
    'price in english for a chosen one' => [['how much is it in size M?'], 'chosen'],
    'russian questions' => [['сколько стоит?', 'есть доставка?', 'какие размеры?']],
    'later, on payday' => [['კეტები რა ღირს 39?', 'ბათუმში ჩამოიტანთ?', 'ცოტა მეძვირება, ხელფასზე ვნახავ'], 'chosen'],
    'would it fit' => [['მომერგება? 170 ვარ', 'მიტანა?'], 'named'],
    'needs it by friday' => [['პარასკევამდე მოასწრებთ მიტანას?'], 'named'],
    'asks for a photo of a chosen one' => [['გამომიგზავნეთ ფოტო', 'ზომა L გაქვთ?'], 'chosen'],
    'many questions, no order' => [['ფასი', 'ფასი?', 'ზომა', 'ზომა?', 'მიტანა', 'მიტანა?', 'ფასდაკლება არის?'], 'chosen'],
    'just looking at a chosen one' => [['უბრალოდ ვათვალიერებ', 'ეს რა ღირს M ზომაში?', 'მიტანა?'], 'chosen'],
]);

it('sees little sign of buying', function (array $messages, ?string $product = null, bool $address = false) {
    expect(levelOfChat($messages, $product, $address))->toBe(LeadLevel::Cold);
})->with([
    'only a greeting' => [['გამარჯობა']],
    'only the price' => [['ფასი']],
    'latin, only the price' => [['fasi?']],
    'price and nothing else, ten times' => [array_fill(0, 10, 'ფასი?')],
    'thanks' => [['მადლობა']],
    'a dear customer is no expensive one' => [['ძვირფასო ადმინისტრაცია, გამარჯობა']],
    'availability only' => [['გაქვთ?']],
    'price, too expensive' => [['რა ღირს?', 'ძალიან ძვირია']],
    'just looking' => [['უბრალოდ ვათვალიერებ', 'ფასი?'], 'named'],
    'no longer wants it' => [['M ზომა ავიღე მგონი', 'აღარ მინდა'], 'chosen'],
    'refuses because of the price' => [['რა ღირს?', 'არ მინდა, ძვირია'], 'chosen'],
    'latin refusal' => [['zoma M?', 'mitana?', 'agar minda madloba'], 'chosen'],
    'english refusal' => [['how much?', "I don't want it anymore"], 'chosen'],
    'russian refusal' => [['какой размер?', 'передумал'], 'chosen'],
    'bought elsewhere' => [['ტყავის ჩანთა რა ღირს?', 'არა, მადლობა, სხვაგან ვიყიდე უკვე'], 'chosen'],
    'russian, not taking it' => [['какая цена?', 'нет, не беру'], 'chosen'],
    'a job seeker' => [['გამარჯობა, ვაკანსია გაქვთ?']],
    'a job seeker with a phone' => [['looking for a job, call me 599 12 34 56']],
    'an advertising offer' => [['გთავაზობთ სარეკლამო მომსახურებას, ფასი 50 ლარი']],
    'where is my order' => [['გუშინ შევუკვეთე, როდის მოვა?']],
    'a parcel that never came' => [['ra xdeba, shekveta 5 dgea ar momitanes']],
    'a return' => [['დაბრუნება მინდა, ზომა არ მომერგო']],
    'opening hours' => [['დღეს ღია ხართ?']],
    'where are you' => [['სად მდებარეობთ?']],
    'an emoji' => [['❤️']],
]);

it('tells a message that needs no answer', function (string $text, bool $closing) {
    expect(app(SignalReader::class)->isClosing($text))->toBe($closing);
})->with([
    ['მადლობა ❤️', true], ['დიდი მადლობა!', true], ['ok', true], ['👍', true], ['კარგი', true],
    ['კარგი?', false], ['მადლობა, და მიტანა?', false], ['ფასი', false], ['?', false],
]);
