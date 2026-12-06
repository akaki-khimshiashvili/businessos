<?php

namespace App\Support;

use App\Enums\Currency;
use DateTimeZone;

/**
 * The countries a shop can sell from, asked at sign-up. Georgia gets everything built for Georgia (lari, +995 mobiles,
 * Georgian couriers, the 1% small-business tax, Georgian holidays); every other country sells in dollars or euros
 * with international phone numbers.
 */
class Countries
{
    public const GEORGIA = 'GE';

    /**
     * code => [English name, Georgian name, calling code, default currency, default time zone].
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    private const LIST = [
        'GE' => ['Georgia', 'საქართველო', '995', 'GEL', 'Asia/Tbilisi'],
        'AM' => ['Armenia', 'სომხეთი', '374', 'USD', 'Asia/Yerevan'],
        'AU' => ['Australia', 'ავსტრალია', '61', 'USD', 'Australia/Sydney'],
        'AT' => ['Austria', 'ავსტრია', '43', 'EUR', 'Europe/Vienna'],
        'AZ' => ['Azerbaijan', 'აზერბაიჯანი', '994', 'USD', 'Asia/Baku'],
        'BE' => ['Belgium', 'ბელგია', '32', 'EUR', 'Europe/Brussels'],
        'BG' => ['Bulgaria', 'ბულგარეთი', '359', 'EUR', 'Europe/Sofia'],
        'CA' => ['Canada', 'კანადა', '1', 'USD', 'America/Toronto'],
        'HR' => ['Croatia', 'ხორვატია', '385', 'EUR', 'Europe/Zagreb'],
        'CY' => ['Cyprus', 'კვიპროსი', '357', 'EUR', 'Asia/Nicosia'],
        'CZ' => ['Czechia', 'ჩეხეთი', '420', 'EUR', 'Europe/Prague'],
        'DK' => ['Denmark', 'დანია', '45', 'EUR', 'Europe/Copenhagen'],
        'EE' => ['Estonia', 'ესტონეთი', '372', 'EUR', 'Europe/Tallinn'],
        'FI' => ['Finland', 'ფინეთი', '358', 'EUR', 'Europe/Helsinki'],
        'FR' => ['France', 'საფრანგეთი', '33', 'EUR', 'Europe/Paris'],
        'DE' => ['Germany', 'გერმანია', '49', 'EUR', 'Europe/Berlin'],
        'GR' => ['Greece', 'საბერძნეთი', '30', 'EUR', 'Europe/Athens'],
        'HU' => ['Hungary', 'უნგრეთი', '36', 'EUR', 'Europe/Budapest'],
        'IE' => ['Ireland', 'ირლანდია', '353', 'EUR', 'Europe/Dublin'],
        'IL' => ['Israel', 'ისრაელი', '972', 'USD', 'Asia/Jerusalem'],
        'IT' => ['Italy', 'იტალია', '39', 'EUR', 'Europe/Rome'],
        'KZ' => ['Kazakhstan', 'ყაზახეთი', '7', 'USD', 'Asia/Almaty'],
        'LV' => ['Latvia', 'ლატვია', '371', 'EUR', 'Europe/Riga'],
        'LT' => ['Lithuania', 'ლიტვა', '370', 'EUR', 'Europe/Vilnius'],
        'LU' => ['Luxembourg', 'ლუქსემბურგი', '352', 'EUR', 'Europe/Luxembourg'],
        'MT' => ['Malta', 'მალტა', '356', 'EUR', 'Europe/Malta'],
        'MD' => ['Moldova', 'მოლდოვა', '373', 'EUR', 'Europe/Chisinau'],
        'NL' => ['Netherlands', 'ნიდერლანდები', '31', 'EUR', 'Europe/Amsterdam'],
        'NO' => ['Norway', 'ნორვეგია', '47', 'EUR', 'Europe/Oslo'],
        'PL' => ['Poland', 'პოლონეთი', '48', 'EUR', 'Europe/Warsaw'],
        'PT' => ['Portugal', 'პორტუგალია', '351', 'EUR', 'Europe/Lisbon'],
        'RO' => ['Romania', 'რუმინეთი', '40', 'EUR', 'Europe/Bucharest'],
        'RS' => ['Serbia', 'სერბეთი', '381', 'EUR', 'Europe/Belgrade'],
        'SK' => ['Slovakia', 'სლოვაკეთი', '421', 'EUR', 'Europe/Bratislava'],
        'SI' => ['Slovenia', 'სლოვენია', '386', 'EUR', 'Europe/Ljubljana'],
        'ES' => ['Spain', 'ესპანეთი', '34', 'EUR', 'Europe/Madrid'],
        'SE' => ['Sweden', 'შვედეთი', '46', 'EUR', 'Europe/Stockholm'],
        'CH' => ['Switzerland', 'შვეიცარია', '41', 'EUR', 'Europe/Zurich'],
        'TR' => ['Turkey', 'თურქეთი', '90', 'USD', 'Europe/Istanbul'],
        'UA' => ['Ukraine', 'უკრაინა', '380', 'USD', 'Europe/Kyiv'],
        'AE' => ['United Arab Emirates', 'არაბთა გაერთიანებული საამიროები', '971', 'USD', 'Asia/Dubai'],
        'GB' => ['United Kingdom', 'გაერთიანებული სამეფო', '44', 'EUR', 'Europe/London'],
        'US' => ['United States', 'ამერიკის შეერთებული შტატები', '1', 'USD', 'America/New_York'],
        'UZ' => ['Uzbekistan', 'უზბეკეთი', '998', 'USD', 'Asia/Tashkent'],
    ];

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_keys(self::LIST);
    }

    public static function exists(?string $code): bool
    {
        return $code !== null && isset(self::LIST[strtoupper($code)]);
    }

    public static function name(string $code, ?string $locale = null): string
    {
        $country = self::LIST[strtoupper($code)] ?? null;

        if ($country === null) {
            return strtoupper($code);
        }

        return ($locale ?? app()->getLocale()) === 'ka' ? $country[1] : $country[0];
    }

    /**
     * The English name, for AI prompts and logs.
     */
    public static function englishName(string $code): string
    {
        return self::name($code, 'en');
    }

    /**
     * The international calling code without "+": "995", "1", "44".
     */
    public static function callingCode(string $code): ?string
    {
        return self::LIST[strtoupper($code)][2] ?? null;
    }

    public static function defaultCurrency(string $code): Currency
    {
        return Currency::from(self::LIST[strtoupper($code)][3] ?? 'USD');
    }

    public static function defaultTimezone(string $code): string
    {
        return self::LIST[strtoupper($code)][4] ?? 'UTC';
    }

    /**
     * The time zones a shop in this country can pick, the usual one first.
     *
     * @return list<string>
     */
    public static function timezones(string $code): array
    {
        $code = strtoupper($code);
        $zones = DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $code);
        $default = self::defaultTimezone($code);

        return array_values(array_unique([$default, ...$zones]));
    }

    /**
     * Every country for the sign-up and settings pickers, Georgia first, the rest by name in the given language.
     *
     * @return list<array{code: string, name: string, callingCode: string, currency: string, currencies: list<string>}>
     */
    public static function options(?string $locale = null): array
    {
        $options = [];

        foreach (self::LIST as $code => $country) {
            $options[] = [
                'code' => $code,
                'name' => self::name($code, $locale),
                'callingCode' => $country[2],
                'currency' => $country[3],
                'currencies' => array_map(fn (Currency $currency): string => $currency->value, Currency::forCountry($code)),
            ];
        }

        $georgia = array_shift($options);
        usort($options, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return [$georgia, ...$options];
    }
}
