<?php

namespace App\Services\Assistant;

use App\Enums\ConsentAnswer;

/**
 * Reads a patient's answer to the consent question without any AI, however it is spelled: in Georgian, Latin or Cyrillic
 * letters, with typos, stretched letters or the wrong keyboard on.
 *
 * Words are compared by sound (see sound()), and longer ones may be a letter or two off. Every word of the message has to
 * be a known one: consent has to be unmistakable, so "yes, but..." and anything unclear is asked again, and a word as
 * close to a no as to a yes is never a yes.
 */
final class ConsentWords
{
    /** Agreeing in so many words: clear whatever was said just before. */
    private const AGREE = [
        'თანახმა', 'თანახმავარ', 'ვართანახმა', 'ვეთანხმები', 'ვეთანხმებით', 'გეთანხმები', 'გეთანხმებით', 'ვთანხმდები', 'დათანახმებული', 'თანახმანი',
        'tanaxma', 'tanakma', 'tanahma', 'tanaxmavar', 'vetanxmebi', 'getanxmebit',
        'agree', 'agreed', 'agre', 'agrea', 'agere', 'argee', 'agrree', 'consent',
        'согласен', 'согласна', 'согласны', 'согласенна',
    ];

    /** Not agreeing, run together into one word. */
    private const DISAGREE = [
        'არვარ', 'არავარ', 'აღარვარ', 'ართანახმა', 'არვართანახმა', 'არავართანახმა', 'ართანახმავარ', 'თანახმარ', 'თანახმაარ', 'თანახმაარა', 'თანახმაარვარ', 'თანახმაარავარ',
        'არვეთანხმები', 'არგეთანხმებით', 'არავეთანხმები', 'ვერვეთანხმები', 'უარვყოფ', 'disagree', 'disagreed', 'dontagree', 'notagree',
        'несогласен', 'несогласна', 'несогласны',
    ];

    /** Clear only as the answer to the question itself. */
    private const YES = [
        'კი', 'კიკი', 'კიბატონო', 'დიახ', 'დიახახ', 'დიხ', 'დაიხ', 'დია', 'დიახაც', 'ჰო', 'ხო', 'ვადასტურებ', 'თანხმობა', 'თანხმობას', 'რასაკვირველია', 'რათქმაუნდა',
        'ki', 'ki', 'diax', 'diakh', 'diah', 'diaq', 'diag', 'diakx', 'diax', 'xo', 'ho', 'vadastureb', 'ratqmaunda', 'ratkmaunda',
        'yes', 'yess', 'yes', 'yse', 'yeah', 'yea', 'yeh', 'yep', 'yup', 'yas', 'sure', 'absolutely', 'ofcourse', 'confirm', 'confirmed',
        'да', 'дада', 'конечно', 'подтверждаю',
    ];

    private const NO = ['არა', 'არაა', 'არარა', 'უარი', 'უარს', 'ara', 'uari', 'no', 'nope', 'nop', 'nah', 'noo', 'нет', 'неа', 'отказ', 'отказываюсь', 'против'];

    /** Turns the word it stands with around. */
    private const NOT = ['არ', 'აღარ', 'ვერ', 'არც', 'ar', 'agar', 'aghar', 'ver', 'not', 'dont', 'donot', 'cant', 'cannot', 'wont', 'never', 'не', 'никогда'];

    private const PERSON = [
        'ოპერატორი', 'ოპერატორს', 'ოპერატორთან', 'ოპერატორის', 'ადამიანი', 'ადამიანს', 'ადამიანთან', 'თანამშრომელი', 'თანამშრომელს', 'თანამშრომელთან', 'მენეჯერი', 'ადმინისტრატორი',
        'operator', 'operatori', 'person', 'human', 'manager', 'оператор', 'оператора', 'оператором', 'человек', 'человека', 'человеком', 'менеджер',
    ];

    /** Say nothing on their own and do not change an answer they come with. */
    private const FILLER = [
        'ვარ', 'მე', 'ბატონო', 'ქალბატონო', 'გმადლობთ', 'გმადლობ', 'მადლობა', 'მადლობთ', 'გთხოვთ', 'კარგი', 'მინდა', 'მსურს', 'ამაზე', 'მაგაზე', 'სრულიად', 'სავსებით', 'ვაცხადებ', 'გაძლევთ', 'ვამბობ', 'გამარჯობა', 'მოთხოვნა', 'ვითხოვ', 'var', 'me', 'gmadlobt', 'minda',
        'i', 'im', 'am', 'ok', 'okay', 'okey', 'oki', 'please', 'pls', 'plz', 'thanks', 'thank', 'you', 'thx', 'hi', 'hello', 'fully', 'want',
        'я', 'на', 'хорошо', 'ок', 'окей', 'спасибо', 'пожалуйста', 'полностью', 'хочу', 'здравствуйте',
    ];

