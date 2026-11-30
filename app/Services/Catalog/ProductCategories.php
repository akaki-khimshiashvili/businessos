<?php

namespace App\Services\Catalog;

use App\Enums\ShopType;

/**
 * Product categories: the shelves a shop's website groups its products on ("Dresses", "Bags", "Skincare"…).
 *
 * A category is plain text on the product, so the owner can type their own. Each kind of shop starts with a set of
 * suggestions (translation keys), and a new product without one gets a guess from its name (Georgian and English words).
 */
class ProductCategories
{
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
