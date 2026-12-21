<?php

namespace App\Services\Catalog;

use App\Enums\ShopType;
use App\Models\Shop;
use Illuminate\Support\Facades\DB;

/**
 * Works out what a shop sells from its own catalog, so nobody has to pick it: product names
 * (Georgian, English and Russian word stems) and option values ("XL", "42", "50 ml", "500 g", "128 GB").
 *
 * Each product votes for the kinds of goods it looks like; a kind wins only when it clearly dominates.
 * A mixed or unrecognisable catalog gets no type, which means the neutral option names.
 *
 * Unless the owner has picked a type themselves, the result is stored on the shop
 * and refreshed whenever the catalog changes.
 */
class ShopTypeDetector
{
    /** Newest products considered; enough to know the shop, cheap to read. */
    private const SAMPLE = 400;

    /** Share of all votes the leading kind needs. */
    private const DOMINANCE = 0.5;

    /** Share of all votes a kind needs to count as something the shop sells (a shop of dresses and shoes sells both). */
    private const MIN_SHARE = 0.2;

    /** Most kinds a shop is shown as selling. */
    private const MAX_KINDS = 4;

    /**
     * Word stems matched at the start of a word, so plurals and case endings still match ("კაბ" → "კაბები", "платье" → "платья").
     *
     * @var array<string, list<string>>
     */
    private const STEMS = [
        'clothing' => [
            'კაბ', 'მაისურ', 'ჟაკეტ', 'პალტო', 'შარვალ', 'ჯინს', 'ქურთუკ', 'სვიტერ', 'ბლუზ', 'ქვედაბოლო', 'პერანგ', 'ჰუდ', 'ხალათ', 'კოსტიუმ', 'ტოპ', 'ლეგინს', 'პიჯაკ', 'ჟილეტ', 'ტრიკოტაჟ', 'კომბინეზონ', 'საცურაო',
            'dress', 'shirt', 't-shirt', 'tshirt', 'tee', 'jacket', 'coat', 'pants', 'trouser', 'jeans', 'sweater', 'hoodie', 'blouse', 'skirt', 'top', 'cardigan', 'blazer', 'legging', 'shorts', 'jumpsuit', 'swimsuit', 'vest',
            'плать', 'футболк', 'куртк', 'брюк', 'джинс', 'свитер', 'рубашк', 'юбк', 'пальто', 'худи', 'блузк', 'пиджак', 'кофт', 'шорт', 'костюм',
        ],
        'shoes' => [
            'ფეხსაცმ', 'კედი', 'კედებ', 'ბოტას', 'ჩექმ', 'სანდალ', 'ფოსტალ', 'ქუსლ', 'მოკასინ', 'ბათინკ',
            'sneaker', 'shoe', 'boot', 'sandal', 'heel', 'loafer', 'slipper', 'trainer', 'moccasin', 'flip-flop',
            'кроссовк', 'ботин', 'туфл', 'сапог', 'сандал', 'кед', 'тапоч', 'лофер',
        ],
        'cosmetics' => [
            'კრემ', 'სუნამო', 'პომად', 'შამპუნ', 'ტუშ', 'ლოსიონ', 'სერუმ', 'ტონალ', 'ფრჩხილ', 'პუდრ', 'კონდიციონერ', 'სკრაბ', 'შხაპის გელ', 'პარფიუმ', 'დეზოდორანტ', 'ტუალეტის წყალ',
            'face cream', 'hand cream', 'body cream', 'eye cream', 'night cream', 'perfume', 'parfum', 'fragrance', 'cologne', 'lipstick', 'lip gloss', 'serum', 'shampoo', 'conditioner', 'mascara', 'lotion', 'eau de', 'foundation', 'concealer', 'powder', 'nail polish', 'scrub', 'deodorant', 'toner', 'moisturi',
            'крем', 'духи', 'парфюм', 'помад', 'сыворотк', 'шампун', 'туш', 'лосьон', 'тональн', 'пудр', 'лак для', 'скраб', 'дезодорант',
        ],
        'jewelry' => [
            'ბეჭედ', 'ბეჭდ', 'საყურე', 'ყელსაბამ', 'სამაჯურ', 'ოქრო', 'ვერცხლ', 'კულონ', 'ბრილიანტ', 'ძეწკვ', 'სამკაულ',
            'ring', 'earring', 'necklace', 'bracelet', 'pendant', 'jewel', 'chain', 'brooch', 'anklet',
            'кольц', 'серьг', 'ожерель', 'браслет', 'кулон', 'цепочк', 'украшени',
        ],
        'electronics' => [
            'ტელეფონ', 'ყურსასმენ', 'დამტენ', 'ქეის', 'ლეპტოპ', 'ნოუთბუქ', 'კაბელ', 'პლანშეტ', 'სმარტ', 'კლავიატურ', 'მაუს', 'დინამიკ', 'პაუერბანკ',
            'phone', 'iphone', 'samsung', 'xiaomi', 'charger', 'headphone', 'earbud', 'airpods', 'cable', 'case', 'laptop', 'tablet', 'ipad', 'smartwatch', 'keyboard', 'mouse', 'speaker', 'power bank', 'powerbank', 'usb', 'adapter',
            'телефон', 'наушник', 'зарядк', 'чехол', 'кабел', 'ноутбук', 'планшет', 'клавиатур', 'колонк', 'смарт',
        ],
        'food' => [
            'თაფლ', 'ტორტ', 'ნამცხვ', 'შოკოლად', 'ყავ', 'ჩაი', 'ჩირ', 'ღვინ', 'ყველ', 'ხაჭაპურ', 'ჩურჩხელ', 'მურაბ', 'ტკბილეულ', 'ნაყინ', 'კანფეტ', 'პური', 'ზეთ', 'სუნელ',
            'honey', 'cake', 'chocolate', 'coffee', 'green tea', 'black tea', 'herbal tea', 'tea bag', 'cookie', 'wine', 'cheese', 'candy', 'jam', 'biscuit', 'brownie', 'macaron', 'bread', 'spice', 'olive oil',
            'мёд', 'мед', 'торт', 'шоколад', 'кофе', 'чай', 'печень', 'вино', 'сыр', 'конфет', 'варень', 'хлеб', 'пирож',
        ],
        'home' => [
            'სანთელ', 'ლამპ', 'ბალიშ', 'ვაზ', 'თეფშ', 'ჭიქ', 'ფარდ', 'ხალიჩ', 'პლედ', 'საბან', 'თეთრეულ', 'სარკ', 'ჩარჩო', 'ქოთან', 'სკამ', 'მაგიდ', 'დეკორ', 'პირსახოც',
            'candle', 'lamp', 'pillow', 'cushion', 'vase', 'plate', 'mug', 'cup', 'curtain', 'rug', 'carpet', 'blanket', 'duvet', 'bedding', 'mirror', 'frame', 'towel', 'chair', 'table', 'decor', 'planter',
            'свеч', 'ламп', 'подушк', 'ваз', 'тарелк', 'кружк', 'штор', 'ковер', 'ковёр', 'плед', 'одеял', 'зеркал', 'рамк', 'полотенц', 'декор',
        ],
    ];

