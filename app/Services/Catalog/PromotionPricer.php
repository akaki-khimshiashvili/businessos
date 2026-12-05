<?php

namespace App\Services\Catalog;

use App\Enums\PromotionType;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Shop;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\Eloquent\Collection;

/**
 * What things cost with the shop's running sales. Used for everything a buyer is told or charged: the AI assistant's
 * catalog and totals, the order check, and orders filled in from chats.
 *
 * The rules, so buyers and owners get the same answer every time:
 * - Each item gets the lowest price of the per-item sales covering it (percent off, amount off, special price); they
 *   do not add up.
 * - Multi-buy deals (1+1, "3 for 100 ₾") work on those prices. One item counts towards one deal; the deal that saves
 *   the most is applied first. In "buy X get Y" the cheapest items of each group are the discounted ones.
 * - Then the best order discount the order qualifies for, free delivery, and gifts.
 */
class PromotionPricer
{
    /** @var array<int, Collection<int, Promotion>> */
    private array $running = [];

    public function __construct(private CurrentShop $currentShop) {}

    /**
     * The current shop's running sales, with their products (looked up once per instance).
     *
     * @return Collection<int, Promotion>
     */
    public function running(): Collection
    {
        $shopId = (int) $this->currentShop->id();

        return $this->running[$shopId] ??= Promotion::query()->running()->with('products:id,name')->orderBy('id')->get();
    }

    /**
     * The price of one item now: the lowest of the per-item sales covering it, never below zero.
     */
    public function unitPrice(Product $product): int
    {
        return $this->itemPromotion($product)['price'] ?? $product->sell_price;
    }

    /**
     * The per-item sale that gives this product its lowest price, if any.
     *
     * @return array{promotion: Promotion, price: int}|null
     */
    public function itemPromotion(Product $product): ?array
    {
        $best = null;

        foreach ($this->running() as $promotion) {
            if (! $promotion->type->isItemPrice() || ! $promotion->covers($product->id)) {
                continue;
            }

            $price = $this->priceWith($promotion, $product->sell_price);

            if ($price < $product->sell_price && ($best === null || $price < $best['price'])) {
                $best = ['promotion' => $promotion, 'price' => $price];
            }
        }

        return $best;
    }

    /**
     * What an order costs with the running sales.
     *
     * @param  list<array{productId: int|null, quantity: int}>  $items
     * @param  \Illuminate\Support\Collection<int, Product>|null  $products  keyed by id (looked up when not given)
     * @param  string|null  $delivery  "courier" adds the shop's delivery fee (unless a sale makes it free)
     * @param  string|null  $city  where it goes: a delivery zone of that place sets the fee (see Shop::deliveryFeeFor)
     * @return array{complete: bool, lines: list<array{productId: int, quantity: int, regular: int, unit: int}>, itemsTotal: int, discount: int, deliveryFee: int|null, total: int|null, deals: list<string>, gifts: list<Product>}
     *                                                                                                                                                                                                                              complete: every item is a known product; total is null when it cannot be known (unknown product, or courier without a set fee)
     */
    public function quote(array $items, Shop $shop, ?\Illuminate\Support\Collection $products = null, ?string $delivery = null, ?string $city = null): array
    {
        $ids = array_values(array_filter(array_column($items, 'productId')));
        $products ??= Product::query()->whereKey($ids)->get()->keyBy('id');
        $lines = [];
        $deals = [];
        $complete = true;

        foreach ($items as $item) {
            $product = $item['productId'] !== null ? $products->get($item['productId']) : null;

            if ($product === null) {
                $complete = false;

                continue;
            }

            $sale = $this->itemPromotion($product);

            if ($sale !== null) {
                $deals[$sale['promotion']->id] = $sale['promotion']->name;
            }

            $lines[] = ['productId' => $product->id, 'quantity' => max(1, (int) $item['quantity']), 'regular' => $product->sell_price, 'unit' => $sale['price'] ?? $product->sell_price];
        }

        $itemsTotal = array_sum(array_map(fn (array $line): int => $line['unit'] * $line['quantity'], $lines));

        [$multiBuy, $multiDeals] = $this->multiBuyDiscount($lines);
        $deals += $multiDeals;
        $afterDeals = $itemsTotal - $multiBuy;

        [$orderDiscount, $orderDeal] = $this->orderDiscount($lines, $afterDeals);

        if ($orderDeal !== null) {
            $deals[$orderDeal->id] = $orderDeal->name;
        }

        $discount = $multiBuy + $orderDiscount;
        $paid = $itemsTotal - $discount;

        $deliveryFee = null;

        if ($delivery === 'courier') {
            $free = $this->qualifying(PromotionType::FreeDelivery, $lines, $paid)->first();
            $fee = $shop->deliveryFeeFor($city);

            if ($free !== null) {
                $deliveryFee = 0;
                $deals[$free->id] = $free->name;
            } elseif ($fee !== null) {
                $deliveryFee = $fee;
            }
        } elseif ($delivery === 'pickup') {
            $deliveryFee = 0;
        }

        $gifts = [];

        foreach ($this->qualifying(PromotionType::Gift, $lines, $paid) as $promotion) {
            $gift = Product::query()->find($promotion->setting('gift_product_id'));

            if ($gift !== null) {
                $gifts[] = $gift;
                $deals[$promotion->id] = $promotion->name;
            }
        }

        $total = ! $complete || ($delivery === 'courier' && $deliveryFee === null) ? null : $paid + ($deliveryFee ?? 0);

        return [
            'complete' => $complete,
            'lines' => $lines,
            'itemsTotal' => $itemsTotal,
            'discount' => $discount,
            'deliveryFee' => $deliveryFee,
            'total' => $total,
            'deals' => array_values($deals),
            'gifts' => $gifts,
        ];
    }