    /** After "I agree": a condition or a doubt, so not a plain yes. */
    private const CONDITION = [
        'მაგრამ', 'ოღონდ', 'თუ', 'ჯერ', 'მხოლოდ', 'რომ', 'გარდა', 'სანამ', 'ხუმრობა', 'magram', 'ogond', 'oghond', 'tu', 'jer', 'mxolod', 'rom', 'garda', 'sanam',
        'but', 'if', 'only', 'except', 'unless', 'until', 'first', 'before', 'that', 'with', 'or', 'however', 'though',
        'но', 'если', 'только', 'кроме', 'сначала', 'или', 'ли', 'пока', 'что', 'чтобы', 'однако',
    ];

    /** Taking something back, next to a word for consent. */
    private const TAKE_BACK = ['ვაუქმებ', 'ვაუქმებთ', 'გავაუქმო', 'გავაუქმებ', 'გავაუქმოთ', 'გააუქმეთ', 'გააუქმე', 'გაუქმება', 'გამიუქმეთ', 'ვაუკმებ', 'withdraw', 'withdrow', 'revoke', 'cancel', 'отзываю', 'отозвать', 'отменяю'];

    private const CONSENT = ['თანხმობა', 'თანხმობას', 'თანხმობის', 'თანახმობა', 'თანახმობას', 'consent', 'согласие', 'согласия'];

    /** One spelling for each sound; the longest match wins. */
    private const SOUNDS = [
        'ა' => 'a', 'ბ' => 'b', 'გ' => 'g', 'დ' => 'd', 'ე' => 'e', 'ვ' => 'v', 'ზ' => 'z', 'თ' => 't', 'ი' => 'i', 'კ' => 'k', 'ლ' => 'l', 'მ' => 'm', 'ნ' => 'n', 'ო' => 'o', 'პ' => 'p', 'ჟ' => 'j',
        'რ' => 'r', 'ს' => 's', 'ტ' => 't', 'უ' => 'u', 'ფ' => 'p', 'ქ' => 'k', 'ღ' => 'g', 'ყ' => 'k', 'შ' => 's', 'ჩ' => 'c', 'ც' => 'c', 'ძ' => 'z', 'წ' => 'c', 'ჭ' => 'c', 'ხ' => 'x', 'ჯ' => 'j', 'ჰ' => 'x',
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e', 'ж' => 'j', 'з' => 'z', 'и' => 'i', 'й' => 'i', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p',
        'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u', 'ф' => 'p', 'х' => 'x', 'ц' => 'c', 'ч' => 'c', 'ш' => 's', 'щ' => 's', 'ъ' => '', 'ы' => 'i', 'ь' => '', 'э' => 'e', 'ю' => 'iu', 'я' => 'ia',
        'kh' => 'x', 'gh' => 'g', 'sh' => 's', 'ch' => 'c', 'ts' => 'c', 'tz' => 'c', 'dz' => 'z', 'zh' => 'j', 'ph' => 'p', 'th' => 't', 'h' => 'x', 'q' => 'k', 'w' => 'v', 'f' => 'p', 'y' => 'i',
    ];

    private const LATIN_KEYS = 'qwertyuiopasdfghjklzxcvbnm';

    private const RUSSIAN_KEYS = 'йцукенгшщзфывапролдячсмить';

    private const WITHDRAW = '/თანხმობ\p{L}*\s+(?:\p{L}+\s+)?(?:ვაუქმებ|გავაუქმ|გააუქმ|გაუქმ|უკან)|(?:ვაუქმებ|გავაუქმ\p{L}*|გააუქმეთ|გაუქმება)\s+(?:\p{L}+\s+)?თანხმობ|აღარ ვარ თანახმა|აღარ ვეთანხმები|(?:withdraw|revoke|cancel)\s+(?:my\s+)?consent|no longer (?:agree|consent)|отзываю\s+(?:\p{L}+\s+)?согласи|больше не соглас/iu';

