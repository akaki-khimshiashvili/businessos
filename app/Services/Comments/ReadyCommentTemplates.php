<?php

namespace App\Services\Comments;

use App\Enums\CommentTopic;
use App\Models\CommentTemplate;
use App\Models\Shop;
use Illuminate\Support\Facades\DB;

/**
 * The answers a shop starts with, by what it sells. They only use the shop's own data ({price}, {description}), never a
 * claim about its goods: the owner rewrites them as they like.
 */
class ReadyCommentTemplates
{
    /** Ones about the goods of one kind of shop: title, words, body (Georgian and English). */
    private const OF_KIND = [
        'jewelry' => [
            'ka' => ['სინჯი და მასალა', '{პროდუქტი}: {აღწერა}'],
            'en' => ['Karat and material', '{product}: {description}'],
            'words' => ['სინჯ', 'კარატ', 'ოქროა', 'ოქრო?', 'ოქროს არის', 'ვერცხლია', 'ვერცხლი?', 'ვერცხლის არის', '925', '585', '750', 'sinji', 'karat', 'carat', 'oqroa', 'oqro?', 'oqros aris', 'vercxlia', 'vercxli?', 'vercxlis aris', 'gold', 'silver', 'проба', 'золото', 'серебро'],
        ],
        'cosmetics' => [
            'ka' => ['შემადგენლობა და კანის ტიპი', '{პროდუქტი}: {აღწერა}'],
            'en' => ['Ingredients and skin type', '{product}: {description}'],
            'words' => ['შემადგენლობ', 'ინგრედიენტ', 'კანისთვის', 'თმისთვის', 'shemadgenlob', 'kanistvis', 'tmistvis', 'ingredients', 'skin', 'состав', 'для кожи'],
        ],
        'electronics' => [
            'ka' => ['გარანტია და მახასიათებლები', '{პროდუქტი}: {აღწერა}'],
            'en' => ['Warranty and specs', '{product}: {description}'],
            'words' => ['გარანტი', 'მახასიათებ', 'ბატარე', 'garanti', 'maxasiateb', 'batare', 'warranty', 'specs', 'battery', 'гаранти', 'характеристики'],
        ],
        'food' => [
            'ka' => ['შიგთავსი და ინგრედიენტები', '{პროდუქტი}: {აღწერა}'],
            'en' => ['Filling and ingredients', '{product}: {description}'],
            'words' => ['შიგთავს', 'ინგრედიენტ', 'შემადგენლობ', 'თხილ', 'რა გემო', 'გემოებ', 'shigtavs', 'ingredient', 'txili', 'ra gemo', 'gemoeb', 'filling', 'flavor', 'nuts', 'начинка', 'состав'],
        ],
        'home' => [
            'ka' => ['მასალა და აწყობა', '{პროდუქტი}: {აღწერა}'],
            'en' => ['Material and assembly', '{product}: {description}'],
            'words' => ['მასალ', 'აწყობ', 'ხისგან', 'masala', 'awyoba', 'atsyoba', 'material', 'assembly', 'материал', 'сборка'],
        ],
    ];

    /**
     * Adds the ready answers the shop does not have yet (by title). Returns how many.
     */
    public function addMissing(Shop $shop): int
    {
        return DB::transaction(function () use ($shop): int {
            Shop::query()->lockForUpdate()->find($shop->id);
            $titles = CommentTemplate::query()->pluck('title')->all();
            $position = (int) CommentTemplate::query()->max('position');
            $new = array_filter($this->for($shop), fn (array $template): bool => ! in_array($template['title'], $titles, true));

            foreach ($new as $template) {
                CommentTemplate::query()->create([...$template, 'is_enabled' => true, 'position' => ++$position]);
            }

            return count($new);
        });
    }

    /**
     * The English text of a ready Georgian answer the owner has not changed; null for one in their own words.
     */
    public function inEnglish(Shop $shop, string $body): ?string
    {
        $position = array_search($body, array_column($this->for($shop, 'ka'), 'body'), true);

        return $position === false ? null : $this->for($shop, 'en')[$position]['body'];
    }

    /**
     * Whether the answer is still the text we gave the shop.
     */
    public function isUnchanged(Shop $shop, CommentTemplate $template): bool
    {
        return array_any([...$this->for($shop, 'ka'), ...$this->for($shop, 'en')], fn (array $ready): bool => $ready['topic'] === $template->topic && $ready['body'] === $template->body);
    }

    /**
     * Whether these are the words we gave the shop, not the owner's own.
     */
    public function isReady(Shop $shop, CommentTemplate $template): bool
    {
        return array_any([...$this->for($shop, 'ka'), ...$this->for($shop, 'en')], fn (array $ready): bool => $ready['topic'] === $template->topic && $ready['keywords'] === $template->keywords);
    }

    /**
     * @return list<array{title: string, topic: CommentTopic|null, keywords: list<string>, body: string}>
     */
    public function for(Shop $shop, ?string $locale = null): array
    {
        $locale ??= $shop->isGeorgian() ? 'ka' : 'en';
        $byFit = $shop->type()->sellsByFit();
        $say = fn (string $georgian, string $english): string => $locale === 'ka' ? $georgian : $english;
        $make = fn (CommentTopic $topic, string $body, array $keywords = []): array => ['title' => __($topic->label(), [], $locale), 'topic' => $topic, 'keywords' => $keywords, 'body' => $body];

        $templates = [
            $make(CommentTopic::Price, $say('{პროდუქტი} ღირს {ფასი}.', '{product} costs {price}.')),
            $make(CommentTopic::Size, $byFit
                ? $say('{პროდუქტი} გვაქვს ამ ზომებში: {ზომები}. რომელი გნებავთ?', '{product} is available in: {sizes}. Which one would you like?')
                : $say('{პროდუქტი} გვაქვს: {ზომები}. რომელი გნებავთ?', '{product} is available in: {sizes}. Which one would you like?')),
        ];

        foreach ($shop->kinds() as $kind) {
            $ready = self::OF_KIND[$kind->value] ?? null;

            if ($ready !== null) {
                $templates[] = ['title' => $ready[$locale][0], 'topic' => null, 'keywords' => $ready['words'], 'body' => $ready[$locale][1]];
            }
        }

        return [
            ...$templates,
            $make(CommentTopic::Delivery, $say('მიტანის ფასი: {მიტანა}.', 'Delivery: {delivery}.')),
            $make(CommentTopic::Payment, $say('გადახდა შეგიძლიათ ასე: {გადახდა}.', 'You can pay by: {payment}.')),
            $make(CommentTopic::Order, $say('{პროდუქტი} ღირს {ფასი}. შესაკვეთად მოგვწერეთ ტელეფონის ნომერი და მისამართი.', '{product} costs {price}. To order, send us your phone number and address.'),
                ['+', 'მინდა', 'minda', 'хочу']),
        ];
    }
}
