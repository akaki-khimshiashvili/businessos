<?php

namespace App\Services\Comments;

use App\Models\Product;
use App\Services\Website\Transliterator;
use Illuminate\Support\Collection;

/**
 * Whether every word of a comment is one the ready answers were made for. A comment with any other word in it ("how much
 * is the bag?" under a dress, a joke about the price, a misspelling) may mean something else, so it gets no automatic
 * answer: the team reads it.
 *
 * Only add words that cannot change what "price?", "sizes?" and the like ask for: no colors, no other goods, no "not".
 */
class UnderstoodComment
{
    /** Georgian words, the endings they may have after a "|". Latin letters are recognised by themselves. */
    private const GEORGIAN = [
        // Price
        'ფას|ი ის ია ს ები ებს ებია ად ში ით', 'ღირს', 'ღირდეს', 'ღირებულებ|ა ას აა', 'ჯდება', 'დაჯდება', 'დამიჯდება', 'რამდენ|ი ია ად', 'ლარ|ი ია ად', 'თანხ|ა აა', 'იყიდება', 'ყიდით', 'ფასდაკლებ|ით ული',
        // Size and which one
        'ზომ|ა ას აა ები ებია ებს ებში ის აში ებით', 'იანი', 'სმ', 'მმ', 'მლ', 'გბ', 'ტბ', 'კგ', 'გრ', 'გრამ|ი ია იანი', 'კილო|ა', 'ლიტრ|ი ია', 'სანტიმეტრ|ი ია', 'წონ|ა ის აა', 'კაც|ზე ზეა ი იანი', 'სიგრძ|ე ეა', 'სიგან|ე ეა', 'სიმაღლ|ე ეა',
        'გაბარიტ|ი ები ებია', 'მოცულობ|ა აა', 'ტონ|ი ები ებია', 'მოდელ|ი ია ები ებია', 'მეხსიერებ|ა აა', 'დიუმ|ი ია იანი',
        // Product details
        'ორიგინალ|ი ია', 'ხარისხ|ი ია ის', 'მასალ|ა აა ის ისაა', 'რისგან', 'რისგანაა', 'აღწერა', 'სინჯ|ი ია ის', 'კარატ|ი ია', 'შემადგენლობა', 'ინგრედიენტებ|ი ია', 'შიგთავს|ი ია', 'გარანტი|ა აა ით', 'მახასიათებლებ|ი ია', 'აწყობ|ა ით',
        // Availability
        'გაქვთ', 'გაქვს', 'გექნებათ', 'აქვს', 'არის', 'არი', 'იქნება', 'იყოს', 'მარაგ|ში შია ი', 'დარჩა', 'დარჩენილი', 'დაგრჩათ', 'კიდევ', 'კიდე', 'ისევ', 'ჯერ',
        // Delivery
        'მიტან|ა ის ას აა ით', 'მოტან|ა ის ას', 'მიწოდებ|ა ის ას აა ით', 'კურიერ|ი ის ით', 'გზავნით', 'აგზავნით', 'იგზავნება', 'გაგზავნა', 'გამოგზავნა', 'გამომიგზავნით', 'მოგაქვთ', 'მოიტანთ', 'უფასო|ა დ', 'შედის', 'ითვლება',
        'რეგიონ|ი ში შიც ებში ებშიც', 'ქალაქ|ში ებში', 'რაიონ|ში ებში',
        'თბილის|ი ში შიც', 'ბათუმ|ი ში შიც', 'ქუთაის|ი ში შიც', 'რუსთავ|ი ში შიც', 'გორ|ი ში შიც', 'ზუგდიდ|ი ში შიც', 'ფოთ|ი ში შიც', 'თელავ|ი ში შიც', 'ახალციხე|ში', 'ქობულეთ|ი ში', 'ოზურგეთ|ი ში', 'სამტრედია|ში', 'ხაშურ|ი ში',
        'სენაკ|ი ში', 'ზესტაფონ|ი ში', 'მარნეულ|ი ში', 'ბორჯომ|ი ში', 'მცხეთა|ში', 'კასპ|ი ში', 'გურჯაან|ი ში', 'საგარეჯო|ში', 'ლაგოდეხ|ი ში', 'ყვარელ|ი ში', 'სიღნაღ|ი ში', 'ჭიათურა|ში', 'წყალტუბო|ში', 'მესტია|ში', 'ამბროლაურ|ი ში',
        'ახალქალაქ|ი ში', 'ბოლნის|ი ში', 'გარდაბან|ი ში', 'ლანჩხუთ|ი ში', 'კახეთ|ი ში', 'იმერეთ|ი ში', 'აჭარა|ში', 'გურია|ში', 'სამეგრელო|ში', 'სვანეთ|ი ში',
        // Payment
        'გადახდ|ა ის ას', 'გადავიხადო', 'გადავიხდი', 'ბარათ|ი ით', 'ნაღდ|ი ით', 'ფულ|ი ით', 'გადარიცხვ|ა ით', 'განვადებ|ა ით აც აა', 'განაწილებ|ა ით', 'ადგილზე', 'ანგარიშ|ი ზე',
        // Wants to buy
        'მინდა', 'მსურს', 'მაინტერესებს', 'ვიყიდი', 'ვიყიდო', 'ყიდვა', 'შეძენა', 'შევიძინო', 'შევიძენ', 'შევუკვეთო', 'შევუკვეთავ', 'შეკვეთა', 'ავიღებ', 'ავიღო', 'დავიმატო',
        // Around them
        'რა', 'რას', 'რაა', 'როგორ', 'როგორი', 'როგორია', 'რომელი', 'რომელ', 'რანაირად', 'თუ', 'და', 'ან', 'ასევე', 'თან', 'ამ', 'ეს', 'ესე', 'ესენი', 'ამის', 'ამას', 'მაგის', 'ის', 'იმ', 'ხო', 'კი', 'აქ', 'დღეს', 'ახლა',
        'შეიძლება', 'შესაძლებელია', 'შემიძლია', 'შეგიძლიათ', 'მითხარით', 'მითხრათ', 'მეტყვით', 'მომწერეთ', 'მომწერე', 'მომწეროთ', 'მიწერეთ', 'შენი', 'ჭირიმე', 'მწერეთ', 'დამიწერეთ', 'დაწერეთ', 'მაცნობეთ', 'პირადში', 'პირადად', 'დირექტში', 'დმ', 'ინბოქსში', 'ჩატში',
        'გთხოვთ', 'თხოვთ', 'გამარჯობა', 'გაუმარჯოს', 'სალამი', 'მოგესალმებით', 'მადლობა', 'გმადლობთ', 'წინასწარ', 'დიდი', 'ბოდიში', 'უკაცრავად', 'დილა', 'საღამო', 'მშვიდობისა',
        'ლამაზ|ი ია', 'ულამაზეს|ი ია', 'მაგარ|ი ია', 'კარგ|ი ია', 'საუკეთესო|ა', 'ძალიან', 'ძაან', 'მომეწონა', 'მომწონს', 'ვაუ',
    ];

