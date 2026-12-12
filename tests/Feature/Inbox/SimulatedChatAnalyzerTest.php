<?php

use App\Enums\ChatIntent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Services\Chat\ChatAnalysis;
use App\Services\Chat\SimulatedChatAnalyzer;

/**
 * @param  list<array{0: string, 1: string|null, 2: int}>  $variants  size, color, stock
 */
function catalogProduct(Shop $shop, string $name, int $sellPrice, array $variants): Product
{
    return inShop($shop, function () use ($shop, $name, $sellPrice, $variants): Product {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => $name, 'sku' => null, 'sell_price' => $sellPrice]);

        foreach ($variants as [$size, $color, $stock]) {
            ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => $size, 'color' => $color, 'stock_qty' => $stock]);
        }

        return $product;
    });
}

function analyze(Shop $shop, string $transcript): ChatAnalysis
{
    return inShop($shop, fn () => app(SimulatedChatAnalyzer::class)->analyze($transcript));
}

it('reads a WhatsApp order with phone, address, product and size', function () {
    [, $shop] = ownerWithShop();
    $shop->update(['name' => 'ნინოს ბუტიკი']);
    $dress = catalogProduct($shop, 'შავი საღამოს კაბა', 11900, [['S', null, 2], ['M', null, 1]]);
    catalogProduct($shop, 'საზაფხულო კაბა ყვავილებით', 6900, [['M', 'თეთრი', 3]]);

    $analysis = analyze($shop, <<<'TXT'
        [22/11/2026, 10:14] მარიამ ლომიძე: გამარჯობა, შავი საღამოს კაბა M ზომაში ავიღებ
        [22/11/2026, 10:15] ნინოს ბუტიკი: გამარჯობა მარიამ! კი, გვაქვს
        [22/11/2026, 10:16] მარიამ ლომიძე: ჩემი ნომერია 599 12 34 56
        [22/11/2026, 10:16] მარიამ ლომიძე: მისამართი: თბილისი, პეკინის ქ. 24, ბ. 12
        TXT);

    expect($analysis->intent)->toBe(ChatIntent::Order)
        ->and($analysis->buyerName)->toBe('მარიამ ლომიძე')
        ->and($analysis->phone)->toBe('+995599123456')
        ->and($analysis->city)->toBe('თბილისი')
        ->and($analysis->address)->toBe('თბილისი, პეკინის ქ. 24, ბ. 12')
        ->and($analysis->language)->toBe('ka')
        ->and($analysis->items)->toHaveCount(1)
        ->and($analysis->items[0])->toMatchArray(['productId' => $dress->id, 'size' => 'M', 'quantity' => 1])
        ->and($analysis->messages)->toHaveCount(4)
        ->and($analysis->messages[1]['fromShop'])->toBeTrue()
        ->and($analysis->messages[0]['time'])->toBe('10:14');
});

it('sorts buyer questions by topic', function (string $transcript, ChatIntent $expected) {
    [, $shop] = ownerWithShop();

    expect(analyze($shop, $transcript)->intent)->toBe($expected);
})->with([
    'size' => ['nino.b: რა ზომებია? 165 სმ ვარ, რომელი მომერგება?', ChatIntent::Size],
    'price' => ['ანა: რა ღირს ეს ჩანთა? ფასი მაინტერესებს', ChatIntent::Price],
    'stock' => ['ანა: თეთრი კეტები ისევ გაქვთ? მარაგში თუ დარჩა', ChatIntent::Stock],
    'delivery' => ['გიორგი: ბათუმში თუ აგზავნით? კურიერით რამდენ ხანში მოვა?', ChatIntent::Delivery],
    'return' => ['თამარ: კეტები პატარაა, შეიძლება გადავცვალო?', ChatIntent::Return],
    'latin georgian' => ['luka: gamarjoba, ra girs? fasi?', ChatIntent::Price],
    'english' => ['Sophie: Hi! Do you deliver to Batumi? How long is shipping?', ChatIntent::Delivery],
    'nothing specific' => ['ლელა: გამარჯობა 🙂', ChatIntent::Info],
]);

it('ignores what the shop writes when sorting', function () {
    [, $shop] = ownerWithShop();

    $analysis = analyze($shop, "ნინო: ბათუმში მიტანა როგორ ხდება?\nმე: ფასი 69 ლარია, ფასდაკლებაც გვაქვს");

    expect($analysis->intent)->toBe(ChatIntent::Delivery)
        ->and($analysis->messages[1]['fromShop'])->toBeTrue();
});

