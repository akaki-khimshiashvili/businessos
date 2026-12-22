<?php

namespace App\Support;

use App\Models\Shop;
use App\Support\Tenancy\CurrentShop;

/**
 * The everyday words of an appointments business. The booking engine speaks like a clinic (doctor, patient, clinic);
 * for a barbershop, salon or studio those words are swapped for specialist, client and business, in English and in
 * Georgian (stem swaps, so the case endings stay right). A clinic and every other business are left untouched.
 * The same table lives in resources/js/lib/terms.ts: change both together.
 */
final class Terms
{
    /** @var array<string, string> English: whole words, matched case-insensitively, the case of the first letter is kept. */
    private const ENGLISH = [
        'doctors' => 'specialists',
        'doctor' => 'specialist',
        'patients' => 'clients',
        'patient' => 'client',
        'clinics' => 'businesses',
        'clinic' => 'business',
    ];

    /** @var array<string, string> Georgian: longest stems first. */
    private const GEORGIAN = [
        'ექიმმ' => 'სპეციალისტმ',
        'ექიმ' => 'სპეციალისტ',
        'პაციენტმ' => 'კლიენტმ',
        'პაციენტ' => 'კლიენტ',
        'კლინიკაში' => 'ბიზნესში',
        'კლინიკამ' => 'ბიზნესმა',
        'კლინიკას' => 'ბიზნესს',
        'კლინიკის' => 'ბიზნესის',
        'კლინიკა' => 'ბიზნესი',
    ];

    private function __construct(private readonly bool $active) {}

    public static function forShop(?Shop $shop): self
    {
        return new self($shop?->isAppointments() === true);
    }

    /**
     * The swaps switched on or off by a plain flag, for code that carries no shop (queued mail).
     */
    public static function when(bool $active): self
    {
        return new self($active);
    }

    /**
     * The words of the shop the signed-in person (or the public page being read) works in.
     */
    public static function current(): self
    {
        return self::forShop(app(CurrentShop::class)->get());
    }

    public static function inactive(): self
    {
        return new self(false);
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * The text with the clinic words swapped; unchanged for a clinic or a shop.
     */
    public function apply(string $text): string
    {
        if (! $this->active || $text === '') {
            return $text;
        }

        $text = preg_replace_callback(
            '/(?<!:)\b('.implode('|', array_keys(self::ENGLISH)).')\b/iu',
            function (array $match): string {
                $swapped = self::ENGLISH[mb_strtolower($match[1])];

                return mb_strtoupper(mb_substr($match[1], 0, 1)) === mb_substr($match[1], 0, 1)
                    ? mb_strtoupper(mb_substr($swapped, 0, 1)).mb_substr($swapped, 1)
                    : $swapped;
            },
            $text,
        ) ?? $text;

        return strtr($text, self::GEORGIAN);
    }

    /**
     * Translate with __(), swap the words, then fill the :placeholders (so a shop named "Clinic X" keeps its name).
     *
     * @param  array<string, string|int|float>  $replace
     */
    public function t(string $key, array $replace = []): string
    {
        $text = $this->apply(__($key));

        foreach ($replace as $name => $value) {
            $text = str_replace(':'.$name, (string) $value, $text);
        }

        return $text;
    }
}
