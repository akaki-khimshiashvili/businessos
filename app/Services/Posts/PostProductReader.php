<?php

namespace App\Services\Posts;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Messages\JSONOutputFormat;
use Anthropic\Messages\OutputConfig;
use App\Models\AccountPost;
use App\Models\PostProductScan;
use App\Models\PostTarget;
use App\Models\Product;
use App\Models\ProductPhoto;
use App\Models\Shop;
use App\Services\Catalog\ProductCategories;
use App\Services\Channels\MetaApiException;
use App\Services\Channels\MetaClient;
use App\Services\Health\Alerter;
use App\Support\ShopMarket;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Reads an account's latest posts and works out which products they sell, so a shop can be set up from its posts.
 *
 * With an Anthropic key, Claude reads each post's caption and photo (any language); without one, simple patterns read
 * the caption (a price is required: a post with no price is not taken for a product). Nothing is added to the catalog
 * here: the owner ticks and edits the suggestions first.
 *
 * @phpstan-type Suggestion array{postId: string, permalink: string|null, postPhotos: list<string>, photos: list<string>, name: string, nameEn: string|null, price: int|null, sizes: list<string>, colors: list<string>, category: string|null, description: string|null}
 * @phpstan-type ReadPost array{id: string, caption: string|null, permalink: string|null, photos: list<string>, previews: list<string>}
 * @phpstan-type Found array{name: string, nameEn: string|null, price: int|null, sizes: list<string>, colors: list<string>, category: string|null, description: string|null, photos: list<int>}
 * @phpstan-type Item array{key: string, postIds: list<string>, permalink: string|null, photoChoices: list<string>, photos: list<int>, name: string, nameEn: string|null, price: int|null, sizes: list<string>, colors: list<string>, category: string|null, description: string|null, existingProductId: int|null, addedProductId: int|null}
 */
class PostProductReader
{
    /** Posts per Claude call. */
    private const BATCH = 10;

    /** The photo kept for the owner, and the smaller one sent to Claude. */
    private const KEPT_SIDE = 1200;

    private const PREVIEW_SIDE = 384;

    /** Photos kept per post, and photos per post shown to Claude. */
    private const PHOTOS_PER_POST = 10;

    private const PREVIEWS_PER_POST = 5;

    /** Larger pictures are not decoded: a few thousand pixels a side is already plenty for a post. */
    private const MAX_PIXELS = 40_000_000;

    private const EMOJI = '/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{2190}-\x{21FF}\x{FE0F}\x{200D}\x{2022}\x{00B7}]/u';

    public function __construct(private AccountFeed $feed, private MetaClient $meta) {}

    /**
     * Fills the scan with suggestions and marks it ready.
     *
     * @throws MetaApiException
     */
    public function read(PostProductScan $scan): void
    {
        $connection = $scan->channelConnection;
        $items = $scan->post_ids !== null && $scan->post_ids !== []
            ? $this->feed->chosen($connection, $scan->post_ids)
            : $this->feed->latest($connection, PostProductScan::POST_LIMIT);
        $posts = $this->withPhotos($scan, $items);
        $suggestions = $this->suggest($scan, $posts);
        $merged = $this->merge($suggestions);

        $scan->forceFill([
            'items' => $this->withExisting($scan, $merged),
            'posts_read' => count($items),
            'status' => PostProductScan::READY,
            'error' => null,
        ])->save();
    }