it('treats unlabelled text as the buyer, one message per line, when Claude is not set up', function () {
    [, $shop] = ownerWithShop();

    $analysis = analyze($shop, "გამარჯობა\nრა ღირს ჰუდი?");

    expect(array_column($analysis->messages, 'text'))->toBe(['გამარჯობა', 'რა ღირს ჰუდი?'])
        ->and(array_column($analysis->messages, 'fromShop'))->toBe([false, false])
        ->and($analysis->buyerName)->toBeNull();
});

it('keeps a named message together with the unnamed lines under it', function () {
    [, $shop] = ownerWithShop();

    $analysis = analyze($shop, "ნინო: გამარჯობა\nრა ღირს ჰუდი?");

    expect($analysis->messages)->toHaveCount(1)
        ->and($analysis->messages[0]['text'])->toBe("გამარჯობა\nრა ღირს ჰუდი?");
});

it('does not read phone digits as a size', function () {
    [, $shop] = ownerWithShop();
    catalogProduct($shop, 'კეტები', 14900, [['38', 'თეთრი', 1], ['39', 'თეთრი', 2]]);

    $analysis = analyze($shop, 'ანა: კეტები ავიღებ, ნომერი 599 38 12 40');

    expect($analysis->items[0]['size'])->toBeNull()
        ->and($analysis->items[0]['color'])->toBe('თეთრი');
});

it('picks the color variant the buyer names, not a color that is part of the product name', function () {
    [, $shop] = ownerWithShop();
    catalogProduct($shop, 'ტყავის ჩანთა', 13900, [['', 'შავი', 2], ['', 'ყავისფერი', 1]]);

    $analysis = analyze($shop, 'ანა: ტყავის ჩანთა ყავისფერი 2 ცალი მინდა');

    expect($analysis->items[0])->toMatchArray(['color' => 'ყავისფერი', 'quantity' => 2]);
});

it('only looks at the current shop catalog', function () {
    [, $shop] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    catalogProduct($otherShop, 'ოვერსაიზ ჰუდი', 7900, [['M', null, 3]]);

    expect(analyze($shop, 'ნინო: ოვერსაიზ ჰუდი რა ღირს?')->items)->toBe([]);
});

/**
 * @return array{0: Shop, 1: Product, 2: Product}
 */
function shopWithTwoShirts(): array
{
    [, $shop] = ownerWithShop();
    $shop->update(['name' => 'ნინოს ბუტიკი']);
    $ralph = catalogProduct($shop, 'Ralph Lauren Custom Fit პოლო მაისური', 18900, [['M', null, 2]]);
    $tommy = catalogProduct($shop, 'Tommy Hilfiger ლოგოიანი მაისური', 15900, [['M', null, 2]]);

    return [$shop, $ralph, $tommy];
}

it('picks no product when the buyer only names a word several products share', function () {
    [$shop] = shopWithTwoShirts();

    expect(analyze($shop, 'ანა: მაისური გაქვთ?')->items)->toBe([]);
});

it('recognises a brand the buyer writes in Georgian letters', function (string $text, string $expected) {
    [$shop, $ralph, $tommy] = shopWithTwoShirts();
    $product = $expected === 'ralph' ? $ralph : $tommy;

    expect(array_column(analyze($shop, "ანა: {$text}")->items, 'productId'))->toBe([$product->id]);
})->with([
    'ralph lauren' => ['რალფ ლაურენის მაისურები თუ გაქვთ?', 'ralph'],
    'tommy hilfiger' => ['ტომი ჰილფიგერის მაისური', 'tommy'],
]);

it('takes the product the shop just named when the buyer only uses a shared word', function () {
    [$shop, $ralph] = shopWithTwoShirts();

    $analysis = analyze($shop, <<<'TXT'
        ანა: მაისური გაქვთ?
        ნინოს ბუტიკი: გვაქვს Ralph Lauren Custom Fit პოლო მაისური, 189 ლარი
        ანა: კარგი, 1 მაისური
        TXT);

    expect(array_column($analysis->items, 'productId'))->toBe([$ralph->id]);
});

