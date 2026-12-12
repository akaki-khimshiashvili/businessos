<?php

namespace App\Services\Catalog;

use App\Enums\ShopType;
use App\Models\Product;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Product categories: the shelves a shop's website groups its products on ("Dresses", "Bags", "Skincare"…).
 *
 * A category is plain text on the product, so the owner can type their own. Each kind of shop starts with a set of
 * suggestions (translation keys), and a new product without one gets a guess from its name (Georgian and English words).
 */
class ProductCategories
{
    public function __construct(private CategoryPhotos $photos) {}

    /**
     * Suggested categories per kind of shop, in the order the website shows them, each with the words that point to it.
     * The first match wins, so narrower shelves (Kids, Sleepwear) come before the wider ones that share words with them.
     *
     * @var array<string, array<string, list<string>>>
     */
    private const SHELVES = [
        'clothing' => [
            'Kids' => ['ბავშვ', 'საბავშვო', 'kid', 'baby', 'child'],
            'Sleepwear' => ['პიჟამ', 'ღამის', 'pajama', 'pyjama', 'sleep'],
            'Dresses' => ['კაბა', 'კაბის', 'dress'],
            'Outerwear' => ['ქურთუკ', 'ტრენჩ', 'პალტო', 'ჟაკეტ', 'ბლეიზერ', 'jacket', 'coat', 'trench', 'blazer', 'parka'],
            'Knitwear and hoodies' => ['სვიტერ', 'ჰუდი', 'კარდიგან', 'ტრიკოტაჟ', 'ჯემპრ', 'sweater', 'hoodie', 'cardigan', 'knit', 'jumper'],
            'Tops and shirts' => ['მაისურ', 'პერანგ', 'ბლუზ', 'ტოპ', 'shirt', 'blouse', 'top', 'tee'],
            'Trousers and jeans' => ['ჯინს', 'შარვალ', 'ლეგინს', 'jeans', 'trousers', 'pants', 'leggings'],
            'Skirts' => ['ქვედაბოლო', 'skirt'],
            'Sets' => ['კომპლექტ', 'კოსტიუმ', 'კომბინეზონ', 'set', 'suit', 'jumpsuit', 'tracksuit'],
            'Shoes' => ['ჩექმ', 'კეტ', 'ფეხსაცმ', 'სანდალ', 'ბოტ', 'shoe', 'sneaker', 'boot', 'sandal', 'heel'],
            'Bags' => ['ჩანთ', 'bag', 'backpack', 'tote', 'clutch'],
            'Accessories' => ['შარფ', 'სათვალ', 'ქუდ', 'ქამარ', 'ხელთათმან', 'საყურე', 'ბეჭედ', 'ყელსაბამ', 'სამაჯურ', 'scarf', 'glasses', 'hat', 'cap', 'belt', 'gloves', 'earring', 'ring', 'necklace', 'bracelet'],
        ],
        'shoes' => [
            'Kids' => ['ბავშვ', 'საბავშვო', 'kid', 'baby'],
            'Sneakers' => ['კეტ', 'სპორტ', 'sneaker', 'trainer', 'running'],
            'Boots' => ['ჩექმ', 'ბოტ', 'boot'],
            'Sandals and slippers' => ['სანდალ', 'ჩუსტ', 'შლოპ', 'sandal', 'slipper', 'flip'],
            'Heels' => ['ქუსლ', 'heel', 'pump'],
            'Flats and loafers' => ['ბალეტკ', 'ლოფერ', 'მოკასინ', 'flat', 'loafer', 'moccasin'],
            'Accessories' => ['ჩანთ', 'ქამარ', 'წინდ', 'bag', 'belt', 'sock', 'insole'],
        ],
        'cosmetics' => [
            'Perfume' => ['სუნამო', 'პარფიუმ', 'perfume', 'parfum', 'eau de', 'fragrance'],
            'Makeup' => ['პომად', 'ტუშ', 'ტონალ', 'ფუძე', 'ჩრდილ', 'პუდრ', 'ლაინერ', 'lipstick', 'mascara', 'foundation', 'shadow', 'powder', 'liner', 'blush', 'concealer'],
            'Nails' => ['ლაქ', 'ფრჩხილ', 'nail', 'polish'],
            'Hair' => ['შამპუნ', 'კონდიციონერ', 'თმის', 'shampoo', 'conditioner', 'hair'],
            'Body' => ['სხეულ', 'ლოსიონ', 'გელ', 'სკრაბ', 'body', 'lotion', 'shower', 'scrub', 'deodorant'],
            'Skincare' => ['კრემ', 'შრატ', 'ნიღაბ', 'ტონიკ', 'სახის', 'cream', 'serum', 'mask', 'toner', 'cleanser', 'spf', 'face'],
        ],
        'jewelry' => [
            'Sets' => ['კომპლექტ', 'set'],
            'Rings' => ['ბეჭედ', 'ring'],
            'Earrings' => ['საყურე', 'earring'],
            'Necklaces' => ['ყელსაბამ', 'კულონ', 'ჯაჭვ', 'necklace', 'pendant', 'chain'],
            'Bracelets' => ['სამაჯურ', 'bracelet', 'bangle'],
            'Watches' => ['საათ', 'watch'],
            'Accessories' => ['სათვალ', 'შარფ', 'თმის', 'ქამარ', 'glasses', 'scarf', 'hair', 'belt', 'brooch', 'ბროშ'],
        ],
        'electronics' => [
            'Phones' => ['ტელეფონ', 'სმარტფონ', 'iphone', 'samsung', 'phone', 'smartphone'],
            'Audio' => ['ყურსასმენ', 'დინამიკ', 'კოლონკ', 'headphone', 'earbud', 'airpods', 'speaker', 'earphone'],
            'Computers' => ['ლეპტოპ', 'ნოუთბუქ', 'კომპიუტერ', 'პლანშეტ', 'laptop', 'notebook', 'computer', 'tablet', 'ipad', 'keyboard', 'mouse'],
            'Watches and gadgets' => ['საათ', 'სამაჯურ', 'watch', 'band', 'tracker', 'camera', 'drone'],
            'Accessories' => ['ქეისი', 'ქეის', 'დამტენ', 'კაბელ', 'ჩასადებ', 'case', 'charger', 'cable', 'adapter', 'holder', 'power bank'],
        ],
        'food' => [
            'Cakes and desserts' => ['ტორტ', 'ნამცხვარ', 'დესერტ', 'ჩიზქეიქ', 'cake', 'dessert', 'cheesecake', 'pie'],
            'Sweets' => ['ტკბილ', 'შოკოლად', 'კანფეტ', 'ჩურჩხელ', 'ნუგა', 'sweet', 'chocolate', 'candy', 'cookie', 'macaron'],
            'Honey and jam' => ['თაფლ', 'მურაბ', 'ჯემ', 'honey', 'jam'],
            'Nuts and dried fruit' => ['თხილ', 'ნიგოზ', 'ჩირ', 'nut', 'dried', 'walnut', 'hazelnut'],
            'Drinks' => ['ღვინ', 'წვენ', 'ჩაი', 'ყავა', 'ლიმონათ', 'wine', 'juice', 'tea', 'coffee', 'drink'],
            'Gift boxes' => ['საჩუქ', 'ყუთ', 'ნაკრებ', 'gift', 'box', 'hamper'],
        ],
        'home' => [
            'Bedding and textiles' => ['თეთრეულ', 'პლედ', 'ბალიშ', 'პირსახოც', 'ფარდ', 'bedding', 'blanket', 'pillow', 'towel', 'curtain', 'throw'],
            'Kitchen' => ['ჭიქ', 'თეფშ', 'ფინჯან', 'ქვაბ', 'ტაფ', 'სამზარეულ', 'mug', 'plate', 'cup', 'pot', 'pan', 'kitchen', 'bowl'],
            'Candles and scents' => ['სანთელ', 'დიფუზორ', 'სურნელ', 'candle', 'diffuser', 'scent'],
            'Lighting' => ['ლამპ', 'სანათ', 'ჭაღ', 'lamp', 'light'],
            'Storage' => ['კალათ', 'ყუთ', 'თარო', 'ორგანაიზერ', 'basket', 'box', 'shelf', 'organizer'],
            'Decor' => ['ვაზ', 'ჩარჩო', 'სარკ', 'ნახატ', 'დეკორ', 'vase', 'frame', 'mirror', 'decor', 'art', 'poster'],
        ],
        'other' => [],
    ];

