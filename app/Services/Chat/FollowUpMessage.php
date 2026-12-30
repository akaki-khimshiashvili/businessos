<?php

namespace App\Services\Chat;

use App\Enums\LeadSignal;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Services\Leads\SignalReader;
use Illuminate\Support\Collection;

/**
 * The words of the one reminder a quiet buyer gets, picking up where they stopped: which size, which city, or the details
 * the order still needs. Fixed texts filled from the shop's own data, never written by the AI. Null when the buyer should
 * be left alone, or when what they wanted is not for sale (any more).
 */
class FollowUpMessage
{
    /** They said no, or that they will come back by themselves. */
    private const LEAVE_ALONE = [
        LeadSignal::Refuses, LeadSignal::WillThink, LeadSignal::JustLooking, LeadSignal::TooExpensive, LeadSignal::DeliveryTooExpensive, LeadSignal::NotABuyer,
    ];

    private const THANKS = '/მადლობ|madlob|\bthank|\bthx\b|спасибо/iu';

    /** "ქუთაისში", "to Batumi": they named a place, also when nobody noted it as the city. */
    private const NAMES_PLACE = '/\p{L}{2,}ში(?:ც)?(?!\p{L})|\b[a-z]{3,}shi\b|\b(?:to|in) [a-z]{3,}|(?<!\p{L})в \p{L}{3,}/iu';

    public function __construct(private SignalReader $reader) {}

    public function for(ChatConversation $conversation, Shop $shop): ?string
    {
        $written = collect($conversation->currentMessages())
            ->filter(fn (array $message): bool => ! $message['fromShop'] && trim($message['text']) !== '')
            ->pluck('text');
        $items = $this->items($conversation);

        if ($items === [] || $this->wantsToBeLeftAlone($written, $shop)) {
            return null;
        }

        $variants = collect($items)->map(fn (array $item): ?Collection => $this->inStock($item));

        if ($variants->contains(null)) {
            return null;
        }

        $locale = $conversation->buyerLocale();

        if (count($items) > 1) {
            return __('Hi again! Do you still want to place your order? Send the missing details whenever it suits you and we will set it aside for you 😊', [], $locale);
        }

        return $this->aboutItem($items[0], $variants->first(), $conversation, $written, $shop, $locale);
    }

    /**
     * What they want; when the assistant noted no item (they only asked something), the one product in the post or photo they
     * wrote about last.
     *
     * @return list<array<string, mixed>>
     */
    private function items(ChatConversation $conversation): array
    {
        $noted = $conversation->extracted['items'] ?? [];

        if ($noted !== []) {
            return $noted;
        }

        $about = collect($conversation->currentMessages())->last(fn (array $message): bool => ! $message['fromShop'] && ($message['productIds'] ?? []) !== [])['productIds'] ?? [];
        $product = count($about) === 1 ? Product::query()->find($about[0]) : null;

        return $product === null ? [] : [['productId' => $product->id, 'name' => $product->name, 'size' => null, 'color' => null]];
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  Collection<int, ProductVariant>  $variants  In stock, of the size and color they chose so far
     * @param  Collection<int, string>  $written
     */
    private function aboutItem(array $item, Collection $variants, ChatConversation $conversation, Collection $written, Shop $shop, string $locale): string
    {
        $details = $conversation->extracted;
        $chosen = implode(', ', array_filter([$item['size'] ?? null, $item['color'] ?? null], filled(...)));
        $english = $locale === 'en' ? Product::query()->whereKey($item['productId'])->value('name_en') : null;
        $name = trim(filled($english) ? $english : (string) $item['name']).($chosen === '' ? '' : " ({$chosen})");

        $collects = ($details['delivery'] ?? null) === 'pickup';

        if (! $collects && blank($details['city'] ?? null) && blank($details['address'] ?? null) && ! $written->contains(fn (string $text): bool => preg_match(self::NAMES_PLACE, $text) === 1)
            && in_array(LeadSignal::AsksDelivery, $this->reader->read((string) $written->last(), ...$shop->kinds()), true)) {
            return __('Hi again! Are you still interested in :item? Which city should we deliver to? 😊', ['item' => $name], $locale);
        }

        foreach (['size', 'color'] as $option) {
            $choices = $variants->pluck($option)->filter()->unique();

            if (blank($item[$option] ?? null) && $choices->count() > 1) {
                return __('Hi again! Are you still interested in :item? We have: :options. Which one would you like? 😊', ['item' => $name, 'options' => $choices->implode(', ')], $locale);
            }
        }

        return ! $collects && blank($details['phone'] ?? null) && blank($details['address'] ?? null)
            ? __('Hi again! Are you still interested in :item? We have it. To order, send us your phone number and address 😊', ['item' => $name], $locale)
            : __('Hi again! Are you still interested in :item? We have it. Write to us and we will finish your order 😊', ['item' => $name], $locale);
    }

    /**
     * @param  Collection<int, string>  $written
     */
    private function wantsToBeLeftAlone(Collection $written, Shop $shop): bool
    {
        if ($written->contains(fn (string $text): bool => $this->reader->isAboutSomethingElse($text, ...$shop->kinds()))) {
            return true;
        }

        $last = (string) $written->last();

        // "Thanks!" and nothing else: they got what they asked for.
        return ($this->reader->isClosing($last) && preg_match(self::THANKS, $last) === 1)
            || $written->take(-2)->contains(fn (string $text): bool => array_intersect(array_column($this->reader->read($text, ...$shop->kinds()), 'name'), array_column(self::LEAVE_ALONE, 'name')) !== []);
    }

    /**
     * What can still be sold of what they chose; null when nothing can. A product without variants is always there.
     *
     * @param  array<string, mixed>  $item
     * @return Collection<int, ProductVariant>|null
     */
    private function inStock(array $item): ?Collection
    {
        $product = Product::query()->with('variants')->where('is_active', true)->find($item['productId'] ?? 0);

        if ($product === null) {
            return null;
        }

        $same = fn (mixed $wanted, mixed $has): bool => blank($wanted) || blank($has) || mb_strtolower(trim((string) $wanted)) === mb_strtolower(trim((string) $has));
        $left = $product->variants->filter(fn (ProductVariant $variant): bool => $variant->stock_qty > 0 && $same($item['size'] ?? null, $variant->size) && $same($item['color'] ?? null, $variant->color));

        return $left->isEmpty() && $product->variants->isNotEmpty() ? null : $left->values();
    }
}
