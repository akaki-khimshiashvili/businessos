<?php

namespace App\Services\Catalog;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use App\Enums\PaymentType;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Services\Health\Alerter;
use App\Support\Countries;
use App\Support\Money;
use App\Support\ShopMarket;
use Illuminate\Support\Facades\Log;

/**
 * A ready Instagram / Facebook caption for a product: what it is, the price (with a running sale), the sizes in stock and
 * how to order ("write to us in DM"), plus a few hashtags. The owner copies it and posts the photo themselves.
 *
 * With an Anthropic key Claude writes it in the shop's voice; without one (or when Claude fails) a simple template does.
 */
class PostCaptionWriter
{
    public function __construct(private PromotionPricer $pricer) {}

    /**
     * @param  'ka'|'en'  $language
     * @return array{caption: string, byAi: bool}
     */
    public function write(Product $product, Shop $shop, ?string $language = null): array
    {
        $language ??= $shop->buyerLanguage();
        $facts = $this->facts($product, $shop);

        if ((string) config('services.anthropic.api_key') !== '') {
            try {
                $caption = $this->askClaude($facts, $language);

                if ($caption !== null) {
                    return ['caption' => $caption, 'byAi' => true];
                }
            } catch (AnthropicException $exception) {
                app(Alerter::class)->raise('ai.post_caption', 'warning', 'Claude could not write a post caption',
                    $exception->getMessage()."\nOwners get the simple template caption meanwhile.", [], $shop->id);
            }
        }

        return ['caption' => $this->template($facts, $language), 'byAi' => false];
    }

