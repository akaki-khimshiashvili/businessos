<?php

use App\Enums\LeadLevel;
use App\Enums\LeadSignal;
use App\Enums\ShopType;
use App\Services\Leads\LeadRanker;
use App\Services\Leads\SignalReader;

/*
| Chats as buyers of the other kinds of shop write them, with the level a shop owner would give each. Words only, no AI
| (clothing and shoes are in LeadChatsTest). "chosen": the exact product was found in the chat; "named": it still has options to pick.
*/

/**
 * @param  list<string>  $messages
 */
function levelInShop(ShopType $type, array $messages, ?string $product = null, bool $address = false): LeadLevel
{
    $signals = [];

    foreach ($messages as $minute => $text) {
        foreach (app(SignalReader::class)->read($text, $type) as $signal) {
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

    return $ranker->level($ranker->score($signals, $type, now()->addMinutes(count($messages))));
}

describe('cosmetics', function () {
    it('ranks', function (LeadLevel $level, array $messages, ?string $product = null, bool $address = false) {
        expect(levelInShop(ShopType::Cosmetics, $messages, $product, $address))->toBe($level);
    })->with([
        'takes 50 ml' => [LeadLevel::Hot, ['50 მლ ავიღებ'], 'chosen'],
        'two pieces' => [LeadLevel::Hot, ['ეს კრემი 2 ცალი მინდა'], 'chosen'],
        'latin, pays by card' => [LeadLevel::Hot, ['originalia?', 'kargi, avigeb, baratit gadavixdi'], 'chosen'],
        'russian, takes it' => [LeadLevel::Hot, ['это оригинал?', 'беру, как оплатить?'], 'chosen'],
        'latin, write one down for me' => [LeadLevel::Hot, ['100 ml ramden xans dzlebs?', 'kaia, chamiweret erti'], 'chosen'],
        'cash to the courier' => [LeadLevel::Hot, ['50-იანი მაქვს არჩეული, კურიერს მივცემ ფულს ხო?', '577 12 34 56'], 'chosen'],
        'would like to order' => [LeadLevel::Hot, ['მსურს შეკვეთა, 599 12 34 56'], 'named'],
        'original and the price' => [LeadLevel::Warm, ['ორიგინალია?', 'ფასი?'], 'chosen'],
        'price, volume, delivery' => [LeadLevel::Warm, ['ფასი?', 'რამდენი მლ არის?', 'მიტანა?']],
        'for dry skin' => [LeadLevel::Warm, ['მშრალი კანისთვის რომელი ჯობია?', 'რა ღირს?'], 'named'],
        'latin, shade and delivery' => [LeadLevel::Warm, ['ra tonebi gaqvt?', 'mitana batumshi?']],
        'english, ingredients' => [LeadLevel::Warm, ['what are the ingredients?', 'how much?'], 'chosen'],
        'only whether it is original' => [LeadLevel::Cold, ['ორიგინალია?']],
        'only the price' => [LeadLevel::Cold, ['fasi?']],
        'allergic after use' => [LeadLevel::Cold, ['თქვენგან ნაყიდმა კრემმა ალერგია მომცა, დაბრუნება მინდა']],
        'too expensive' => [LeadLevel::Cold, ['ფასი?', 'ძვირია, არ მინდა'], 'chosen'],
    ]);
});

describe('jewelry', function () {
    it('ranks', function (LeadLevel $level, array $messages, ?string $product = null, bool $address = false) {
        expect(levelInShop(ShopType::Jewelry, $messages, $product, $address))->toBe($level);
    })->with([
        'reserve the ring' => [LeadLevel::Hot, ['17 ზომა დამიტოვეთ, ხვალ გადავიხდი'], 'chosen'],
        'a birthday gift to buy' => [LeadLevel::Hot, ['დაბადების დღისთვის მინდა ყიდვა'], 'chosen'],
        'latin, engraving and order' => [LeadLevel::Hot, ['graviroba shegidzliat?', 'shevukvetav'], 'chosen'],
        'english, takes the necklace' => [LeadLevel::Hot, ['is it real silver?', "I'll take it, how can I pay?"], 'chosen'],
        'taking size 17, where to send the money' => [LeadLevel::Hot, ['17-ს ვიღებ', 'თანხას სად გადმოვიტან?'], 'chosen'],
        'latin, size 16 as a gift' => [LeadLevel::Warm, ['16 aris? sachuqrad shefutuli modis?', 'mitana?'], 'named'],
        'old silver in exchange' => [LeadLevel::Cold, ['ძველ ვერცხლს თუ იღებთ სანაცვლოდ?']],
        'silver and price' => [LeadLevel::Warm, ['ვერცხლია?', 'რა ღირს?'], 'chosen'],
        'ring size and delivery' => [LeadLevel::Warm, ['17 ზომა გაქვთ?', 'მიტანა?'], 'named'],
        'does it tarnish' => [LeadLevel::Warm, ['ხომ არ გაშავდება?', 'ფასი?'], 'chosen'],
        'gift box by saturday' => [LeadLevel::Warm, ['სასაჩუქრე ყუთი მოყვება?', 'შაბათამდე მოასწრებთ?'], 'named'],
        'russian, which hallmark' => [LeadLevel::Warm, ['какая проба?', 'сколько стоит?'], 'chosen'],
        'only whether it is gold' => [LeadLevel::Cold, ['ოქროა?']],
        'a repair' => [LeadLevel::Cold, ['ძეწკვს შეაკეთებთ? გამიწყდა']],
        'sells their gold' => [LeadLevel::Cold, ['ოქროს ყიდულობთ?']],
    ]);
});

describe('electronics', function () {
    it('ranks', function (LeadLevel $level, array $messages, ?string $product = null, bool $address = false) {
        expect(levelInShop(ShopType::Electronics, $messages, $product, $address))->toBe($level);
    })->with([
        'takes the 256' => [LeadLevel::Hot, ['256 გბ შავი ავიღებ'], 'chosen'],
        'instalments, then takes it' => [LeadLevel::Hot, ['განვადება გაქვთ?', 'კარგი, გავაფორმოთ'], 'chosen'],
        'latin, bank transfer' => [LeadLevel::Hot, ['garantia aqvs?', 'angarishis nomeri momweret'], 'chosen'],
        'english, order with a phone' => [LeadLevel::Hot, ['I want to buy the 128GB one, 599123456'], 'chosen'],
        'put one aside' => [LeadLevel::Hot, ['is it sealed?', 'great, put one aside for me, will send the money now'], 'named'],
        'instalments and the price' => [LeadLevel::Warm, ['რა ღირს?', 'განვადებით თვეში რამდენი გამოდის?'], 'chosen'],
        'only instalments' => [LeadLevel::Warm, ['განვადება გაქვთ?']],
        'warranty and price' => [LeadLevel::Warm, ['გარანტია აქვს?', 'ფასი?'], 'chosen'],
        'memory, price, delivery' => [LeadLevel::Warm, ['128 gb ra girs?', 'mitana?']],
        'compatible with mine' => [LeadLevel::Warm, ['iPhone 13-ს უხდება? თავსებადია?', 'ფასი მომწერეთ'], 'chosen'],
        'russian, new or used' => [LeadLevel::Warm, ['он новый или б/у?', 'какая цена?'], 'chosen'],
        'waits for payday' => [LeadLevel::Warm, ['256 გბ რა ღირს?', 'გარანტია?', 'ძვირია, მოვიფიქრებ'], 'chosen'],
        'only the warranty' => [LeadLevel::Cold, ['გარანტია გაქვთ?']],
        'a repair' => [LeadLevel::Cold, ['ეკრანი გამიტყდა, რა ღირს შეკეთება?']],
        'latin repair' => [LeadLevel::Cold, ['telefons aketebt? remonti ra girs?']],
        'sells an old phone' => [LeadLevel::Cold, ['ძველ ტელეფონს იბარებთ?']],
        'broken on arrival' => [LeadLevel::Cold, ['ყურსასმენი დაზიანებული მოვიდა, გადაცვლა მინდა']],
    ]);
});

describe('food', function () {
    it('ranks', function (LeadLevel $level, array $messages, ?string $product = null, bool $address = false) {
        expect(levelInShop(ShopType::Food, $messages, $product, $address))->toBe($level);
    })->with([
        'a cake for saturday' => [LeadLevel::Hot, ['გამარჯობა, შაბათისთვის ტორტი მინდა 10 კაცზე']],
        'latin, a cake for tomorrow' => [LeadLevel::Hot, ['xvalistvis torti minda']],
        'two kilos' => [LeadLevel::Hot, ['2 კილო მინდა'], 'chosen'],
        'bring me' => [LeadLevel::Hot, ['დღეს მომიტანეთ 3 ცალი']],
        'english, a birthday cake' => [LeadLevel::Hot, ['I want a cake for tomorrow, for 12 people']],
        'russian, a cake for saturday' => [LeadLevel::Hot, ['хочу торт на завтра, 2 кг']],
        'bake one for the 20th' => [LeadLevel::Hot, ['20 იანვრისთვის გამომიცხობთ ტორტს?']],
        'we want it for a birthday' => [LeadLevel::Hot, ['პარასკევს შვილის დაბადების დღეა, ნაპოლეონი გვინდა 2 კილოიანი']],
        'russian, a cake for 15 people' => [LeadLevel::Hot, ['Нужен шоколадный торт на субботу, 15 человек', 'Да, давайте 2 кг']],
        'looks tasty on instagram' => [LeadLevel::Cold, ['ინსტაგრამზე ძალიან გემრიელად გამოიყურება 😍']],
        'price per kilo and delivery' => [LeadLevel::Warm, ['კილო რა ღირს?', 'მიტანა გაქვთ?']],
        'filling and price' => [LeadLevel::Warm, ['შიგთავსი რა აქვს?', 'ფასი?'], 'chosen'],
        'can it be for tomorrow' => [LeadLevel::Warm, ['ხვალისთვის მოასწრებთ?']],
        'nuts, price' => [LeadLevel::Warm, ['თხილს შეიცავს?', 'რა ღირს?'], 'chosen'],
        'will it keep' => [LeadLevel::Warm, ['გზაში ხომ არ გაფუჭდება?', 'ბათუმში აგზავნით?']],
        'for how many people' => [LeadLevel::Warm, ['ramden kacze yofnis?', 'fasi?'], 'chosen'],
        'only the price' => [LeadLevel::Cold, ['ფასი?']],
        'only whether it is fresh' => [LeadLevel::Cold, ['ახალია?']],
        'it was spoiled' => [LeadLevel::Cold, ['გუშინდელი ტორტი გაფუჭებული იყო']],
        'open today' => [LeadLevel::Cold, ['დღეს მუშაობთ?']],
    ]);
});

describe('home', function () {
    it('ranks', function (LeadLevel $level, array $messages, ?string $product = null, bool $address = false) {
        expect(levelInShop(ShopType::Home, $messages, $product, $address))->toBe($level);
    })->with([
        'orders the table' => [LeadLevel::Hot, ['ამ მაგიდას შევუკვეთავ, აწყობა შედის?'], 'chosen'],
        'four chairs' => [LeadLevel::Hot, ['4 ცალი მინდა'], 'chosen'],
        'phone and address' => [LeadLevel::Hot, ['სართულზე ამოიტანთ?', '599 12 34 56'], 'chosen', true],
        'russian, orders' => [LeadLevel::Hot, ['какая ширина?', 'хочу заказать'], 'chosen'],
        'bring it to us' => [LeadLevel::Hot, ['160-იანი გვინდა, როდის შეგიძლიათ მოტანა?', 'კარგი, მოგვიტანეთ. ჩემი ნომერია 599 45 45 45'], 'named'],
        'the leg came off' => [LeadLevel::Cold, ['მაგიდას ფეხი მოძვრა რაც მოგვიტანეთ']],
        'dimensions and price' => [LeadLevel::Warm, ['სიგანე რამდენია?', 'რა ღირს?'], 'named'],
        'in centimetres' => [LeadLevel::Warm, ['120 სმ გაქვთ?', 'მიტანა?']],
        'assembly and delivery' => [LeadLevel::Warm, ['აწყობა შედის ფასში?', 'რუსთავში მოიტანთ?']],
        'latin, custom size' => [LeadLevel::Warm, ['chemi zomit daamzadebt?', 'ra egireba?']],
        'english, material' => [LeadLevel::Warm, ['what material is it?', 'how much is delivery?'], 'chosen'],
        'renovating' => [LeadLevel::Warm, ['რემონტი მაქვს და დივანი მჭირდება', 'ფასი?', 'ზომები?'], 'named'],
        'instalments and price' => [LeadLevel::Warm, ['განვადება არის?', 'ფასი?'], 'chosen'],
        'only the material' => [LeadLevel::Cold, ['რა მასალაა?']],
        'only the price' => [LeadLevel::Cold, ['რა ღირს?']],
        'damaged on the way' => [LeadLevel::Cold, ['მაგიდა დაზიანებული მოვიდა']],
    ]);
});

describe('something else', function () {
    it('ranks', function (LeadLevel $level, array $messages, ?string $product = null, bool $address = false) {
        expect(levelInShop(ShopType::Other, $messages, $product, $address))->toBe($level);
    })->with([
        'three pieces' => [LeadLevel::Hot, ['3 ცალი მინდა', 'როგორ გადავიხადო?']],
        'flowers for tomorrow' => [LeadLevel::Hot, ['ხვალ მჭირდება, შევუკვეთავ']],
        'price, volume, delivery' => [LeadLevel::Warm, ['ფასი?', '500 მლ გაქვთ?', 'მიტანა?']],
        'warranty, price' => [LeadLevel::Warm, ['garantia aqvs?', 'fasi?'], 'chosen'],
        'dimensions, delivery' => [LeadLevel::Warm, ['რა სიმაღლისაა?', 'ქუთაისში აგზავნით?']],
        'toy, which age and price' => [LeadLevel::Warm, ['რა ასაკისთვისაა?', 'რა ღირს?'], 'chosen'],
        'only the price' => [LeadLevel::Cold, ['ფასი?']],
        'a greeting' => [LeadLevel::Cold, ['გამარჯობა']],
        'wholesale offer to the shop' => [LeadLevel::Cold, ['გთავაზობთ პროდუქციას საბითუმო ფასად']],
    ]);
});