    /**
     * The running sales in plain English for the AI assistant: what each one does, on which products, until when.
     * Null when nothing is on sale.
     */
    public function describeForAssistant(): ?string
    {
        $lines = $this->running()->map(function (Promotion $promotion): string {
            $scope = $promotion->all_products ? 'every product' : $promotion->products->pluck('name')->implode(', ');
            $until = $promotion->ends_on !== null
                ? ' Ends after '.$promotion->ends_on->format('j F').'.'
                : ' No end date is set: say it is on now, without promising how long it lasts.';
            $note = $promotion->note !== null ? ' Conditions: '.$promotion->note : '';

            return "- \"{$promotion->name}\": ".$this->rule($promotion)." On: {$scope}.{$until}{$note}";
        });

        return $lines->isEmpty() ? null : $lines->implode("\n");
    }

    /**
     * What a sale does, in one English sentence.
     */
    public function rule(Promotion $promotion): string
    {
        $money = fn (?int $tetri): string => Money::format((int) $tetri, 'en');
        $from = fn (): string => $promotion->setting('min_total') ? ' for orders from '.$money($promotion->setting('min_total')) : '';

        return match ($promotion->type) {
            PromotionType::Percent => $promotion->setting('percent').'% off each item.',
            PromotionType::AmountOff => $money($promotion->setting('amount')).' off each item.',
            PromotionType::FixedPrice => 'Each item costs '.$money($promotion->setting('price')).'.',
            PromotionType::BuyGet => sprintf(
                '%d+%d: buy %d, get %d more %s (in each group of %d items, the %s are the discounted ones; items can be mixed).',
                $promotion->setting('buy'), $promotion->setting('get'), $promotion->setting('buy'), $promotion->setting('get'),
                match (true) {
                    $promotion->setting('get_price') !== null => 'for '.$money($promotion->setting('get_price')).' each',
                    $promotion->setting('get_percent') >= 100 => 'free',
                    default => 'at '.$promotion->setting('get_percent').'% off',
                },
                $promotion->setting('buy') + $promotion->setting('get'),
                self::discountsPriciest($promotion) ? 'most expensive '.$promotion->setting('get') : 'cheapest '.$promotion->setting('get'),
            ),
            PromotionType::Bundle => 'Any '.$promotion->setting('quantity').' items together for '.$money($promotion->setting('price')).'.',
            PromotionType::OrderDiscount => ($promotion->setting('percent') ? $promotion->setting('percent').'% off the order' : $money($promotion->setting('amount')).' off the order').$from().'.',
            PromotionType::FreeDelivery => 'Free courier delivery'.$from().'.',
            PromotionType::Gift => 'Free gift: '.(Product::query()->find($promotion->setting('gift_product_id'))->name ?? 'a gift').$from().'.',
        };
    }

    private function priceWith(Promotion $promotion, int $price): int
    {
        return max(0, match ($promotion->type) {
            PromotionType::Percent => (int) round($price * (100 - min(100, (int) $promotion->setting('percent'))) / 100),
            PromotionType::AmountOff => $price - (int) $promotion->setting('amount'),
            PromotionType::FixedPrice => min($price, (int) $promotion->setting('price')),
            default => $price,
        });
    }