    /**
     * What the caption may say: only facts from the catalog and the shop's settings.
     *
     * @return array{shop: string, country: string, georgian: bool, countryCode: string, name: string, price: string, salePrice: string|null, saleName: string|null, firstOption: string, secondOption: string, sizes: list<string>, colors: list<string>, soldOut: bool, deliveryFee: string|null, pickup: bool}
     */
    private function facts(Product $product, Shop $shop): array
    {
        $product->loadMissing('variants');
        $inStock = $product->variants->filter(fn (ProductVariant $variant): bool => $variant->stock_qty > 0);
        $sale = $this->pricer->itemPromotion($product);
        [$firstOption, $secondOption] = $shop->optionLabels('en');

        return [
            'shop' => $shop->name,
            'country' => ShopMarket::country($shop),
            'georgian' => $shop->isGeorgian(),
            'countryCode' => strtoupper($shop->country ?? Countries::GEORGIA),
            'name' => $product->name,
            'price' => Money::format($product->sell_price, 'en', $shop->currency()),
            'salePrice' => $sale !== null ? Money::format($sale['price'], 'en', $shop->currency()) : null,
            'saleName' => $sale !== null ? $sale['promotion']->name : null,
            'firstOption' => $firstOption,
            'secondOption' => $secondOption,
            'sizes' => $inStock->pluck('size')->filter()->unique()->values()->all(),
            'colors' => $inStock->pluck('color')->filter()->unique()->values()->all(),
            'soldOut' => $inStock->isEmpty(),
            'deliveryFee' => isset($shop->settings['delivery_fee']) ? Money::format((int) $shop->settings['delivery_fee'], 'en', $shop->currency()) : null,
            'pickup' => in_array(PaymentType::Cash, $shop->paymentMethods(), true),
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     *
     * @throws AnthropicException
     */
    private function askClaude(array $facts, string $language): ?string
    {
        $languageName = ['ka' => 'Georgian (Georgian letters)', 'en' => 'English'][$language] ?? 'Georgian (Georgian letters)';
        $lines = collect([
            "Shop: {$facts['shop']}",
            "Product: {$facts['name']}",
            $facts['salePrice'] !== null ? "Price: {$facts['salePrice']} on sale (\"{$facts['saleName']}\"), regular price {$facts['price']}" : "Price: {$facts['price']}",
            $facts['sizes'] !== [] ? "{$facts['firstOption']} in stock: ".implode(', ', $facts['sizes']) : null,
            $facts['colors'] !== [] ? "{$facts['secondOption']} in stock: ".implode(', ', $facts['colors']) : null,
            $facts['soldOut'] ? 'Sold out right now: say it can be pre-ordered by writing to the shop.' : null,
            $facts['deliveryFee'] !== null ? "Courier delivery all over {$facts['country']}: {$facts['deliveryFee']}" : "Courier delivery all over {$facts['country']}",
            $facts['pickup'] ? 'Buyers can also collect it in person.' : null,
        ])->filter()->implode("\n");

        // A fixed, correctly worded last line: the small model's own call to order is often clumsy in Georgian.
        $callToOrder = '📩 '.__('Write to us in DM to order!', [], $language);

        $localTag = $facts['georgian'] ? '' : ", fitting {$facts['country']}";

        $system = <<<PROMPT
            You write Instagram and Facebook post captions for a small online shop in {$facts['country']}. Write one caption in {$languageName} for the product below.
            - 3 to 5 short lines: a catchy first line about the product, the price (with the sale when there is one), the sizes or colors in stock, and delivery.
            - Then this line exactly as written: {$callToOrder}
            - Then one empty line, then 3 to 5 relevant hashtags on one line (in the caption's language and English{$localTag}). Never more than 5: Instagram allows no more.
            - Friendly and natural, like the shop owner wrote it, in correct, simple {$languageName}. A few fitting emojis, not on every line.
            - Use only the facts given: never invent materials, discounts, delivery times or stock. Plain text only, no markdown, no quotes around it.
            PROMPT;

        $response = app(Client::class)->messages->create(
            maxTokens: 700,
            messages: [['role' => 'user', 'content' => $lines]],
            model: (string) config('businessos.assistant.model'),
            system: $system,
        );

        Log::debug('Post caption call', ['input' => $response->usage->inputTokens, 'output' => $response->usage->outputTokens]);

        if ($response->stopReason === 'refusal') {
            return null;
        }

        $text = '';

        foreach ($response->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        // The hashtags go under an empty line, like on Instagram (the model often forgets it).
        $text = trim((string) preg_replace('/([^\n])\n(#)/u', "$1\n\n$2", trim($text)));

        return $text !== '' ? self::limitHashtags($text) : null;
    }

    /**
     * Instagram takes at most 5 hashtags in a post: any after the fifth are dropped.
     */
    public static function limitHashtags(string $caption, int $max = 5): string
    {
        $seen = 0;
        $limited = (string) preg_replace_callback('/(^|\s)#[\p{L}\p{N}_]+/u', function (array $match) use (&$seen, $max): string {
            return ++$seen <= $max ? $match[0] : '';
        }, $caption);

        return trim((string) preg_replace('/[ \t]+$/mu', '', $limited));
    }

    /**
     * The caption without AI: the facts in a fixed, friendly shape.
     *
     * @param  array<string, mixed>  $facts
     */
    private function template(array $facts, string $language): string
    {
        $lines = ['✨ '.$facts['name']];
        $lines[] = $facts['salePrice'] !== null
            ? '💸 '.__('Now :price instead of :regular', ['price' => $facts['salePrice'], 'regular' => $facts['price']], $language)
            : '💸 '.__('Price: :price', ['price' => $facts['price']], $language);

        if ($facts['soldOut']) {
            $lines[] = '⏳ '.__('Sold out right now: write to us to pre-order', [], $language);
        } else {
            if ($facts['sizes'] !== []) {
                $lines[] = '📏 '.__(':option: :values', ['option' => __($facts['firstOption'], [], $language), 'values' => implode(', ', $facts['sizes'])], $language);
            }

            if ($facts['colors'] !== []) {
                $lines[] = '🎨 '.__(':option: :values', ['option' => __($facts['secondOption'], [], $language), 'values' => implode(', ', $facts['colors'])], $language);
            }
        }

        $country = Countries::name($facts['countryCode'], $language);
        $lines[] = '🚚 '.($facts['georgian']
            ? ($facts['deliveryFee'] !== null
                ? __('Delivery all over Georgia: :fee', ['fee' => $facts['deliveryFee']], $language)
                : __('Delivery all over Georgia', [], $language))
            : ($facts['deliveryFee'] !== null
                ? __('Delivery all over :country: :fee', ['country' => $country, 'fee' => $facts['deliveryFee']], $language)
                : __('Delivery all over :country', ['country' => $country], $language)));
        $lines[] = '📩 '.__('Write to us in DM to order!', [], $language);

        $tag = '#'.preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($facts['shop']));

        return implode("\n", $lines)."\n\n".trim($tag.' #'.__('onlineshop', [], $language).($facts['georgian'] ? ' #georgia #tbilisi' : ' #'.preg_replace('/[^a-z]+/', '', mb_strtolower($facts['country']))));
    }
}