    /**
     * Keeps a smaller copy of every photo of each post for the owner (and small ones for Claude). A photo that cannot
     * be fetched or read is skipped: the post is still read from its caption.
     *
     * @param  list<array{id: string, caption: string|null, permalink: string|null, imageUrl: string|null, imageUrls: list<string>}>  $items
     * @return list<ReadPost>
     */
    private function withPhotos(PostProductScan $scan, array $items): array
    {
        $disk = Storage::disk(config('filesystems.default'));
        $isDemo = $scan->channelConnection->is_demo;
        $demoFiles = $isDemo ? $this->demoFiles($scan) : [];
        $posts = [];

        foreach ($items as $item) {
            $urls = $item['imageUrls'] !== [] ? $item['imageUrls'] : ($item['imageUrl'] !== null ? [$item['imageUrl']] : []);
            $safeId = preg_replace('/[^A-Za-z0-9_-]/', '_', $item['id']) ?? 'post';
            $photos = [];
            $previews = [];

            foreach (array_slice($urls, 0, self::PHOTOS_PER_POST, true) as $position => $url) {
                try {
                    $bytes = $isDemo
                        ? (isset($demoFiles[$item['id']][$position]) ? $disk->get($demoFiles[$item['id']][$position]) : null)
                        : ($this->meta->download($url)['bytes'] ?? null);
                    $image = is_string($bytes) && $bytes !== '' ? $this->decode($bytes) : null;

                    if ($image === null) {
                        continue;
                    }

                    // Numbered by its place in the post, so a product made from it can be put on that photo.
                    $path = $scan->folder().'/'.$safeId.'-'.($position + 1).'.jpg';
                    $disk->put($path, $this->jpeg($image, self::KEPT_SIDE, 85), ['visibility' => 'private']);
                    $photos[] = $path;

                    if (count($previews) < self::PREVIEWS_PER_POST) {
                        $previews[] = base64_encode($this->jpeg($image, self::PREVIEW_SIDE, 80));
                    }
                } catch (\Throwable $exception) {
                    Log::info('A post photo could not be kept for the product read', ['scan' => $scan->id, 'post' => $item['id'], 'error' => $exception->getMessage()]);
                }
            }

            $posts[] = ['id' => $item['id'], 'caption' => $item['caption'], 'permalink' => $item['permalink'], 'photos' => $photos, 'previews' => $previews];
        }

        return $posts;
    }

    /**
     * A demo account's posts keep their photos on the private disk: Meta post id → the files of its photos, in order.
     *
     * @return array<string, list<string>>
     */
    private function demoFiles(PostProductScan $scan): array
    {
        $files = [];

        $targets = PostTarget::query()->with('post')->where('channel_connection_id', $scan->channel_connection_id)->where('status', PostTarget::PUBLISHED)->get();

        foreach ($targets as $target) {
            $paths = array_values(array_filter(array_column($target->post->media, 'path'), is_string(...)));

            if ($paths !== []) {
                $files[(string) ($target->external_id ?? $target->id)] = $paths;
            }
        }

        return $files;
    }

    private function decode(string $bytes): ?\GdImage
    {
        $size = @getimagesizefromstring($bytes);

        if ($size === false || $size[0] * $size[1] > self::MAX_PIXELS) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);