    private const ENGLISH = 'hi hello hey good morning evening please pls plz thanks thank you beautiful nice lovely gorgeous love wow so very a an the this that these it its is are am be do does did can could would will may i we me my u ur your us in on of for to by and or also with how what whats which where much many any there'
        .' price prices cost costs gel lari size sizes dimensions length width height weight volume shade shades model storage memory gb tb ml cm mm kg inch inches small medium large available stock still left have has got more'
        .' original quality material karat carat ingredients filling warranty specs assembly'
        .' delivery deliver delivers ship ships shipping free courier fee tbilisi batumi kutaisi rustavi georgia region regions'
        .' pay payment card cash transfer installment installments instalment instalments'
        .' want need buy order get purchase interested know tell send dm pm inbox info';

    private const RUSSIAN = 'привет здравствуйте добрый день вечер пожалуйста спасибо подскажите скажите напишите в лс директ личку а и или это эта этот эту такая такой такую такое как какая какой какие какую какова можно ли есть у вас мне я хочу очень красиво красивая красивое красота'
        .' цена цену цены почем почём сколько стоит стоимость лари размер размеры размера размере наличии наличие ещё еще остались осталось длина ширина высота вес объем объём модель гб мл см мм кг'
        .' оригинал качество материал проба состав начинка гарантия характеристики доставка доставку доставки доставляете бесплатная бесплатно курьер тбилиси батуми кутаиси по грузии на'
        .' оплата оплатить картой наличными переводом рассрочка рассрочку заказать купить приобрести оформить заказ интересует';

    private const SIZES = 'xs s m l xl xxl xxxl';

    /** Laughing, rolling eyes, angry, clowns: not meant as asked. */
    private const NOT_SERIOUS = '/[😂🤣🙄😡😠🤬🤡🤮🤢👎💩😒😤🤦🤥🖕😏🤨😆😹]/u';

    private const UNITS = '(?:მლ|გბ|ტბ|კგ|გრ|სმ|მმ|კილო|გრამ|ლიტრ|კაც|დიუმ|ml|gb|tb|kg|gr?|cm|mm|kilo|gram|kac|мл|гб|тб|кг|гр?|см|мм)';

    private const MONEY = '(?:ლარ|₾|gel|lar|лари)';

