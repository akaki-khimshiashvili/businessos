<?php

namespace App\Services\Assistant;

/**
 * Ready answers to a message that only says thank you or goodbye. These are the lines the model gets wrong most
 * ("არაფერს. კარგი დღე გისურვებთ") and they never need thinking, so they are written here and sent without asking it.
 *
 * Only a message that is nothing but the sign-off matches: "მადლობა, და რა ღირს?" is a question for the assistant.
 */
class SignOffReplies
{
    private const THANKS = [
        'ka' => '(?:დიდი |უღრმესი )?(?:გმადლობთ|გმადლობ|მადლობა|მადლობთ)(?: დიდი)?(?: ძალიან)?(?: პასუხისთვის| ინფორმაციისთვის)?|(?:didi )?(?:g?madloba|g?madlobt)(?: didi)?|მერსი|mersi',
        'en' => 'thanks?(?: you)?(?: so much| very much| a lot)?|thx|ty',
        'ru' => '(?:большое )?спасибо(?: большое)?|спс|благодарю',
    ];

    private const BYE = [
        'ka' => 'ნახვამდის|კარგად(?: იყავით)?|დროებით|naxvamdis|nakhvamdis|kargad(?: iyavit)?',
        'en' => 'bye(?: bye)?|goodbye|good bye|see you|have a (?:nice|good) day',
        'ru' => 'до свидания|пока|всего доброго|хорошего дня',
    ];

    /** Words that may stand next to a thank you or a goodbye without changing what the message is. */
    private const FILLER = 'კარგი|კაი|არა|ok|okay|okey|kai|kargi|ara|no|ок|хорошо|нет';

    /** @var array<string, array{thanks: string, bye: string}> */
    private const LINES = [
        'ka' => ['thanks' => 'არაფრის! კარგ დღეს გისურვებთ 😊', 'bye' => 'ნახვამდის! კარგ დღეს გისურვებთ 😊'],
        'en' => ['thanks' => 'You’re welcome! Have a nice day 😊', 'bye' => 'Goodbye! Have a nice day 😊'],
        'ru' => ['thanks' => 'Пожалуйста! Хорошего дня 😊', 'bye' => 'До свидания! Хорошего дня 😊'],
    ];

    /**
     * The ready answer and the language it is in, or null when the message is anything more than a sign-off.
     *
     * @return array{reply: string, language: string}|null
     */
    public static function for(string $text): ?array
    {
        // A question mark always means there is something to answer.
        if (str_contains($text, '?')) {
            return null;
        }

        $words = trim((string) preg_replace('/[^\p{L}]+/u', ' ', mb_strtolower($text)));

        if ($words === '' || mb_strlen($words) > 80) {
            return null;
        }

        foreach (self::LINES as $language => $lines) {
            $thanks = self::THANKS[$language];
            $bye = self::BYE[$language];
            $part = "(?:{$thanks}|{$bye}|".self::FILLER.')';

            if (preg_match("/^{$part}(?: {$part})*$/u", $words) !== 1) {
                continue;
            }

            if (preg_match("/(?<!\\p{L})(?:{$thanks})(?!\\p{L})/u", $words) === 1) {
                return ['reply' => $lines['thanks'], 'language' => $language];
            }

            if (preg_match("/(?<!\\p{L})(?:{$bye})(?!\\p{L})/u", $words) === 1) {
                return ['reply' => $lines['bye'], 'language' => $language];
            }
        }

        return null;
    }
}
