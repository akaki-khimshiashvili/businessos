<?php

namespace App\Support;

use Carbon\Translator as CarbonTranslator;

/**
 * Georgian dates as a Georgian would write them. Carbon's own Georgian names are in the "on Monday" form (ორშაბათს,
 * and a month alone as დეკემბერს), and a sentence cannot simply glue an ending to a date: "14 დეკემბერი-მდე" is wrong.
 * The same rules for the React side live in resources/js/lib/georgian-dates.ts.
 */
class GeorgianDates
{
    /**
     * Each month with its "on" (-ს), "until" (-მდე) and "from" (-დან) forms.
     *
     * @var array<string, array{ს: string, მდე: string, დან: string}>
     */
    private const MONTHS = [
        'იანვარი' => ['ს' => 'იანვარს', 'მდე' => 'იანვრამდე', 'დან' => 'იანვრიდან'],
        'თებერვალი' => ['ს' => 'თებერვალს', 'მდე' => 'თებერვლამდე', 'დან' => 'თებერვლიდან'],
        'მარტი' => ['ს' => 'მარტს', 'მდე' => 'მარტამდე', 'დან' => 'მარტიდან'],
        'აპრილი' => ['ს' => 'აპრილს', 'მდე' => 'აპრილამდე', 'დან' => 'აპრილიდან'],
        'მაისი' => ['ს' => 'მაისს', 'მდე' => 'მაისამდე', 'დან' => 'მაისიდან'],
        'ივნისი' => ['ს' => 'ივნისს', 'მდე' => 'ივნისამდე', 'დან' => 'ივნისიდან'],
        'ივლისი' => ['ს' => 'ივლისს', 'მდე' => 'ივლისამდე', 'დან' => 'ივლისიდან'],
        'აგვისტო' => ['ს' => 'აგვისტოს', 'მდე' => 'აგვისტომდე', 'დან' => 'აგვისტოდან'],
        'სექტემბერი' => ['ს' => 'სექტემბერს', 'მდე' => 'სექტემბრამდე', 'დან' => 'სექტემბრიდან'],
        'ოქტომბერი' => ['ს' => 'ოქტომბერს', 'მდე' => 'ოქტომბრამდე', 'დან' => 'ოქტომბრიდან'],
        'ნოემბერი' => ['ს' => 'ნოემბერს', 'მდე' => 'ნოემბრამდე', 'დან' => 'ნოემბრიდან'],
        'დეკემბერი' => ['ს' => 'დეკემბერს', 'მდე' => 'დეკემბრამდე', 'დან' => 'დეკემბრიდან'],
    ];

    /**
     * Makes Carbon write weekdays and months on their own in their plain form: "ორშაბათი, 14 დეკემბერი".
     */
    public static function usePlainCarbonNames(): void
    {
        $georgian = CarbonTranslator::get('ka');
        $names = $georgian->getMessages('ka');

        $georgian->setTranslations([
            'weekdays' => $names['weekdays_standalone'],
            'months_standalone' => $names['months'],
        ]);
    }

    /**
     * Puts a date that a sentence added an ending to into the right form: "14 დეკემბერი-მდე" → "14 დეკემბრამდე",
     * "27 ნოემბერი 2027-ს" → "2027 წლის 27 ნოემბერს".
     */
    public static function inflect(string $text): string
    {
        if (! str_contains($text, '-')) {
            return $text;
        }

        $months = implode('|', array_keys(self::MONTHS));

        return preg_replace_callback(
            "/(?<!\d)(\d{1,2}) ({$months})(?: (\d{4}))?-(ს|მდე|დან)(?!\p{L})/u",
            fn (array $match): string => ($match[3] !== '' ? "{$match[3]} წლის " : '')."{$match[1]} ".self::MONTHS[$match[2]][$match[4]],
            $text,
        ) ?? $text;
    }
}