    /** Deleting something, next to what is deleted (data, information, the whole chat). Cancelling a visit is not this. */
    private const DELETE_DATA = '/(?:წაშალ|წაშლ|წამიშალ|წამიშლ)[^.!?\n]{0,60}(?:მონაცემ|ინფორმაცი|მიმოწერ|ჩატ|შეტყობინებებ)|(?:მონაცემ|ინფორმაცი|მიმოწერ|ჩატ|შეტყობინებებ)[^.!?\n]{0,60}(?:წაშალ|წაშლ|წამიშალ|წამიშლ)'
        .'|(?:washal|washl|cashal|cashl|tsashal|tsashl|wamishal|tsamishal)[^.!?\n]{0,60}(?:monacem|monatsem|informaci|informatsi|mimocer|mimower|mimotser|chat)|(?:monacem|monatsem|informaci|informatsi|mimocer|mimower|mimotser|chat)[^.!?\n]{0,60}(?:washal|washl|cashal|cashl|tsashal|tsashl|wamishal|tsamishal)'
        .'|\b(?:delete|erase|remove)\b[^.!?\n]{0,40}\b(?:data|information|info|chats?|messages|conversations?|records?)\b|\b(?:data|information|info|chats?|messages|conversations?|records?)\b[^.!?\n]{0,40}\b(?:deleted|erased|removed)\b|\bright to be forgotten\b'
        .'|(?:удали|стереть|сотрите|сотри)\p{L}*[^.!?\n]{0,40}(?:данн|информаци|переписк|чат|сообщения)|(?:данн|информаци|переписк|чат|сообщения)\p{L}*[^.!?\n]{0,40}(?:удали|стереть|сотрите|сотри)/iu';

    /** An age from 1 to 17 (not the end of a bigger number), in digits or, for teenagers, in words. */
    private const MINOR_AGE = '(?<!\d)(?<!\d[.,])(?:1[0-7]|[1-9])';

    private const MINOR_AGE_WORDS = '(?<!\p{L})(?<!ოცდა )(?:თერთმეტი|თორმეტი|ცამეტი|თოთხმეტი|თხუთმეტი|თექვსმეტი|ჩვიდმეტი)';

    /** Nothing more said about the number: "15-ის ვარ ჩაწერილი" is a booking for the 15th, not an age. */
    private const AGE_ENDS = '(?=\s*(?:$|[.,!;\n]|(?:და|da)\s))';

    /** The writer's own age only: "my son is 15" is a parent writing. */
    private const UNDERAGE = '/(?:'.self::MINOR_AGE.'|'.self::MINOR_AGE_WORDS.')\s*(?:წლის\s+ვარ(?!\p{L})|-?\s?ის\s+ვარ'.self::AGE_ENDS.')'
        .'|(?<!\p{L})(?<!არ )ვარ\s+(?:'.self::MINOR_AGE.'|'.self::MINOR_AGE_WORDS.')\s*წლის'.self::AGE_ENDS
        .'|(?<!\d)18\s*(?:წლის\s+(?:ჯერ\s+)?არ\s+ვარ(?!\p{L})|(?:-?\s?ის\s+)?(?:ჯერ\s+)?არ\s+ვარ'.self::AGE_ENDS.')'
        .'|(?<!\p{L})არ\s+ვარ\s+(?:ჯერ\s+)?18(?:\s*წლის)?'.self::AGE_ENDS.'|(?<!\p{L})არასრულწლოვანი\s+ვარ(?!\p{L})'
        .'|'.self::MINOR_AGE.'\s*(?:(?:w|ts|c)\'?lis\s+var(?!\p{L})|-?\s?is\s+var'.self::AGE_ENDS.')'
        .'|(?<!\d)18\s*(?:(?:w|ts|c)\'?lis\s+(?:jer\s+)?ar\s+var(?!\p{L})|(?:-?\s?is\s+)?(?:jer\s+)?ar\s+var'.self::AGE_ENDS.')|(?<!\p{L})arasrul(?:w|ts|c)lovani\s+var(?!\p{L})'
        .'|(?<!\p{L})(?:i[\'’]?m|i am)\s+(?:only\s+|just\s+)?(?:'.self::MINOR_AGE.'\s*-?\s*(?:years?\s*-?\s*old|y\.?\/?o)(?!\p{L})|(?:1[0-7]|thirteen|fourteen|fifteen|sixteen|seventeen)(?:\s+years?\s+old|(?=\s*(?:$|[.!;\n]|,(?!\d)))))'
        .'|(?<!\p{L})(?:i[\'’]?m|i am)\s+(?:(?:still\s+)?under\s+(?:18|eighteen)|not\s+(?:yet\s+)?18|(?:still\s+)?a\s+minor|underage)(?![\p{L}\d])'
        .'|(?<!\p{L})мне\s+(?:только\s+|всего\s+)?'.self::MINOR_AGE.'\s*(?:лет|год|года)(?!\p{L})(?!\s+назад)|(?<!\p{L})мне\s+(?:ещ[её]\s+)?нет\s+(?:ещ[её]\s+)?18(?!\d)|(?<!\p{L})я\s+(?:ещ[её]\s+)?несовершеннолетн/iu';