    /**
     * Multi-buy deals, best first, each item used once.
     *
     * @param  list<array{productId: int, quantity: int, regular: int, unit: int}>  $lines
     * @return array{0: int, 1: array<int, string>}
     */
    private function multiBuyDiscount(array $lines): array
    {
        $units = [];

        foreach ($lines as $line) {
            for ($i = 0; $i < $line['quantity']; $i++) {
                $units[] = ['productId' => $line['productId'], 'price' => $line['unit']];
            }
        }

        $promotions = $this->running()->filter(fn (Promotion $promotion): bool => $promotion->type->isMultiBuy());
        $total = 0;
        $deals = [];

        while ($promotions->isNotEmpty()) {
            $best = null;

            foreach ($promotions as $promotion) {
                $eligible = array_filter($units, fn (array $unit): bool => $promotion->covers($unit['productId']));
                [$saved, $used] = $this->dealOn($promotion, $eligible);

                if ($saved > 0 && ($best === null || $saved > $best['saved'])) {
                    $best = ['promotion' => $promotion, 'saved' => $saved, 'used' => $used];
                }
            }

            if ($best === null) {
                break;
            }

            $total += $best['saved'];
            $deals[$best['promotion']->id] = $best['promotion']->name;
            $units = array_diff_key($units, array_flip($best['used']));
            $promotions = $promotions->reject(fn (Promotion $promotion): bool => $promotion->is($best['promotion']));
        }

        return [$total, $deals];
    }

    /**
     * What one multi-buy deal saves on these items, and which items it uses.
     *
     * @param  array<int, array{productId: int, price: int}>  $units
     * @return array{0: int, 1: list<int>}
     */
    private function dealOn(Promotion $promotion, array $units): array
    {
        uasort($units, fn (array $a, array $b): int => $b['price'] <=> $a['price']);
        $keys = array_keys($units);
        $size = $promotion->type === PromotionType::BuyGet
            ? max(1, (int) $promotion->setting('buy')) + max(1, (int) $promotion->setting('get'))
            : max(2, (int) $promotion->setting('quantity'));
        $saved = 0;
        $used = [];

        foreach (array_chunk($keys, $size) as $group) {
            if (count($group) < $size) {
                break;
            }

            $prices = array_map(fn (int $key): int => $units[$key]['price'], $group);

            $groupSaved = $promotion->type === PromotionType::BuyGet
                ? $this->buyGetSaving($promotion, $prices)
                : max(0, array_sum($prices) - (int) $promotion->setting('price'));

            if ($groupSaved > 0) {
                $saved += $groupSaved;
                array_push($used, ...$group);
            }
        }

        return [$saved, $used];
    }

    /**
     * What one "buy X, get Y" group saves. The owner chooses which items of the group are discounted (the cheapest, the
     * default, or the most expensive) and how: a percent off (100 = free), or a set price for each of them.
     *
     * @param  list<int>  $prices  The group's prices, most expensive first
     */
    private function buyGetSaving(Promotion $promotion, array $prices): int
    {
        $get = max(1, (int) $promotion->setting('get'));
        $discounted = self::discountsPriciest($promotion) ? array_slice($prices, 0, $get) : array_slice($prices, -$get);
        $setPrice = $promotion->setting('get_price');

        if ($setPrice !== null) {
            return array_sum(array_map(fn (int $price): int => max(0, $price - $setPrice), $discounted));
        }

        return (int) round(array_sum($discounted) * min(100, (int) $promotion->setting('get_percent')) / 100);
    }

    /**
     * In a "buy X, get Y" deal, whether the most expensive items of each group are the discounted ones (else the cheapest).
     */
    public static function discountsPriciest(Promotion $promotion): bool
    {
        return ($promotion->settings['discount_on'] ?? 'cheapest') === 'priciest';
    }

    /**
     * The best order discount the order qualifies for.
     *
     * @param  list<array{productId: int, quantity: int, regular: int, unit: int}>  $lines
     * @return array{0: int, 1: Promotion|null}
     */
    private function orderDiscount(array $lines, int $afterDeals): array
    {
        $best = [0, null];

        foreach ($this->qualifying(PromotionType::OrderDiscount, $lines, $afterDeals) as $promotion) {
            $discount = $promotion->setting('percent')
                ? (int) round($afterDeals * min(100, (int) $promotion->setting('percent')) / 100)
                : min($afterDeals, (int) $promotion->setting('amount'));

            if ($discount > $best[0]) {
                $best = [$discount, $promotion];
            }
        }

        return $best;
    }

    /**
     * Running sales of a kind the order qualifies for: it has a covered item, and reaches the minimum amount (if any).
     *
     * @param  list<array{productId: int, quantity: int, regular: int, unit: int}>  $lines
     * @return \Illuminate\Support\Collection<int, Promotion>
     */
    private function qualifying(PromotionType $type, array $lines, int $amount): \Illuminate\Support\Collection
    {
        return $this->running()->toBase()->filter(fn (Promotion $promotion): bool => $promotion->type === $type
            && collect($lines)->contains(fn (array $line): bool => $promotion->covers($line['productId']))
            && $amount >= (int) $promotion->setting('min_total'))->values();
    }
}