    /** @var array<string, true>|null */
    private static ?array $known = null;

    /**
     * @param  Collection<int, Product>  $products  What the post shows
     * @param  list<string>  $words  The words that call the answers about to be sent
     * @param  bool  $asksPrice  The price is about to be sent: it is for one, in any size
     */
    public function isWhole(string $comment, Collection $products, array $words, bool $asksPrice): bool
    {
        // Whoever else is mentioned was looked at before: what is left is the shop itself.
        $comment = (string) preg_replace('/(?<![\w.])@[\w.]+/u', ' ', mb_strtolower($comment));

        if (preg_match(self::NOT_SERIOUS, $comment) === 1) {
            return false;
        }

        if ($asksPrice && ! $this->numbersFitPrice($comment, $products)) {
            return false;
        }

        $names = $this->nameWords($products);
        $words = array_filter(array_map(fn (string $word): string => trim(mb_strtolower($word)), $words), fn (string $word): bool => preg_match('/^[\p{L}\p{N}]+$/u', $word) === 1 && mb_strlen($word) > 2);
        preg_match_all('/\p{L}+|\p{N}+/u', $comment, $tokens);

        return array_all($tokens[0], fn (string $token): bool => preg_match('/^\p{N}{1,4}$/u', $token) === 1
            || isset(self::known()[self::plain($token)])
            || array_any($words, fn (string $word): bool => str_starts_with($token, $word))
            || $this->isName(self::plain($token), $names));
    }

    /**
     * "How much are 2 kilos?" is not the price of one; "how much is the 38?" and "is it 120 lari?" are.
     *
     * @param  Collection<int, Product>  $products
     */
    private function numbersFitPrice(string $comment, Collection $products): bool
    {
        if (preg_match('/\p{N}\s*'.self::UNITS.'/u', $comment) === 1) {
            return false;
        }

        $sizes = $products->flatMap(fn (Product $product): array => $product->variants->pluck('size')->filter()->map(fn (mixed $size): string => mb_strtolower((string) $size))->all());
        preg_match_all('/(?<!\p{N})\p{N}+(?!\p{N}|\s*'.self::MONEY.')/u', $comment, $numbers);

        return array_all($numbers[0], fn (string $number): bool => $sizes->contains($number));
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return list<string>
     */
    private function nameWords(Collection $products): array
    {
        preg_match_all('/\p{L}{3,}/u', mb_strtolower($products->map(fn (Product $product): string => $product->name.' '.$product->name_en)->implode(' ')), $words);

        return array_values(array_unique(array_map(self::plain(...), $words[0])));
    }

    /**
     * The name with another ending: "კაბის" for "კაბა".
     *
     * @param  list<string>  $names
     */
    private function isName(string $token, array $names): bool
    {
        return array_any($names, function (string $name) use ($token): bool {
            $stem = mb_strlen($name) > 3 ? (string) preg_replace('/[aeiou]$/', '', $name) : $name;

            return $token === $name || (mb_strlen($stem) > 2 && preg_match('/^'.preg_quote($stem, '/').'(?:[aeiou]|is|as|ia|aa|ebi|ebis|ebia)?$/u', $token) === 1);
        });
    }

    /**
     * @return array<string, true>
     */
    private static function known(): array
    {
        if (self::$known !== null) {
            return self::$known;
        }

        $words = explode(' ', implode(' ', [self::ENGLISH, self::RUSSIAN, self::SIZES]));

        foreach (self::GEORGIAN as $entry) {
            [$stem, $endings] = [...explode('|', $entry), ''];
            $words[] = $stem;

            foreach (array_filter(explode(' ', $endings)) as $ending) {
                $words[] = $stem.$ending;
            }
        }

        return self::$known = array_fill_keys(array_map(self::plain(...), $words), true);
    }

    /**
     * One spelling for Georgian letters and every way people type them in Latin ones (fasi, pasi, phasi), without
     * stretched letters ("ფასიიი"). Latin words go through it on both sides, so they still match themselves.
     */
    private static function plain(string $word): string
    {
        $word = mb_strtolower(preg_match('/\p{Georgian}/u', $word) === 1 ? Transliterator::latin($word) : $word);
        $word = strtr($word, ['sh' => 's', 'ch' => 'c', 'ts' => 'c', 'tz' => 'c', 'dz' => 'z', 'zh' => 'j', 'gh' => 'g', 'kh' => 'x', 'ph' => 'p', 'th' => 't', 'w' => 'c', 'f' => 'p', 'q' => 'k', 'y' => 'k', 'h' => 'x', "'" => '']);

        return (string) preg_replace('/(\p{L})\1+/u', '$1', $word);
    }
}