    /**
     * @param  bool  $answersQuestion  The message came right after the question, so a bare "yes" is an answer to it
     */
    public static function read(string $text, bool $answersQuestion): ?ConsentAnswer
    {
        $answer = self::answer($text) ?? self::answer(self::otherKeyboard($text));

        if ($answer === 'agree' || ($answersQuestion && ($answer === 'yes' || self::agreesAndSaysMore($text)))) {
            return ConsentAnswer::Granted;
        }

        return $answersQuestion && ($answer === 'no' || ($answer === null && RuleBasedChatAssistant::asksForPerson($text))) ? ConsentAnswer::Declined : null;
    }

    /**
     * A clear "I agree" and then something else: a question, a name, a phone number ("თანახმა ვარ, რა ღირს?"). Nothing
     * unknown may come before it, and no refusal, condition or doubt after it. A bare "yes" is not enough here.
     */
    public static function agreesAndSaysMore(string $text): bool
    {
        // The words up to the first question mark: "თანახმა ვარ? რა ღირს" asks about agreeing.
        $words = self::words(explode('?', $text)[0]);
        $kinds = array_map(self::kind(...), $words);
        $at = array_search('agree', $kinds, true);

        if (self::answer($text) !== null || $at === false || array_diff(array_slice($kinds, 0, $at), ['yes', 'filler']) !== []) {
            return false;
        }

        // "თანახმა" goes with "ვარ" right next to it: anything in between may be a misspelled "არ".
        if (str_starts_with($words[$at], 'tan') && ! str_ends_with($words[$at], 'var') && ($words[$at + 1] ?? '') !== 'var' && ($at === 0 || $words[$at - 1] !== 'var')) {
            return false;
        }

        $more = array_slice($words, $at + (($words[$at + 1] ?? '') === 'var' ? 2 : 1));

        // One stray short word is more likely a typo than another subject.
        return $more !== [] && strlen(implode('', $more)) >= 4
            && array_all($more, fn (string $word): bool => ! in_array(self::kind($word), ['not', 'no', 'disagree', 'person'], true)
                && ! str_starts_with($word, 'ara') && self::distance($word, self::CONDITION) === null);
    }

    public static function withdraws(string $text): bool
    {
        if (preg_match(self::WITHDRAW, $text) === 1) {
            return true;
        }

        $words = self::words($text);
        $has = fn (array $list): bool => array_any($words, fn (string $word): bool => self::distance($word, $list) !== null);

        return ($has(self::TAKE_BACK) && $has(self::CONSENT)) || (in_array('agar', $words, true) && $has(self::AGREE));
    }

    /**
     * "agree", "yes" or "no"; null when any word is not a known one or they contradict each other.
     */
    private static function answer(string $text): ?string
    {
        // "Do I agree?" is not agreeing, and "tanaxmaavar" may be "tanaxma ar var" with a letter missing.
        $letters = strtr((string) preg_replace('/[^\p{L}]+/u', '', mb_strtolower($text)), self::SOUNDS);

        if (str_contains($text, '?') || preg_match('/xma{2,}v/', $letters) === 1) {
            return null;
        }

        $words = self::words($text);
        $kinds = array_map(self::kind(...), $words);

        if ($words === [] || in_array(null, $kinds, true)) {
            // A word broken in two ("tana xma var"): only when it reads exactly right put together.
            $joined = self::collapse(implode('', $words));

            return match (true) {
                self::distance($joined, self::AGREE) === 0 => 'agree',
                self::distance($joined, self::YES) === 0 => 'yes',
                self::distance($joined, self::DISAGREE) === 0 => 'no',
                default => null,
            };
        }

        $has = fn (string $kind): bool => in_array($kind, $kinds, true);
        $negated = $has('not') || $has('disagree');

        return match (true) {
            $has('yes') && ($negated || $has('no') || $has('person')) => null,
            $has('agree') && $has('person') => null,
            // "არა ვარ თანახმა" is a no; "არა, თანახმა ვარ" could be either.
            $has('agree') && $has('no') && ! $negated => str_contains(' '.implode(' ', $words).' ', ' ara var ') ? 'no' : null,
            $has('agree') && ! $negated => 'agree',
            $has('yes') => 'yes',
            // "I do not want an operator" says nothing about the AI.
            $has('person') && $negated && ! $has('no') => null,
            $negated || $has('no') || $has('person') => 'no',
            default => null,
        };
    }

