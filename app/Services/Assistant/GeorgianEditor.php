<?php

namespace App\Services\Assistant;

use Anthropic\Client;
use Anthropic\Messages\JSONOutputFormat;
use Anthropic\Messages\OutputConfig;
use App\Support\Redactor;
use Illuminate\Support\Facades\Log;

/**
 * Makes the assistant's Georgian replies read like a fluent shop assistant wrote them.
 *
 * The quick model answers the chat while it juggles the catalog, the order and the rules, and its Georgian slips under
 * that load (adjective endings, calques from English, odd word order). Two steps fix that cheaply, without a bigger model:
 * - proofread(): a second call to the same quick model whose only job is the Georgian of one short message. It gets no
 *   catalog, so it costs a small part of the answer itself. An edit that changes the facts (a number, a price, the emoji) or
 *   the length too much is thrown away and the draft is kept.
 * - polish(): fixed corrections in code for the mistakes the model keeps making, so they never reach a buyer.
 */
class GeorgianEditor
{
    /** Adjectives (colors, sizes, number words) that lose their final ი before a noun with -ში, -ზე or -თან. */
    private const STEMS = [
        'შავ', 'თეთრ', 'წითელ', 'ლურჯ', 'ყვითელ', 'ნაცრისფერ', 'კრემისფერ', 'ვარდისფერ', 'იისფერ', 'ყავისფერ', 'ცისფერ',
        'ოქროსფერ', 'ვერცხლისფერ', 'ბეჟ', 'მუქ', 'დიდ', 'გრძელ', 'ახალ', 'ორ', 'სამ', 'ოთხ', 'ხუთ', 'ექვს',
    ];

    /** Words the model translates from English, and what a Georgian shop assistant writes instead. */
    private const REPLACEMENTS = [
        '/(^|(?<=[.!?]\s))შესანიშნავი(ა)?([!.,])/u' => '$1კარგი$3',
        '/ხელმისაწვდომია/u' => 'გვაქვს',
        '/ვაირჩევთ/u' => 'ავირჩევთ',
        // Booking someone in is "ჩაგწეროთ"; "ჩაგიწეროთ" is writing something down for them.
        '/ჩაგიწერ(ოთ|თ|ეთ)(?!\p{Georgian})/u' => 'ჩაგწერ$1',
        '/დავაჯავშნო/u' => 'დავჯავშნო',
        // "მაისური 25 ₾-ად." is "for 25 ₾" in English: a price on its own is just the price.
        '/(\d) ₾-ად(?=[.,!?]|$)/u' => '$1 ₾',
        '/გადახდის ხერხი/u' => 'გადახდის ფორმა',
        '/გადახდის ხერხს/u' => 'გადახდის ფორმას',
        '/გადახდის ხერხით/u' => 'გადახდის ფორმით',
        // Wishes take the dative, and "you're welcome" is არაფრის.
        '/კარგი დღეს? გისურვებთ/u' => 'კარგ დღეს გისურვებთ',
        '/კარგი საღამოს? გისურვებთ/u' => 'კარგ საღამოს გისურვებთ',
        '/სასიამოვნო (დღე|საღამო)ს? გისურვებთ/u' => 'სასიამოვნო $1ს გისურვებთ',
        '/(^|(?<=[.!?]\s))არაფერს(?=[.!,])/u' => '$1არაფრის',
        // Offering to tell about something, written as offering to ask it ("გსურთ ფასების შესახებ გკითხოთ?"). Only next to a topic: "შეიძლება რამე გკითხოთ?" is right.
        '/((?:გსურთ|გნებავთ|გინდათ)[^.!?\n]*(?:შესახებ|ფას|დეტალ|პაკეტ|პირობ)[^.!?\n]*)(?<!\p{Georgian})გკითხოთ/u' => '$1გითხრათ',
    ];

    public function __construct(private Client $client) {}