it('keeps the shirt the buyer chose when the same brand has other items and they ask about another product', function () {
    [$shop, $ralph] = shopWithTwoShirts();
    catalogProduct($shop, 'Ralph Lauren ნაქსოვი სვიტერი', 25900, [['M', null, 2]]);
    catalogProduct($shop, 'Adidas Samba OG კედი', 29900, [['42', null, 2]]);

    $analysis = analyze($shop, <<<'TXT'
        ანა: რალფ ლაურენის მაისურებუ თუ გაქვთ?
        ნინოს ბუტიკი: კი, გვაქვს Ralph Lauren Custom Fit პოლო მაისური
        ანა: კარგით მაშინ 1 მაისური იყოს ეგ ადიდასის ფეხსაცმელი გაქვთ?
        TXT);

    expect(array_column($analysis->items, 'productId'))->toBe([$ralph->id]);
});

it('picks no product when the buyer only names a brand several items share', function () {
    [$shop] = shopWithTwoShirts();
    catalogProduct($shop, 'Ralph Lauren ნაქსოვი სვიტერი', 25900, [['M', null, 2]]);

    expect(analyze($shop, 'ანა: რალფ ლაურენი გაქვთ?')->items)->toBe([]);
});

it('reads Georgian typed in Latin letters as Georgian, English as English', function (string $text, string $expected) {
    [, $shop] = ownerWithShop();

    expect(analyze($shop, "ანა: {$text}")->language)->toBe($expected);
})->with([
    ['ra zomebia?', 'ka'],
    ['ramden dgeshi momitant?', 'ka'],
    ['how much is it?', 'en'],
]);

it('keeps every item of an order sent from the website, each with its own options', function () {
    [, $shop] = ownerWithShop();
    $gazelle = catalogProduct($shop, 'Adidas Gazelle კედი', 22330, [['43', 'ლურჯი', 2], ['44', 'ლურჯი', 2]]);
    $jacket = catalogProduct($shop, 'Calvin Klein ჯინსის ქურთუკი', 44900, [['M', 'ლურჯი', 2]]);
    $converse = catalogProduct($shop, 'Converse Chuck Taylor All Star მაღალი კედი', 15330, [['43', 'თეთრი', 1], ['44', 'თეთრი', 1]]);
    $message = implode("\n", [
        'გამარჯობა! მინდა შევუკვეთო:',
        '',
        '1. Adidas Gazelle კედი (ზომა: 43, ფერი: ლურჯი) × 1 — 223.30 ₾',
        "   https://shop.netlify.app/p/{$gazelle->id}-adidas-gazelle-kedi",
        '2. Calvin Klein ჯინსის ქურთუკი (ზომა: M, ფერი: ლურჯი) × 1 — 449 ₾',
        "   https://shop.netlify.app/p/{$jacket->id}-calvin-klein",
        '3. Converse Chuck Taylor All Star მაღალი კედი (ზომა: 44, ფერი: თეთრი) × 2 — 306.60 ₾',
        "   https://shop.netlify.app/p/{$converse->id}-converse",
        '',
        'სულ: 983.90 ₾',
        'ტელეფონი: 592159966',
    ]);

    $items = inShop($shop, fn () => app(SimulatedChatAnalyzer::class)->analyzeMessages([['author' => null, 'fromShop' => false, 'text' => $message, 'time' => null]]))->items;

    expect(array_map(fn (array $item): array => [$item['productId'], $item['size'], $item['color'], $item['quantity']], $items))->toBe([
        [$gazelle->id, '43', 'ლურჯი', 1],
        [$jacket->id, 'M', 'ლურჯი', 1],
        [$converse->id, '44', 'თეთრი', 2],
    ]);
});

it('reads several items typed in one message, each with its own size', function () {
    [, $shop] = ownerWithShop();
    $gazelle = catalogProduct($shop, 'Adidas Gazelle კედი', 22330, [['43', null, 2], ['M', null, 1]]);
    $jacket = catalogProduct($shop, 'Calvin Klein ჯინსის ქურთუკი', 44900, [['M', null, 2], ['43', null, 1]]);
    $converse = catalogProduct($shop, 'Converse Chuck Taylor მაღალი კედი', 15330, [['43', null, 1], ['44', null, 1]]);

    $items = analyze($shop, 'ანა: მინდა Adidas Gazelle ზომა 43, Calvin Klein ქურთუკი M და Converse 44')->items;

    expect(array_map(fn (array $item): array => [$item['productId'], $item['size']], $items))->toBe([
        [$gazelle->id, '43'],
        [$jacket->id, 'M'],
        [$converse->id, '44'],
    ]);
});
