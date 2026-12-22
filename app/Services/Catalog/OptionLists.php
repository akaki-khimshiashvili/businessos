<?php

namespace App\Services\Catalog;

use App\Enums\ShopType;
use App\Models\ProductVariant;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;

/**
 * The ready values of a product's two options (sizes, colors, volumes, materials…) for one shop, so nobody has to type
 * them: the product form offers them, and names that arrive from a file or a post ("black", "xl", "30ml") are saved as
 * the same value the form uses.
 *
 * Colors live in resources/data/colors.json, shared with the product form and the shop's website (the color dots).
 *
 * @phpstan-type OptionGroup array{label: string, values: list<string>}
 * @phpstan-type OptionList array{kind: string, open: bool, groups: list<OptionGroup>, used: list<string>}
 */
class OptionLists
{
    /** The most values a shop typed itself that are offered again. */
    private const MAX_USED = 60;

    /** Kinds of list with a color dot next to each name. */
    private const WITH_COLORS = ['color', 'shade'];

    /**
     * Words in an owner's own option name that say which list fits it.
     *
     * @var array<string, list<string>>
     */
    private const NAME_HINTS = [
        'shade' => ['shade', 'ელფერ', 'оттен'],
        'color' => ['color', 'colour', 'ფერ', 'цвет'],
        'size' => ['size', 'ზომ', 'размер'],
        'volume' => ['volume', 'მოცულობ', 'объем', 'объём'],
        'weight' => ['weight', 'წონ', 'вес'],
        'material' => ['material', 'მასალ', 'материал'],
        'flavor' => ['flavor', 'flavour', 'taste', 'გემო', 'вкус'],
        'model' => ['model', 'მოდელ', 'модел'],
    ];

    /** @var list<array{ka: string, en: string, also: list<string>, hex: string, fill?: string}>|null */
    private static ?array $colors = null;

    /** @var array<int, array<string, string>> Per option: spelling → the saved value */
    private array $known = [];

    public function __construct(private Shop $shop) {}

    /**
     * Both lists, for the product form.
     *
     * @return array{0: OptionList, 1: OptionList}
     */
    public function toArray(): array
    {
        return [$this->list(0), $this->list(1)];
    }

    /**
     * The value as the lists write it ("BLACK" and "черный" are "შავი" in a Georgian shop, "30ml" is "30 მლ").
     * A name that is not in the lists is kept as it is.
     */
    public function canonical(int $option, ?string $value): ?string
    {
        $value = $value === null ? '' : trim(preg_replace('/\s+/u', ' ', $value) ?? $value);

        return $value === '' ? null : ($this->known($option)[self::key($value)] ?? $value);
    }