    /**
     * The suggested categories for a kind of shop (translation keys), in the order a shop shows them.
     *
     * @return list<string>
     */
    public function suggestions(ShopType $type): array
    {
        $shelves = array_keys(self::SHELVES[$type->value]);

        // Listed first above only so their words win; on a page they come last.
        $last = array_values(array_intersect(['Sleepwear', 'Kids'], $shelves));

        return [...array_values(array_diff($shelves, $last)), ...$last];
    }

    /**
     * Category names with their product counts, in the order the website shows them: the owner's own order first (the
     * Categories page), then the order buyers of this kind of shop expect (Dresses before Accessories), biggest first after.
     *
     * @param  array<string, int>  $counts  name => products
     * @return list<array{name: string, count: int}>
     */
    public function arrange(Shop $shop, array $counts): array
    {
        $own = array_flip(array_map(mb_strtolower(...), $this->ownOrder($shop)));
        $suggested = array_flip(array_map(fn (string $key): string => mb_strtolower(__($key, [], config('app.locale'))), $this->suggestions($shop->type())));
        $place = fn (string $name): array => [$own[mb_strtolower($name)] ?? PHP_INT_MAX, $suggested[mb_strtolower($name)] ?? PHP_INT_MAX];

        return collect($counts)
            ->map(fn (int $count, string $name): array => ['name' => (string) $name, 'count' => $count])
            ->sort(fn (array $a, array $b): int => $place($a['name']) <=> $place($b['name']) ?: $b['count'] <=> $a['count'] ?: strcmp($a['name'], $b['name']))
            ->values()
            ->all();
    }