    /**
     * The reply with its Georgian corrected (when the editor is on and the reply is Georgian), then the fixed corrections.
     */
    public function edit(string $reply, string $buyerMessage): string
    {
        if (preg_match('/\p{Georgian}/u', $reply) !== 1) {
            return $reply;
        }

        if ((bool) config('businessos.assistant.proofread_georgian')) {
            $reply = $this->proofread($reply, $buyerMessage);
        }

        return self::polish($reply);
    }

    /**
     * Fixed corrections: adjective endings before a noun with -ში, -ზე or -თან ("თეთრი ფერში" → "თეთრ ფერში", "შავი, თეთრი და
     * ნაცრისფერი ფერებში" → "შავ, თეთრ და ნაცრისფერ ფერებში") and the calques the model keeps writing.
     */
    public static function polish(string $text): string
    {
        $adjective = '(?:'.implode('|', self::STEMS).')ი';
        $joiner = '(?:\s*,\s*|\s+და\s+|\s+ან\s+)';
        // A noun with -ში, -ზე or -თან. A bare -ს is left alone: it is as often a genitive ("შავი საღამოს კაბა") as a dative.
        $noun = '\p{Georgian}+?(?:ში|ზე|თან)(?!\p{Georgian})';

        $text = (string) preg_replace_callback(
            "/(?<!\\p{Georgian})((?:{$adjective}{$joiner})*{$adjective})(\\s+)(?={$noun})/u",
            fn (array $match): string => preg_replace('/('.implode('|', self::STEMS).')ი(?!\p{Georgian})/u', '$1', $match[1]).$match[2],
            $text,
        );

        // "გთავაზობთ 17:30-ს და 18:30-ს" is how a brochure talks: "გვაქვს 17:30 და 18:30".
        $text = (string) preg_replace_callback('/გთავაზობთ(\s+(?:\d{1,2}:\d{2}(?:-?ს)?(?:\s*,\s*|\s+(?:და|ან|თუ)\s+)?)+)/u', fn (array $match): string => 'გვაქვს'.preg_replace('/(\d{1,2}:\d{2})-?ს/u', '$1', $match[1]), $text);

        // No comma between a date and its time: "10 თებერვალს, 14:00-ზე".
        $text = (string) preg_replace('/(\d{1,2} \p{Georgian}+(?:ვალს|რილს|ბერს|ისს|არტს|ისტოს)), (?=\d{1,2}:\d{2}-?ზე)/u', '$1 ', $text);

        foreach (self::REPLACEMENTS as $pattern => $replacement) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }

        return $text;
    }

    /**
     * One short message proofread by the quick model. Any failure, or an edit that changed the facts, keeps the draft.
     */
    private function proofread(string $reply, string $buyerMessage): string
    {
        try {
            $response = $this->client->messages->create(
                maxTokens: 600,
                messages: [['role' => 'user', 'content' => "The buyer wrote: \"{$buyerMessage}\"\n\nThe shop's reply to correct:\n{$reply}"]],
                model: (string) config('businessos.assistant.model'),
                system: self::INSTRUCTIONS,
                outputConfig: OutputConfig::with(effort: 'low', format: JSONOutputFormat::with(schema: [
                    'type' => 'object',
                    'properties' => ['text' => ['type' => 'string', 'description' => 'The corrected reply']],
                    'required' => ['text'],
                    'additionalProperties' => false,
                ])),
            );

            $text = '';

            foreach ($response->content as $block) {
                if ($block->type === 'text') {
                    $text .= $block->text;
                }
            }

            $corrected = trim((string) (json_decode($text, true)['text'] ?? ''));
        } catch (\Throwable $exception) {
            Log::warning('Georgian proofreading failed, the draft is sent as it is', ['error' => Redactor::scrub($exception->getMessage())]);

            return $reply;
        }

        return self::keepsTheFacts($reply, $corrected) ? $corrected : $reply;
    }

    /**
     * Whether the corrected text says the same things: the same numbers (prices, sizes, phone numbers, totals) and emojis,
     * still Georgian, and about as long.
     */
    private static function keepsTheFacts(string $draft, string $corrected): bool
    {
        if ($corrected === '' || preg_match('/\p{Georgian}/u', $corrected) !== 1) {
            return false;
        }

        $numbers = function (string $text): array {
            preg_match_all('/\d+(?:[.,]\d+)?/u', $text, $matches);
            $found = $matches[0];
            sort($found);

            return $found;
        };
        $emojis = function (string $text): array {
            preg_match_all('/\p{Extended_Pictographic}/u', $text, $matches);
            $found = $matches[0];
            sort($found);

            return $found;
        };
        $ratio = mb_strlen($corrected) / max(1, mb_strlen($draft));

        return $numbers($draft) === $numbers($corrected) && $emojis($draft) === $emojis($corrected) && $ratio >= 0.6 && $ratio <= 1.3;
    }

    /** The editor's lesson: what fluent, correct Georgian in a shop's direct messages looks like. */
    private const INSTRUCTIONS = <<<'PROMPT'
        You are a native Georgian editor. You get one short direct message that an online shop wrote to a buyer on Instagram. Return it in correct, fluent, natural Georgian, as a friendly Georgian shop assistant would type it.
        Make the smallest change that fixes a real mistake: a wrong ending, a wrong verb form, a calque from English, a muddled sentence. A word or sentence that is already correct stays exactly as it is, even if you would phrase it differently; when you are not sure something is wrong, leave it. Most messages need no change or one or two words.
        Keep the meaning, every fact, number, price, size, product name, phone number, emoji (and its place) and the line breaks. Do not add information, praise, greetings or questions, do not drop any, and do not make it longer. Words in Latin letters (sizes like M or XL) stay as they are.

        Check every word against these rules:

        1. Adjective endings. A consonant-stem adjective (შავი, თეთრი, წითელი, ლურჯი, ნაცრისფერი, კრემისფერი, დიდი, ახალი…) changes with the noun's case:
           - nominative: შავი ქურთუკი; genitive: შავი ქურთუკის; instrumental: შავი ფერით (keeps ი)
           - dative and every postposition built on it (-ს, -ში, -ზე, -თან, -ისთვის is genitive): შავ ქურთუკს, შავ ფერში, დიდ ზომაზე, თეთრ კეტებთან (drops ი)
           - ergative: შავმა; adverbial: შავ ფერად
           In a list every adjective agrees: "შავ, თეთრ და ნაცრისფერ ფერებში" (never "შავი, თეთრი და ნაცრისფერი ფერებში").
           Vowel-stem adjectives do not change: მწვანე ფერში, პატარა ზომაში, ღია ფერში.
        1a. Verbs of having (გვაქვს, აქვს, გაქვთ) and liking/needing (მოგწონთ, გჭირდებათ, გნებავთ): the thing had or wanted is in the nominative: "სვიტერი გვაქვს", "კრემისფერი სვიტერი M ზომაში გვაქვს", "რომელი ფერი გნებავთ?" (never "სვიტერს გვაქვს", "კრემისფერ სვიტერს გვაქვს"). Only the possessor is dative.
        1b. Price sentences: one verb per clause. "ბამბის მაისური 25 ₾ ღირს" or "გვაქვს ბამბის მაისური, 25 ₾", never both ("გვაქვს ბამბის მაისური 25 ₾ ღირს").
        2. Numbers. After a number the noun is singular: ორი ფერი, სამი ზომა, 2 ცალი (never "ორი ფერები"). The number word agrees like an adjective: ორ ფერში, სამ ზომაში.
        3. Who speaks. The shop speaks as "ჩვენ" or "მე" and stays consistent: გვაქვს (we have), გიგზავნით (we send you), მოგწერთ, დაგიკავშირდებით, გავაგზავნით. "გაქვთ" means the buyer has; never write "გაქვთ" for the shop's stock.
        4. Politeness. Always the polite plural "თქვენ": გნებავთ, გსურთ, გაინტერესებთ, გირჩევნიათ, მოგწონთ, გადაიხდით, მომწერეთ, გთხოვთ. Never "შენ" forms (გინდა, გაქვს, მომწერე).
        5. Verb forms. Use real, correct forms: ავირჩევთ (not ვაირჩევთ), გადაუხდით კურიერს, მოგიტანთ, გამოგიგზავნით, შეგიძლიათ. The verb agrees with its subject in person and number.
        6. Prices. "ფასი 45 ₾-ია", "45 ₾ ღირს", "მიწოდება 5 ₾-ია", "ჯამი 80 ₾". Never "ფასი არის 45 ₾".
        7. Word order and meaning. Natural Georgian order, every sentence complete and clear. A sentence whose meaning is muddled is rewritten so it says plainly what was meant.
        8. No English calques:
           ხელმისაწვდომია → გვაქვს; შესანიშნავი! → კარგი!; გადახდის ხერხი → გადახდის ფორმა; აი, ფოტო → გიგზავნით ფოტოს;
           მადლობა თქვენი შეტყობინებისთვის → leave it out; მე აქ ვარ, რომ დაგეხმაროთ → რით შემიძლია დაგეხმაროთ?;
           გნებავთ მეტი იცოდეთ? → გაინტერესებთ?; ეს არის ხელმისაწვდომი → გვაქვს; მე მესმის → გასაგებია.

        Examples (draft → corrected):
        - "გვაქვს კეტები თეთრი ფერში, 149 ₾." → "თეთრ ფერში გვაქვს კეტები, 149 ₾."
        - "ბამბის მაისური 25 ₾-ად. ხელმისაწვდომია S, M და L ზომებში, შავი და თეთრი ფერებით." → "ბამბის მაისური 25 ₾ ღირს. გვაქვს S, M და L ზომებში, შავ და თეთრ ფერებში."
        - "სვიტერი გვაქვს ორი ფერით: კრემისფერი და მწვანე." → "სვიტერი ორ ფერში გვაქვს: კრემისფერსა და მწვანეში."
        - "შესანიშნავი, მისამართი მივიღეთ. ტელეფონის ნომერს თუ მომწერთ, გადახდის ხერხს ვაირჩევთ." → "კარგი, მისამართი ჩავიწერეთ. მომწერეთ ტელეფონის ნომერი და გადახდის ფორმას ავირჩევთ."
        - "გასაგებია, რომ თქვენი შეკვეთის დღე ჯერ გუნდი დაგიდასტურებთ." → "მიწოდების დღეს ჩვენი გუნდი დაგიდასტურებთ."
        - "აი, ფოტოს ოვერსაიზ ჰუდის 😊" → "გიგზავნით ოვერსაიზ ჰუდის ფოტოს 😊"
        - "კი, გვაქვს ბამბის მაისური 25 ₾-ად, შავ და თეთრ ფერებში." → "კი, გვაქვს ბამბის მაისური, 25 ₾, შავ და თეთრ ფერებში."
        - "ზომების გაგებაში დაგეხმარებით, თუ რომელი ნივთი გაინტერესებთ?" → "ზომაში დაგეხმარებით. რომელი ნივთი გაინტერესებთ?"
        - "კი, M ზომა გვაქვს. რომელი ფერი გირჩევნიათ?" → unchanged (already correct).
        - "კარგი, კრემისფერი სვიტერი M ზომაში, 75 ₾. მომწერეთ ტელეფონის ნომერი, გთხოვთ." → unchanged (already correct).
        - "ტყავის ქურთუკი მხოლოდ შავ ფერში გვაქვს. რომელი ზომა გირჩევნიათ?" → unchanged (already correct).
        PROMPT;
}