    /**
     * The kind of goods the catalog points to, or null when it is empty or unclear. A catalog of several kinds counts
     * as one when they call a product's options the same (dresses and shoes are both size and color); the leading kind is returned.
     */
    public function detect(Shop $shop): ?ShopType
    {
        $votes = $this->votes($shop);

        if ($votes === []) {
            return null;
        }

        $leader = array_key_first($votes);
        $total = array_sum($votes);

        if ($votes[$leader] / $total >= self::DOMINANCE) {
            return ShopType::from($leader);
        }

        $kinds = $this->kindsFrom($votes);
        $labels = array_unique(array_map(fn (ShopType $kind): string => implode('/', $kind->optionLabels()), $kinds));

        return count($kinds) > 1 && count($labels) === 1 ? $kinds[0] : null;
    }

    /**
     * Every kind of goods the catalog clearly contains, most products first (empty for an empty catalog).
     *
     * @return list<ShopType>
     */
    public function kinds(Shop $shop): array
    {
        return $this->kindsFrom($this->votes($shop));
    }

    /**
     * @param  array<string, float>  $votes  Highest first.
     * @return list<ShopType>
     */
    private function kindsFrom(array $votes): array
    {
        $total = array_sum($votes);

        if ($total <= 0) {
            return [];
        }

        $kinds = [];

        foreach ($votes as $kind => $count) {
            if ($count / $total >= self::MIN_SHARE && count($kinds) < self::MAX_KINDS) {
                $kinds[] = ShopType::from($kind);
            }
        }

        return $kinds;
    }

