<?php

namespace App\Services\Website;

use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Services\Website\Hosts\SiteHostException;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Str;

/**
 * The name in a website's address (ninos-butiki → ninos-butiki.netlify.app): made from the shop's name, kept in step
 * with it when the shop is renamed, and close alternatives when the name someone wants is already taken.
 */
class WebsiteAddresses
{
    public const MIN = 3;

    public const MAX = 40;

    public function __construct(private WebsitePublisher $publisher, private CurrentShop $currentShop) {}

    /**
     * Lower case, spaces and underscores as dashes, no dashes at the ends.
     */
    public static function normalize(string $name): string
    {
        return trim((string) preg_replace('/[\s_]+/', '-', mb_strtolower(trim($name))), '-');
    }

    /**
     * The address a shop's name makes: Georgian spelled in Latin letters ("ნინოს ბუტიკი" → "ninos-butiki").
     */
    public static function fromName(string $name): string
    {
        return trim(Str::limit(self::normalize(Str::slug(Transliterator::latin($name))), self::MAX, ''), '-');
    }

    /**
     * Whether the name can be an address at all (Latin letters, digits and single dashes).
     */
    public static function isValid(string $name): bool
    {
        return mb_strlen($name) >= self::MIN && mb_strlen($name) <= self::MAX
            && preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $name) === 1
            && ! str_contains($name, '--');
    }

    /**
     * Whether another shop already uses the name (or it is one we keep).
     */
    public function isTaken(string $name): bool
    {
        return in_array($name, ShopWebsite::RESERVED, true)
            || ShopWebsite::withoutGlobalScope(ShopScope::class)->where('subdomain', $name)->where('shop_id', '!=', $this->currentShop->id())->exists();
    }

    /**
     * Free names close to the one wanted: with the shop's city, "-ge", "-store"… then numbers.
     *
     * @return list<string>
     */
    public function alternatives(string $wanted, ?string $city = null, int $limit = 3): array
    {
        $free = [];

        foreach (self::variants($wanted, $city) as $candidate) {
            if (count($free) >= $limit) {
                break;
            }

            if (self::isValid($candidate) && ! $this->isTaken($candidate)) {
                $free[] = $candidate;
            }
        }

        return $free;
    }

    /**
     * Every alternative of a name, in the order they are offered.
     *
     * @return list<string>
     */
    private static function variants(string $wanted, ?string $city): array
    {
        $base = trim(Str::limit($wanted, self::MAX - 8, ''), '-');
        $city = $city !== null ? self::fromName($city) : '';

        return array_values(array_unique(array_filter([
            $city !== '' && ! str_contains($base, $city) ? $base.'-'.$city : null,
            $base.'-ge',
            $base.'-store',
            $base.'-online',
            ...array_map(fn (int $number): string => $base.'-'.$number, range(2, 9)),
        ])));
    }

    /**
     * After the shop is renamed: moves the website to the new name's address, or the closest free one, when the owner
     * keeps the address in step with the name. Returns the new address name, or null when nothing changed.
     *
     * @throws SiteHostException when no free address could be claimed (the website keeps its old one)
     */
    public function followShopName(Shop $shop, ShopWebsite $website): ?string
    {
        $wanted = self::fromName($shop->name);

        if (! $website->followsShopName() || ! self::isValid($wanted)) {
            return null;
        }

        // Already there, or on an alternative of it (taken before): nothing to move.
        if ($website->subdomain === $wanted || in_array($website->subdomain, self::variants($wanted, $shop->city), true)) {
            return null;
        }

        foreach ([$wanted, ...$this->alternatives($wanted, $shop->city, 5)] as $candidate) {
            if (! self::isValid($candidate) || $this->isTaken($candidate)) {
                continue;
            }

            try {
                $this->publisher->chooseAddress($shop, $candidate, $website, fn (): array => []);

                return $candidate;
            } catch (SiteHostException $exception) {
                // Someone outside this app has it on the host: try the next one. Anything else is the host failing.
                if (! $exception->isNameTaken()) {
                    throw $exception;
                }
            }
        }

        throw SiteHostException::nameTaken();
    }
}