        return $image === false ? null : $image;
    }

    private function jpeg(\GdImage $source, int $maxSide, int $quality): string
    {
        [$width, $height] = [imagesx($source), imagesy($source)];
        $scale = min(1, $maxSide / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        // Transparent PNGs get a white background instead of black.
        imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        imagejpeg($target, null, $quality);

        return (string) ob_get_clean();
    }

    /**
     * Every product the posts seem to sell, newest post first.
     *
     * @param  list<ReadPost>  $posts
     * @return list<Suggestion>
     */
    private function suggest(PostProductScan $scan, array $posts): array
    {
        $suggestions = [];
        $useClaude = (string) config('services.anthropic.api_key') !== '';

        foreach (array_chunk($posts, self::BATCH) as $batch) {
            $read = null;

            if ($useClaude) {
                try {
                    $read = $this->askClaude($scan->shop, $batch);
                } catch (AnthropicException $exception) {
                    // The owner still gets the simpler reading, but someone should know the AI one is failing.
                    app(Alerter::class)->raise('ai.post_products', 'warning', 'Claude could not read a shop’s posts for products',
                        $exception->getMessage()."\nOwners get the simpler pattern reading meanwhile.", [], $scan->shop_id);
                }
            }

            if ($read !== null) {
                $scan->by_ai = true;
            }

            foreach ($batch as $post) {
                $products = $read !== null
                    ? ($read[$post['id']] ?? [])
                    : array_map(fn (array $product): array => $product + ['photos' => []], $this->readPatterns($post['caption']));

                foreach ($products as $product) {
                    $assigned = [];

                    foreach ($product['photos'] as $number) {
                        if (isset($post['photos'][$number - 1])) {
                            $assigned[] = $post['photos'][$number - 1];
                        }
                    }

                    $assigned = array_values(array_unique($assigned));
                    unset($product['photos']);
                    $suggestions[] = $product + [
                        'postId' => $post['id'],
                        'permalink' => $post['permalink'],
                        'postPhotos' => $post['photos'],
                        'photos' => $assigned !== [] ? $assigned : $post['photos'],
                    ];
                }
            }
        }

        return $suggestions;
    }

    /**
     * What Claude found in a batch of posts: Meta post id → its products. Null when it could not be read.
     *
     * @param  list<ReadPost>  $batch
     * @return array<string, list<Found>>|null
     *
     * @throws AnthropicException
     */
    private function askClaude(Shop $shop, array $batch): ?array
    {
        $currency = $shop->currency();
        $country = ShopMarket::country($shop);
        [$sizeLabel, $colorLabel] = array_map(mb_strtolower(...), $shop->optionLabels('en'));
        $categories = $this->categoryNames($shop);
        $categoryList = $categories !== [] ? implode(', ', $categories) : '(none yet)';
        $language = $shop->isGeorgian() ? 'Georgian' : 'the language of the caption';

        $system = <<<PROMPT
            A shop in {$country} sells {$shop->type()->value} products and shows them on Instagram or Facebook. Prices are in {$currency->label()} ({$currency->value}). Below are some of its posts, each a caption and often a photo. List the products each post SELLS, as JSON.

            Rules:
            - List each distinct product the post sells: a post with several items (a caption listing three dresses, a photo of two bags) gives several products.
            - A post that sells nothing (an announcement, meme, customer review, giveaway, delivery or opening hours info) gives an empty list.
            - "name": the short product title this shop would use, in the language of the caption ({$language} for a Georgian shop). No emoji, hashtags, prices or shop name.
            - "name_en": the same name in English.
            - "price": only when written in the caption, as a number in {$currency->value} units (45 or 45.5). Never guess or work it out from the photo: use null.
            - "sizes" and "colors": only as written in the caption; this shop calls them "{$sizeLabel}" and "{$colorLabel}". When the caption names no colour but the photo clearly shows a single one, give that colour. Otherwise an empty list.
            - "category": one of the shop's categories when it fits ({$categoryList}); else a short new one in the shop's language; else "".
            - "description": one or two sentences of facts from the caption (material, fit, care); else "". Do not invent anything.
            - "post" is the number in "Post N".
            - "photos": the numbers (as in "Post N, photo M") of the photos of that post that show this product; all of them when the post shows one product. A post whose photos show several different items but whose caption does not describe them: list each distinct visible item as its own product, named from what the photo shows, price null, so the owner fills it in.
            PROMPT;

        $content = [];

        foreach ($batch as $index => $post) {
            $number = $index + 1;
            $caption = trim((string) $post['caption']);
            $count = count($post['photos']);
            $content[] = ['type' => 'text', 'text' => "Post {$number} ({$count} photos):\n".($caption !== '' ? mb_substr($caption, 0, 2000) : '(no caption)')];

            foreach ($post['previews'] as $photoIndex => $preview) {
                $photoNumber = $photoIndex + 1;
                $content[] = ['type' => 'text', 'text' => "Post {$number}, photo {$photoNumber}:"];
                $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => $preview]];
            }
        }

        // Claude allows at most 16 nullable fields in a schema: texts use "" for "not given", only the price is nullable.
        $schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['posts'],
            'properties' => [
                'posts' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['post', 'products'],
                        'properties' => [
                            'post' => ['type' => 'integer'],
                            'products' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'additionalProperties' => false,
                                    'required' => ['name', 'name_en', 'price', 'sizes', 'colors', 'category', 'description', 'photos'],
                                    'properties' => [
                                        'name' => ['type' => 'string'],
                                        'name_en' => ['type' => 'string'],
                                        'price' => ['anyOf' => [['type' => 'number'], ['type' => 'null']]],
                                        'sizes' => ['type' => 'array', 'items' => ['type' => 'string']],
                                        'colors' => ['type' => 'array', 'items' => ['type' => 'string']],
                                        'category' => ['type' => 'string'],
                                        'description' => ['type' => 'string'],
                                        'photos' => ['type' => 'array', 'items' => ['type' => 'integer']],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $response = app(Client::class)->messages->create(
            maxTokens: 6000,
            messages: [['role' => 'user', 'content' => $content]],
            model: (string) config('businessos.assistant.model'),
            system: $system,
            outputConfig: OutputConfig::with(effort: 'low', format: JSONOutputFormat::with(schema: $schema)),
        );

        // What each call costs, like the chat assistant logs.
        Log::debug('Post product reader call', ['input' => $response->usage->inputTokens, 'output' => $response->usage->outputTokens]);

        if ($response->stopReason === 'refusal') {
            return null;
        }

        $json = '';

        foreach ($response->content as $block) {
            if ($block->type === 'text') {
                $json .= $block->text;
            }
        }

        $read = json_decode($json, true);

        if (! is_array($read) || ! is_array($read['posts'] ?? null)) {
            return null;
        }

        $found = [];

        foreach ($read['posts'] as $row) {
            $post = is_array($row) ? ($batch[((int) ($row['post'] ?? 0)) - 1] ?? null) : null;

            if ($post === null) {
                continue;
            }

            foreach ((array) ($row['products'] ?? []) as $product) {
                $suggestion = is_array($product) ? $this->fromClaude($product) : null;

                if ($suggestion !== null) {
                    $found[$post['id']][] = $suggestion;
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $product
     * @return Found|null
     */
    private function fromClaude(array $product): ?array
    {
        $name = mb_substr(trim((string) ($product['name'] ?? '')), 0, 160);

        if ($name === '') {
            return null;
        }

        $price = is_numeric($product['price'] ?? null) && (float) $product['price'] >= 0 ? (int) round((float) $product['price'] * 100) : null;

        return [
            'name' => $name,
            'nameEn' => $this->textOrNull($product['name_en'] ?? null, 160),
            'price' => $price,
            'sizes' => $this->words($product['sizes'] ?? [], 32),
            'colors' => $this->words($product['colors'] ?? [], 48),
            'category' => $this->textOrNull($product['category'] ?? null, 60),
            'description' => $this->textOrNull($product['description'] ?? null, 3000),
            'photos' => array_values(array_unique(array_map(intval(...), array_filter(is_array($product['photos'] ?? null) ? $product['photos'] : [], is_numeric(...))))),
        ];
    }

    /**
     * The categories Claude may pick from: the ones the shop uses, then the suggested ones for its kind of shop.
     *
     * @return list<string>
     */
    private function categoryNames(Shop $shop): array
    {
        $categories = app(ProductCategories::class);
        $locale = $shop->isGeorgian() ? 'ka' : 'en';
        $used = Product::query()->whereNotNull('category')->where('category', '!=', '')->distinct()->limit(60)->pluck('category')->map(fn (mixed $name): string => (string) $name)->all();
        $suggested = array_map(fn (string $key): string => __($key, [], $locale), $categories->suggestions($shop->type()));

        return array_slice(array_values(array_unique([...$categories->ownOrder($shop), ...$used, ...$suggested])), 0, 60);
    }

    /**
     * Without AI: a post with a price in its caption is one product; its first line is the name.
     *
     * @return list<array{name: string, nameEn: string|null, price: int|null, sizes: list<string>, colors: list<string>, category: string|null, description: string|null}>
     */
    private function readPatterns(?string $caption): array
    {
        $caption = trim((string) $caption);
        $price = null;
        $priceText = [];

        if (preg_match('/(\d+(?:[.,]\d{1,2})?)\s*(₾|ლარ\w*|ლ\.?(?!\p{L})|gel|lari|\$|€|usd|eur)/iu', $caption, $match) === 1
            || preg_match('/(?:ფასი|price|fasi)\s*[:\-]?\s*(\d+(?:[.,]\d{1,2})?)/iu', $caption, $match) === 1) {
            $price = (int) round((float) str_replace(',', '.', $match[1]) * 100);
            $priceText[] = $match[0];
        }

        if ($price === null) {
            return [];
        }

        $name = '';
        $sizes = [];

        foreach (preg_split('/\R/u', $caption) ?: [] as $line) {
            $line = str_replace($priceText, ' ', $line);
            $isSizeLine = preg_match('/ზომ|size|razmer|размер/iu', $line) === 1;

            if (preg_match_all('/(?<![\p{L}\p{N}])(XXXL|XXL|XL|XXS|XS|S|M|L)(?![\p{L}\p{N}])/u', $line, $letters) > 0) {
                $sizes = [...$sizes, ...$letters[1]];
            }

            if ($isSizeLine && preg_match_all('/(?<!\d)(\d{2})(?!\d)/u', $line, $numbers) > 0) {
                $sizes = [...$sizes, ...$numbers[1]];
            }

            if ($name === '' && ! $isSizeLine) {
                $name = $this->cleanTitle($line);
            }
        }

        if ($name === '') {
            return [];
        }

        return [[
            'name' => $name,
            'nameEn' => null,
            'price' => $price,
            'sizes' => array_values(array_unique($sizes)),
            'colors' => [],
            'category' => null,
            'description' => null,
        ]];
    }

    private function cleanTitle(string $line): string
    {
        $line = preg_replace('~https?://\S+|[#@][\p{L}\p{N}_.]+~u', ' ', $line) ?? '';
        $line = preg_replace(self::EMOJI, ' ', $line) ?? '';
        $line = trim(preg_replace('/\s+/u', ' ', $line) ?? '', " \t-–—:|,.;!");

        return mb_substr($line, 0, 60);
    }

    /**
     * One suggestion per product: the same name in several posts is one product with all their photos and posts. Its
     * photos are the ones the product was assigned (else every photo of its posts), first among the choices.
     *
     * @param  list<Suggestion>  $suggestions
     * @return list<Item>
     */
    private function merge(array $suggestions): array
    {
        $merged = [];
        $assigned = [];
        $others = [];

        foreach ($suggestions as $suggestion) {
            $id = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $suggestion['name']) ?? ''));

            if (! isset($merged[$id])) {
                $merged[$id] = [
                    'key' => Str::random(12),
                    'postIds' => [],
                    'permalink' => $suggestion['permalink'],
                    'photoChoices' => [],
                    'photos' => [],
                    'name' => $suggestion['name'],
                    'nameEn' => $suggestion['nameEn'],
                    'price' => $suggestion['price'],
                    'sizes' => [],
                    'colors' => [],
                    'category' => $suggestion['category'],
                    'description' => $suggestion['description'],
                    'existingProductId' => null,
                    'addedProductId' => null,
                ];
            }

            $item = &$merged[$id];
            $item['postIds'] = array_values(array_unique([...$item['postIds'], $suggestion['postId']]));
            $item['price'] ??= $suggestion['price'];
            $item['nameEn'] ??= $suggestion['nameEn'];
            $item['category'] ??= $suggestion['category'];
            $item['description'] ??= $suggestion['description'];
            $item['sizes'] = $this->union($item['sizes'], $suggestion['sizes']);
            $item['colors'] = $this->union($item['colors'], $suggestion['colors']);
            $assigned[$id] = [...($assigned[$id] ?? []), ...$suggestion['photos']];
            $others[$id] = [...($others[$id] ?? []), ...$suggestion['postPhotos']];

            unset($item);
        }

        foreach ($merged as $id => &$item) {
            $own = array_values(array_unique($assigned[$id] ?? []));
            $item['photoChoices'] = array_slice(array_values(array_unique([...$own, ...($others[$id] ?? [])])), 0, self::PHOTOS_PER_POST);
            // The assigned photos come first among the choices, so they are the first indexes.
            $item['photos'] = array_keys(array_slice($item['photoChoices'], 0, min(count($own), 1 + ProductPhoto::MAX), true));
        }

        unset($item);

        return array_values($merged);
    }

    /**
     * Marks the suggestions the shop already has: a product made from the same post, or one with the same name.
     *
     * @param  list<Item>  $items
     * @return list<Item>
     */
    private function withExisting(PostProductScan $scan, array $items): array
    {
        $linked = AccountPost::query()
            ->where('channel_connection_id', $scan->channel_connection_id)
            ->whereIn('external_id', array_merge(...array_column($items, 'postIds') ?: [[]]))
            ->whereNotNull('product_id')
            ->pluck('product_id', 'external_id');

        $byName = [];

        foreach (Product::query()->where('is_active', true)->get(['id', 'name', 'name_en']) as $product) {
            foreach ([$product->name, $product->name_en] as $name) {
                if (is_string($name) && trim($name) !== '') {
                    $byName[mb_strtolower(trim($name))] ??= $product->id;
                }
            }
        }

        foreach ($items as &$item) {
            $fromPost = collect($item['postIds'])->map(fn (string $postId): mixed => $linked[$postId] ?? null)->first(fn (mixed $id): bool => $id !== null);
            $item['existingProductId'] = $fromPost !== null
                ? (int) $fromPost
                : ($byName[mb_strtolower($item['name'])] ?? ($item['nameEn'] !== null ? ($byName[mb_strtolower($item['nameEn'])] ?? null) : null));
        }

        return $items;
    }

    /**
     * @param  list<string>  $first
     * @param  list<string>  $second
     * @return list<string>
     */
    private function union(array $first, array $second): array
    {
        $all = $first;

        foreach ($second as $word) {
            if (! in_array(mb_strtolower($word), array_map(mb_strtolower(...), $all), true)) {
                $all[] = $word;
            }
        }

        return $all;
    }

    /**
     * @return list<string>
     */
    private function words(mixed $values, int $max): array
    {
        $words = [];

        foreach (is_array($values) ? $values : [] as $value) {
            $word = $this->textOrNull($value, $max);

            if ($word !== null) {
                $words[] = $word;
            }
        }

        return array_slice($this->union([], $words), 0, 30);
    }

    private function textOrNull(mixed $value, int $max): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text !== '' ? mb_substr($text, 0, $max) : null;
    }
}
