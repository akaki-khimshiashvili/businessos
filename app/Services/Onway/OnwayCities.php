<?php

namespace App\Services\Onway;

/**
 * Onway.ge's own list of destinations (onway-cities.json): the ids are what its API accepts as from_city_id / to_city_id.
 * Districts and villages are written "თბილისი > წყნეთი".
 */
class OnwayCities
{
    /** @var list<array{id: int, name: string}>|null */
    private static ?array $cities = null;

    /**
     * @return list<array{id: int, name: string}>
     */
    public static function all(): array
    {
        if (self::$cities === null) {
            $decoded = json_decode((string) file_get_contents(__DIR__.'/onway-cities.json'), true);
            self::$cities = array_map(fn (array $city): array => ['id' => (int) $city['id'], 'name' => (string) $city['name']], is_array($decoded) ? array_values($decoded) : []);
        }

        return self::$cities;
    }

    /**
     * @return array{id: int, name: string}|null
     */
    public static function find(int $id): ?array
    {
        foreach (self::all() as $city) {
            if ($city['id'] === $id) {
                return $city;
            }
        }

        return null;
    }

    /**
     * The destination a typed city means, or null when it is unknown or ambiguous. In this order, the first step that
     * finds exactly one wins: the whole name; the part before " > " (typed "თბილისი" for "თბილისი > კოჯორი" is many, so
     * only a destination written that way once); the part after it ("წყნეთი").
     *
     * @return array{id: int, name: string}|null
     */
    public static function matchByName(string $typed): ?array
    {
        $typed = mb_strtolower(trim($typed));

        if ($typed === '') {
            return null;
        }

        $parts = fn (array $city): array => array_map(fn (string $part): string => mb_strtolower(trim($part)), explode(' > ', $city['name']));
        $steps = [
            fn (array $city): bool => mb_strtolower($city['name']) === $typed,
            fn (array $city): bool => $parts($city)[0] === $typed,
            fn (array $city): bool => count($parts($city)) > 1 && $parts($city)[count($parts($city)) - 1] === $typed,
        ];

        foreach ($steps as $matches) {
            $found = array_values(array_filter(self::all(), $matches));

            if (count($found) === 1) {
                return $found[0];
            }

            if (count($found) > 1) {
                return null;
            }
        }

        return null;
    }
}