    private static function kind(string $word): ?string
    {
        $lists = ['filler' => self::FILLER, 'not' => self::NOT, 'no' => self::NO, 'disagree' => self::DISAGREE, 'person' => self::PERSON, 'agree' => self::AGREE, 'yes' => self::YES];
        $distances = array_filter(array_map(fn (array $list): ?int => self::distance($word, $list), $lists), fn (?int $distance): bool => $distance !== null);

        if ($distances === []) {
            return null;
        }

        $nearest = array_keys($distances, min($distances), true);

        // Misspelled so that it could be either: not an answer.
        if (min($distances) > 0 && (count($nearest) > 1 || ($nearest[0] === 'agree' && self::mayHideNo($word)))) {
            return null;
        }

        return $nearest[0];
    }

    /**
     * A whole "agree" with something stuck to it can be a misspelled refusal: "isagree", "tanaxmasar" ("tanaxma ar").
     */
    private static function mayHideNo(string $word): bool
    {
        return array_any(self::AGREE, function (string $entry) use ($word): bool {
            $entry = self::sound($entry);

            return str_ends_with($word, $entry) || (str_starts_with($word, $entry) && str_contains(substr($word, strlen($entry)), 'r'));
        });
    }

    /**
     * How many letters the word is off from the nearest one in the list; null when it is not one of them. Short words
     * have to be exact, and the first letter always (that is where "un-" and "не-" go).
     *
     * @param  list<string>  $list
     */
    private static function distance(string $word, array $list): ?int
    {
        $best = null;

        foreach ($list as $entry) {
            $entry = self::sound($entry);
            $length = min(strlen($word), strlen($entry));
            $allowed = $length >= 8 ? 2 : ($length >= 5 ? 1 : 0);

            if ($word === $entry) {
                return 0;
            }

            if ($allowed === 0 || $word[0] !== $entry[0]) {
                continue;
            }

            $distance = self::isSwapped($word, $entry) ? 1 : levenshtein($word, $entry);

            if ($distance <= $allowed && ($best === null || $distance < $best)) {
                $best = $distance;
            }
        }

        return $best;
    }

    /**
     * Whether two neighbouring letters changed places ("tanaxam").
     */
    private static function isSwapped(string $word, string $entry): bool
    {
        if (strlen($word) !== strlen($entry)) {
            return false;
        }

        $at = strspn($word ^ $entry, "\0");

        return $at < strlen($word) - 1 && substr_replace($word, $word[$at + 1].$word[$at], $at, 2) === $entry;
    }

    /**
     * The words by sound, without punctuation and emojis.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        $text = (string) preg_replace('/[\'’`ʼ]/u', '', mb_strtolower($text));
        // The Georgian "and" sounds like the Russian "yes".
        $text = (string) preg_replace('/(?<!\p{L})და(?!\p{L})/u', ' ', $text);
        $text = (string) preg_replace(['/რა\s+თქმა\s+უნდა|ra\s+t[qk]ma\s+unda/u', '/\bof\s+course\b/u', '/\bdo\s+not\b/u', '/\bcan\s+not\b/u'], [' ratkmaunda ', ' ofcourse ', ' dont ', ' cannot '], $text);

        return array_values(array_filter(array_map(self::sound(...), preg_split('/[^\p{L}\p{N}]+/u', $text) ?: []), fn (string $word): bool => $word !== ''));
    }

    private static function sound(string $word): string
    {
        return self::collapse(strtr($word, self::SOUNDS));
    }

    /**
     * Stretched and doubled letters count once ("კიიი", "tanaxxma").
     */
    private static function collapse(string $word): string
    {
        return (string) preg_replace('/(.)\1+/u', '$1', $word);
    }

    /**
     * The same keys on the other keyboard: "ефтфчьф мфк" is "tanaxma var", "cjukfcty" is "согласен".
     */
    private static function otherKeyboard(string $text): string
    {
        $keys = array_combine(mb_str_split(self::RUSSIAN_KEYS), str_split(self::LATIN_KEYS));

        return strtr(mb_strtolower($text), $keys + array_flip($keys));
    }

    /**
     * The person writing says that they are under 18 themselves. Only clear statements: anything else is left to the question.
     */
    public static function saysUnderage(string $text): bool
    {
        return preg_match(self::UNDERAGE, $text) === 1;
    }

    public static function asksToDeleteData(string $text): bool
    {
        return preg_match(self::DELETE_DATA, $text) === 1;
    }
}