    /**
     * The same, for a list of names; two spellings of one value become one.
     *
     * @param  list<string>  $values
     * @return list<string>
     */
    public function canonicalAll(int $option, array $values): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn (string $value): ?string => $this->canonical($option, $value), $values),
            fn (?string $value): bool => $value !== null,
        )));
    }

    /**
     * Whether a variant is this size and color, however either was spelled.
     */
    public function matches(ProductVariant $variant, ?string $size, ?string $color): bool
    {
        $same = fn (int $option, ?string $first, ?string $second): bool => mb_strtolower((string) $this->canonical($option, $first)) === mb_strtolower((string) $this->canonical($option, $second));

        return $same(0, $variant->size, $size) && $same(1, $variant->color, $color);
    }

    /**
     * Values with their units in the shop's language ("30 ml" → "30 მლ" in a Georgian shop).
     *
     * @param  list<string>  $values
     * @return list<string>
     */
    public static function localize(array $values, Shop $shop): array
    {
        if (! $shop->isGeorgian()) {
            return $values;
        }

        $units = ['ml' => 'მლ', 'l' => 'ლ', 'g' => 'გ', 'kg' => 'კგ', 'mm' => 'მმ', 'cm' => 'სმ', 'm' => 'მ', 'pcs' => 'ცალი', 'months' => 'თვე', 'years' => 'წელი'];

        return array_map(fn (string $value): string => preg_replace_callback('/(?<=\d )(ml|l|g|kg|mm|cm|m|pcs|months|years)$/', fn (array $match): string => $units[$match[1]], $value) ?? $value, $values);
    }

    /**
     * @return OptionList
     */
    private function list(int $option): array
    {
        $kind = $this->kind($option);
        $open = $this->isOpen($option, $kind);

        return [
            'kind' => $kind,
            'open' => $open,
            'groups' => $this->groups($option, $kind),
            'used' => $open ? $this->usedValues($option) : [],
        ];
    }

    /**
     * What an option is about: from the owner's own name for it, else from what the shop sells. "any" when it cannot be told.
     */
    private function kind(int $option): string
    {
        $custom = $this->shop->settings['option_labels'][$option] ?? null;

        if (is_string($custom) && trim($custom) !== '') {
            foreach (self::NAME_HINTS as $kind => $words) {
                foreach ($words as $word) {
                    if (str_contains(mb_strtolower($custom), $word)) {
                        return $kind;
                    }
                }
            }

            return 'custom';
        }

        return match ($this->shop->type()->optionLabels()[$option]) {
            'Size' => 'size',
            'Color' => 'color',
            'Volume' => 'volume',
            'Shade' => 'shade',
            'Material' => 'material',
            'Weight' => 'weight',
            'Flavor' => 'flavor',
            'Model' => 'model',
            default => 'any',
        };
    }

    /**
     * Colors and the sizes of clothes, shoes and jewelry are complete lists: picking is enough. Models, flavors and
     * the like never end, so there the owner may add a value of their own.
     */
    private function isOpen(int $option, string $kind): bool
    {
        if ($kind === 'color') {
            return false;
        }

        return ! ($option === 0 && $kind === 'size' && array_diff(
            array_map(fn (ShopType $type): string => $type->value, $this->sizedTypes()),
            [ShopType::Clothing->value, ShopType::Shoes->value, ShopType::Jewelry->value],
        ) === []);
    }

    /**
     * The kinds of goods whose first-option values are offered.
     *
     * @return list<ShopType>
     */
    private function sizedTypes(): array
    {
        $types = $this->shop->kinds();

        return $types === [ShopType::Other] ? [ShopType::Clothing, ShopType::Shoes] : $types;
    }

    /**
     * @return list<OptionGroup>
     */
    private function groups(int $option, string $kind): array
    {
        $sources = match ($kind) {
            'color', 'custom' => [],
            'size' => $option === 0 ? array_map($this->firstOptionGroups(...), $this->sizedTypes()) : [$this->firstOptionGroups(ShopType::Clothing)],
            'any' => array_map($this->firstOptionGroups(...), [ShopType::Clothing, ShopType::Shoes, ShopType::Jewelry, ShopType::Home, ShopType::Cosmetics, ShopType::Food, ShopType::Electronics]),
            'volume' => [$this->firstOptionGroups(ShopType::Cosmetics)],
            'weight' => [$this->firstOptionGroups(ShopType::Food)],
            'model' => [$this->firstOptionGroups(ShopType::Electronics)],
            default => [$this->secondOptionGroups($kind)],
        };

        // Several kinds of goods may bring the same heading ("Weight" of creams and of honey): one group, each value once.
        $merged = [];

        foreach ($sources as $groups) {
            foreach ($groups as $label => $values) {
                $merged[$label] = array_values(array_unique([...($merged[$label] ?? []), ...self::localize($values, $this->shop)]));
            }
        }

        return array_map(fn (string $label, array $values): array => ['label' => __($label), 'values' => $values], array_keys($merged), array_values($merged));
    }

    /**
     * Heading (translation key) → values.
     *
     * @return array<string, list<string>>
     */
    private function firstOptionGroups(ShopType $type): array
    {
        $numbers = fn (float $from, float $to, float $step = 1): array => array_map(fn (float $number): string => (string) $number, range($from, $to, $step));
        $with = fn (string $unit, array $values): array => array_map(fn (int|float|string $value): string => "{$value} {$unit}", $values);
        $oneSize = $this->word('ერთი ზომა', 'One size');

        return match ($type) {
            ShopType::Clothing => [
                'Clothing sizes' => ['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', '3XL', '4XL', '5XL', 'S/M', 'M/L', 'L/XL', $oneSize],
                'European sizes' => $numbers(32, 60, 2),
                'Jeans (waist)' => $numbers(24, 42),
                'Children by height, cm' => ['50', '56', '62', '68', '74', '80', '86', '92', '98', '104', '110', '116', '122', '128', '134', '140', '146', '152', '158', '164'],
                'Children by age' => [...$with('months', ['0-3', '3-6', '6-9', '9-12', '12-18', '18-24']), ...$with('years', ['2-3', '3-4', '4-5', '5-6', '6-7', '7-8', '8-9', '9-10', '11-12', '13-14'])],
                'Bras' => ['65B', '65C', '65D', '70A', '70B', '70C', '70D', '75A', '75B', '75C', '75D', '80A', '80B', '80C', '80D', '85B', '85C', '85D', '90B', '90C', '90D'],
            ],
            ShopType::Shoes => [
                'Shoe sizes' => $numbers(35, 48),
                'Half sizes' => $numbers(35.5, 46.5),
                "Children's shoes" => $numbers(16, 34),
            ],
            ShopType::Jewelry => [
                'Rings' => $numbers(14, 23, 0.5),
                'Chains and necklaces' => $with('cm', [35, 38, 40, 42, 45, 50, 55, 60, 65, 70]),
                'Bracelets' => $with('cm', [15, 16, 17, 18, 19, 20, 21, 22]),
                'Other' => [$oneSize, $this->word('რეგულირებადი', 'Adjustable')],
            ],
            ShopType::Home => [
                'General' => [$this->word('პატარა', 'Small'), $this->word('საშუალო', 'Medium'), $this->word('დიდი', 'Large')],
                'Bedding, cm' => ['90×200', '120×200', '140×200', '150×200', '160×200', '180×200', '200×200', '200×220', '220×240'],
                'Pillows, cm' => ['40×40', '45×45', '50×50', '50×70', '60×60', '70×70'],
                'Towels, cm' => ['30×50', '50×90', '70×140', '100×150'],
                'Rugs, cm' => ['60×90', '80×150', '120×170', '160×230', '200×290', '200×300'],
                'Frames, cm' => ['10×15', '13×18', '15×20', '20×30', '30×40', '40×50', '50×70'],
            ],
            ShopType::Cosmetics => [
                'Volume' => [...$with('ml', [3, 5, 7, 10, 15, 20, 30, 40, 50, 60, 75, 80, 90, 100, 125, 150, 200, 250, 300, 400, 500, 750]), '1 l'],
                'Weight' => $with('g', [3, 5, 10, 15, 30, 50, 75, 100, 150, 200, 250, 300, 500]),
            ],
            ShopType::Food => [
                'Weight' => [...$with('g', [50, 100, 150, 200, 250, 300, 350, 400, 450, 500, 700, 750, 800]), ...$with('kg', [1, 1.5, 2, 2.5, 3, 5, 10])],
                'Volume' => [...$with('ml', [100, 200, 250, 330, 500, 750]), ...$with('l', [1, 1.5, 2, 3, 5])],
                'Pieces' => $with('pcs', [1, 2, 4, 6, 8, 9, 10, 12, 16, 20, 24]),
            ],
            ShopType::Electronics => [
                'Memory' => ['32 GB', '64 GB', '128 GB', '256 GB', '512 GB', '1 TB', '2 TB'],
                'iPhone' => ['iPhone 11', 'iPhone 12', 'iPhone 12 Pro', 'iPhone 12 Pro Max', 'iPhone 13', 'iPhone 13 Pro', 'iPhone 13 Pro Max', 'iPhone 14', 'iPhone 14 Plus', 'iPhone 14 Pro', 'iPhone 14 Pro Max', 'iPhone 15', 'iPhone 15 Plus', 'iPhone 15 Pro', 'iPhone 15 Pro Max', 'iPhone 16', 'iPhone 16 Plus', 'iPhone 16 Pro', 'iPhone 16 Pro Max', 'iPhone 17', 'iPhone Air', 'iPhone 17 Pro', 'iPhone 17 Pro Max'],
                'Samsung' => ['Galaxy S23', 'Galaxy S23 Ultra', 'Galaxy S24', 'Galaxy S24 Ultra', 'Galaxy S25', 'Galaxy S25 Ultra', 'Galaxy A15', 'Galaxy A25', 'Galaxy A35', 'Galaxy A55'],
                'Watches' => $with('mm', [38, 40, 41, 42, 44, 45, 46, 49]),
                'Cable length' => $with('m', [0.5, 1, 1.5, 2, 3, 5]),
            ],
            ShopType::Other => [],
        };
    }

    /**
     * @return array<string, list<string>>
     */
    private function secondOptionGroups(string $kind): array
    {
        $words = fn (array $pairs): array => array_map(fn (array $pair): string => $this->word($pair[0], $pair[1]), $pairs);

        return match ($kind) {
            'shade' => [
                'Skin tones' => $words([['ძალიან ღია ტონი', 'Fair'], ['ღია ტონი', 'Light'], ['საშუალო ტონი', 'Medium'], ['მუქი ტონი', 'Tan'], ['ძალიან მუქი ტონი', 'Deep']]),
                'Shade number' => ['01', '02', '03', '04', '05', '06', '07', '08', '09', '10', '11', '12'],
            ],
            'material' => [
                'Metals' => $words([['ოქრო 585', 'Gold 585'], ['ოქრო 750', 'Gold 750'], ['თეთრი ოქრო', 'White gold'], ['ვარდისფერი ოქრო', 'Rose gold'], ['ვერცხლი 925', 'Silver 925'], ['მოოქროვილი', 'Gold plated'], ['მოვერცხლილი', 'Silver plated'], ['უჟანგავი ფოლადი', 'Stainless steel'], ['ტიტანი', 'Titanium'], ['პლატინა', 'Platinum'], ['სპილენძი', 'Copper'], ['თითბერი', 'Brass'], ['ბიჟუტერია', 'Fashion jewelry']]),
                'Stones and other' => $words([['ბრილიანტი', 'Diamond'], ['ცირკონი', 'Zirconia'], ['მარგალიტი', 'Pearl'], ['ბუნებრივი ქვა', 'Natural stone'], ['მძივი', 'Beads'], ['მინანქარი', 'Enamel'], ['ტყავი', 'Leather'], ['ხე', 'Wood'], ['მინა', 'Glass'], ['კერამიკა', 'Ceramic'], ['ბამბა', 'Cotton'], ['სელი', 'Linen'], ['აბრეშუმი', 'Silk'], ['შალი', 'Wool']]),
            ],
            'flavor' => [
                'Sweet' => $words([['ვანილი', 'Vanilla'], ['შოკოლადი', 'Chocolate'], ['რძიანი შოკოლადი', 'Milk chocolate'], ['მწარე შოკოლადი', 'Dark chocolate'], ['თეთრი შოკოლადი', 'White chocolate'], ['კარამელი', 'Caramel'], ['მარილიანი კარამელი', 'Salted caramel'], ['ყავა', 'Coffee'], ['თაფლი', 'Honey'], ['ქოქოსი', 'Coconut']]),
                'Fruits and berries' => $words([['მარწყვი', 'Strawberry'], ['ჟოლო', 'Raspberry'], ['ალუბალი', 'Cherry'], ['მოცვი', 'Blueberry'], ['მაყვალი', 'Blackberry'], ['ბანანი', 'Banana'], ['ლიმონი', 'Lemon'], ['ფორთოხალი', 'Orange'], ['ვაშლი', 'Apple'], ['მსხალი', 'Pear'], ['ატამი', 'Peach'], ['ყურძენი', 'Grape'], ['ბროწეული', 'Pomegranate'], ['ლეღვი', 'Fig'], ['მანგო', 'Mango']]),
                'Nuts and spices' => $words([['თხილი', 'Hazelnut'], ['ნიგოზი', 'Walnut'], ['ნუში', 'Almond'], ['ფისტა', 'Pistachio'], ['მიწისთხილი', 'Peanut'], ['დარიჩინი', 'Cinnamon'], ['პიტნა', 'Mint'], ['ჯანჯაფილი', 'Ginger']]),
                'Other' => $words([['კლასიკური', 'Classic'], ['უშაქრო', 'Sugar free'], ['ცხარე', 'Spicy'], ['მარილიანი', 'Salty'], ['ასორტი', 'Assorted']]),
            ],
            default => [],
        };
    }

    /**
     * Values the shop typed itself before, offered again so the same one is never spelled twice.
     *
     * @return list<string>
     */
    private function usedValues(int $option): array
    {
        $known = array_flip($this->known($option));
        $column = $option === 0 ? 'size' : 'color';

        return ProductVariant::query()
            ->withoutGlobalScope(ShopScope::class)
            ->where('shop_id', $this->shop->id)
            ->whereNotNull($column)
            ->distinct()
            ->orderBy($column)
            ->limit(500)
            ->pluck($column)
            ->map(fn (string $value): string => (string) $this->canonical($option, $value))
            ->reject(fn (string $value): bool => $value === '' || isset($known[$value]))
            ->unique()
            ->take(self::MAX_USED)
            ->values()
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function known(int $option): array
    {
        if (isset($this->known[$option])) {
            return $this->known[$option];
        }

        $kind = $this->kind($option);
        $known = [];

        foreach ($this->groups($option, $kind) as $group) {
            foreach ($group['values'] as $value) {
                $known[self::key($value)] ??= $value;
            }
        }

        if ($kind === 'size' || $kind === 'any') {
            foreach (['2XS' => 'XXS', '2XL' => 'XXL', 'XXXL' => '3XL', 'XXXXL' => '4XL', 'XXXXXL' => '5XL', 'One size' => $this->word('ერთი ზომა', 'One size'), 'OS' => $this->word('ერთი ზომა', 'One size')] as $spelling => $value) {
                if (isset($known[self::key($value)])) {
                    $known[self::key($spelling)] ??= $value;
                }
            }
        }

        if (in_array($kind, self::WITH_COLORS, true)) {
            foreach (self::colors() as $color) {
                foreach ([$color['ka'], $color['en'], ...$color['also']] as $name) {
                    $known[self::key($name)] ??= $this->word($color['ka'], $color['en']);
                }
            }
        }

        return $this->known[$option] = $known;
    }

    /**
     * One spelling for comparing: case, spaces, dashes, decimal commas and the language of units do not matter.
     */
    private static function key(string $value): string
    {
        $value = str_replace(['ё', '–', '—', ','], ['е', '-', '-', '.'], mb_strtolower(trim($value)));
        $value = preg_replace('/(?<=\d)\s*[x×х*]\s*(?=\d)/u', '×', $value) ?? $value;
        $value = preg_replace('/(?<=\p{L})[\s-]+(?=\p{L})/u', ' ', $value) ?? $value;

        return preg_replace_callback('/(?<=\d)\s*(ml|мл|მლ|kg|кг|კგ|gr|გრ|g|г|გ|mm|мм|მმ|cm|см|სმ|l|л|ლ|gb|гб|გბ|tb|m|м|მ)\.?$/u', fn (array $match): string => ' '.match ($match[1]) {
            'мл', 'მლ' => 'ml',
            'кг', 'კგ' => 'kg',
            'gr', 'გრ', 'г', 'გ' => 'g',
            'мм', 'მმ' => 'mm',
            'см', 'სმ' => 'cm',
            'л', 'ლ' => 'l',
            'гб', 'გბ' => 'gb',
            'м', 'მ' => 'm',
            default => $match[1],
        }, $value) ?? $value;
    }

    /**
     * Values are saved in the language the shop's buyers read.
     */
    private function word(string $georgian, string $english): string
    {
        return $this->shop->isGeorgian() ? $georgian : $english;
    }

    /**
     * @return list<array{ka: string, en: string, also: list<string>, hex: string, fill?: string}>
     */
    private static function colors(): array
    {
        return self::$colors ??= json_decode((string) file_get_contents(resource_path('data/colors.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