    /**
     * The order the owner put the categories in (names; may hold ones no product uses any more).
     *
     * @return list<string>
     */
    public function ownOrder(Shop $shop): array
    {
        $order = $shop->settings['category_order'] ?? [];

        return is_array($order) ? array_values(array_filter($order, is_string(...))) : [];
    }

    /**
     * @param  list<string>  $names
     */
    public function saveOrder(Shop $shop, array $names): void
    {
        $shop->update(['settings' => [...($shop->settings ?? []), 'category_order' => array_values(array_unique($names))]]);
    }

    /**
     * Each category's name in English, as the owner wrote it or a translation filled in (the website's English
     * version). The suggested categories know theirs already.
     *
     * @param  list<string>  $names
     * @return array<string, string|null> name => English name (null: none yet)
     */
    public function englishNames(Shop $shop, array $names): array
    {
        $own = $this->ownEnglishNames($shop);
        $suggested = [];

        // Suggested categories are stored in the language they were picked in (Georgian, mostly).
        foreach ($this->suggestions($shop->type()) as $key) {
            foreach (array_unique(['ka', (string) config('app.locale')]) as $locale) {
                $suggested[mb_strtolower(__($key, [], $locale))] = $key;
            }
        }

        return collect($names)->mapWithKeys(fn (string $name): array => [
            $name => $own[$name] ?? $suggested[mb_strtolower($name)] ?? (preg_match('/^[\x20-\x7E]+$/', $name) === 1 ? $name : null),
        ])->all();
    }

    /**
     * @return array<string, string>
     */
    public function ownEnglishNames(Shop $shop): array
    {
        $names = $shop->settings['category_names_en'] ?? [];

        return is_array($names) ? array_filter($names, fn (mixed $value, mixed $key): bool => is_string($key) && is_string($value) && $value !== '', ARRAY_FILTER_USE_BOTH) : [];
    }

    /**
     * Sets (or clears, with null) the English names of categories.
     *
     * @param  array<string, string|null>  $names  name => English name
     */
    public function saveEnglishNames(Shop $shop, array $names): void
    {
        $own = $this->ownEnglishNames($shop);

        foreach ($names as $name => $english) {
            $english = $english !== null ? trim(preg_replace('/\s+/u', ' ', $english) ?? '') : '';

            if ($english === '') {
                unset($own[$name]);
            } else {
                $own[$name] = mb_substr($english, 0, 60);
            }
        }

        $shop->update(['settings' => [...($shop->settings ?? []), 'category_names_en' => $own]]);
    }

    /**
     * Gives every product without a category one guessed from its name (the owner asks for it on the Categories page).
     * Returns how many found a category; products nothing fits stay as they are.
     */
    public function sortUncategorized(Shop $shop): int
    {
        $sorted = 0;

        Product::query()->where(fn (Builder $query) => $query->whereNull('category')->orWhere('category', ''))
            ->select(['id', 'name', 'category'])
            ->chunkById(200, function (Collection $products) use ($shop, &$sorted): void {
                foreach ($products as $product) {
                    $category = $this->guess($product->name, $shop->type());

                    if ($category !== null) {
                        $product->forceFill(['category' => $category])->saveQuietly();
                        $sorted++;
                    }
                }
            });

        return $sorted;
    }

    /**
     * Renames a category on all its products (into an existing one, it merges them), keeping its place in the order.
     */
    public function rename(Shop $shop, string $from, string $to): void
    {
        Product::query()->where('category', $from)->update(['category' => $to]);

        $order = array_map(fn (string $name): string => $name === $from ? $to : $name, $this->ownOrder($shop));
        $this->saveOrder($shop, $order);
        $this->photos->rename($shop, $from, $to);

        // The English name goes with it, unless the category it joins has one already.
        $english = $this->ownEnglishNames($shop);

        if (isset($english[$from])) {
            $this->saveEnglishNames($shop, [$from => null, ...(isset($english[$to]) ? [] : [$to => $english[$from]])]);
        }
    }

    /**
     * Removes a category: its products stay, without a category.
     */
    public function remove(Shop $shop, string $name): void
    {
        Product::query()->where('category', $name)->update(['category' => null]);
        $this->saveOrder($shop, array_values(array_diff($this->ownOrder($shop), [$name])));
        $this->saveEnglishNames($shop, [$name => null]);
        $this->photos->choose($shop, $name, null);
    }

    /**
     * The category a product name points to, translated into the given language; null when nothing fits.
     */
    public function guess(string $name, ShopType $type, ?string $locale = null): ?string
    {
        $haystack = ' '.mb_strtolower($name).' ';

        foreach (self::SHELVES[$type->value] as $category => $words) {
            foreach ($words as $word) {
                // Georgian words are stems ("კაბა" also finds "კაბის"); short Latin words must start a word ("top" ≠ "laptop").
                $isLatin = preg_match('/^[a-z ]+$/', $word) === 1;
                $found = $isLatin
                    ? preg_match('/[^a-z]'.preg_quote($word, '/').'/u', $haystack) === 1
                    : str_contains($haystack, $word);

                if ($found) {
                    return __($category, [], $locale);
                }
            }
        }

        return null;
    }
}