    /**
     * What the newest products vote for, kinds with at least one vote only, highest first.
     *
     * @return array<string, float>
     */
    private function votes(Shop $shop): array
    {
        $products = DB::table('products')
            ->where('shop_id', $shop->id)
            ->latest('id')
            ->limit(self::SAMPLE)
            ->pluck('name', 'id');

        if ($products->isEmpty()) {
            return [];
        }

        $values = DB::table('product_variants')
            ->where('shop_id', $shop->id)
            ->whereIn('product_id', $products->keys())
            ->get(['product_id', 'size'])
            ->groupBy('product_id');

        $votes = array_fill_keys(array_keys(self::STEMS), 0.0);

        foreach ($products as $id => $name) {
            $sizes = $values->get($id)?->pluck('size')->filter()->all() ?? [];

            foreach ($this->kindsOf((string) $name, $sizes) as $kind => $weight) {
                $votes[$kind] += $weight;
            }
        }

        arsort($votes);

        return array_filter($votes, fn (float $count): bool => $count > 0);
    }

    /**
     * Store the detected type on the shop, unless the owner picked one themselves.
     */
    public function refresh(Shop $shop): void
    {
        if ($shop->hasManualType()) {
            return;
        }

        $detected = $this->detect($shop)?->value;
        $types = array_map(fn (ShopType $kind): string => $kind->value, $this->kinds($shop));
        $settings = $shop->settings ?? [];

        if (($settings['type'] ?? null) === $detected && ($settings['types'] ?? null) === $types) {
            return;
        }

        $shop->forceFill(['settings' => [...$settings, 'type' => $detected, 'types' => $types, 'type_manual' => false]])->save();
    }

    /**
     * What one product looks like: one vote, shared between the kinds its name matches,
     * and a smaller extra vote from its option values.
     *
     * @param  list<string>  $sizes
     * @return array<string, float>
     */
    private function kindsOf(string $name, array $sizes): array
    {
        $kinds = [];
        // Georgian colour words are built from things ("ყავისფერი" brown = coffee-coloured, "ოქროსფერი" golden):
        // drop them first so a brown dress is not taken for coffee.
        $haystack = (string) preg_replace('/\p{L}+ფერ\p{L}*/u', ' ', mb_strtolower($name));

        foreach (self::STEMS as $kind => $stems) {
            foreach ($stems as $stem) {
                // Start of a word: "top" matches "top" and "tops", never "laptop".
                if (preg_match('/(?<!\p{L})'.preg_quote($stem, '/').'/u', $haystack) === 1) {
                    $kinds[$kind] = 1.0;

                    break;
                }
            }
        }

        if ($kinds !== []) {
            $share = 1 / count($kinds);
            $kinds = array_map(fn (): float => $share, $kinds);
        }

        $fromValues = $this->kindFromValues($sizes);

        if ($fromValues !== null) {
            $kinds[$fromValues] = ($kinds[$fromValues] ?? 0) + 0.5;
        }

        return $kinds;
    }

    /**
     * Option values that only one kind of goods uses: letter sizes, millilitres, grams, gigabytes.
     *
     * @param  list<string>  $sizes
     */
    private function kindFromValues(array $sizes): ?string
    {
        $counts = [];

        foreach ($sizes as $size) {
            $value = mb_strtolower(trim($size));
            $kind = match (true) {
                preg_match('/^(xxs|xs|s|m|l|xl|xxl|xxxl|[2-5]xl)$/u', $value) === 1 => 'clothing',
                preg_match('/^\d+([.,]\d+)?\s*(ml|მლ|мл|l|ლ|л)$/u', $value) === 1 => 'cosmetics',
                preg_match('/^\d+([.,]\d+)?\s*(g|gr|kg|გ|გრ|კგ|г|гр|кг)$/u', $value) === 1 => 'food',
                preg_match('/^\d+\s*(gb|tb|გბ|гб)$/u', $value) === 1 => 'electronics',
                // Plain numbers (38, 42) are left out on purpose: EU clothing and shoe sizes overlap.
                default => null,
            };

            if ($kind !== null) {
                $counts[$kind] = ($counts[$kind] ?? 0) + 1;
            }
        }

        if ($counts === []) {
            return null;
        }

        arsort($counts);

        return array_key_first($counts);
    }
}
