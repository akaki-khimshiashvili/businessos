<?php

namespace App\Services\Website;

use App\Models\Product;
use App\Models\ShopWebsite;

/**
 * Finds links to the shop's own website in a buyer's message ("…ninos-butiki.netlify.app/p/2-shavi-kaba"): the buyer
 * pressed "Order" on the website, which copies the product's link, and pasted it into the chat.
 */
class StorefrontLinks
{
    /**
     * The current shop's products linked in the text (at most five, in the order they appear).
     *
     * @return list<int>
     */
    public function productIds(string $text): array
    {
        if (! str_contains($text, '/p/')) {
            return [];
        }

        $website = ShopWebsite::query()->first();

        if ($website === null) {
            return [];
        }

        // The site's own address, or this app's /s/{name} pages; a link to another shop's site never matches.
        $name = preg_quote($website->subdomain, '#');

        if (preg_match_all('#'.$name.'(?:\.[a-z0-9.-]+)?/(?:[^\s/]+/)?p/(\d+)#i', $text, $matches) === 0) {
            return [];
        }

        $ids = array_slice(array_values(array_unique(array_map('intval', $matches[1]))), 0, 5);
        $known = Product::query()->whereKey($ids)->pluck('id')->all();

        return array_values(array_filter($ids, fn (int $id): bool => in_array($id, $known, true)));
    }
}
