<?php

namespace App\Services\Ads;

use Anthropic\Client;
use Anthropic\Messages\JSONOutputFormat;
use Anthropic\Messages\OutputConfig;
use App\Models\ShopAdvice;
use App\Support\Redactor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Puts the AI's marketing advice into the app's other language, so the page shows it in the language the owner reads it in,
 * and switching the language switches the advice. The advice is written once by the big model; the translation is made by
 * the small, cheap one (a fraction of a cent) and kept with the advice. Advice from the rules is never sent here: the
 * rules write every language themselves (see ShopAdvisor).
 */
class AdviceTranslator
{
    /** The languages the app speaks, with their names for the model. */
    public const LANGUAGES = ['ka' => 'Georgian', 'en' => 'English'];

    /** How long a failed translation is not tried again, so a broken call is not repeated on every page view. */
    private const RETRY_AFTER_SECONDS = 3600;

    public function __construct(private Client $client) {}

    /**
     * Translates the advice into every language it is not in yet.
     */
    public function translateMissing(ShopAdvice $advice): void
    {
        foreach (array_keys(self::LANGUAGES) as $locale) {
            if ($advice->inLocale($locale) === null) {
                $this->translate($advice, $locale);
            }
        }
    }

    /**
     * Whether a translation into this language may be started now (it did not just fail).
     */
    public function mayTry(ShopAdvice $advice, string $locale): bool
    {
        return isset(self::LANGUAGES[$locale]) && $this->usesClaude() && ! Cache::has($this->failedKey($advice, $locale));
    }

    /**
     * Translates the advice into this language and keeps it with the advice. False when it could not be translated.
     */
    public function translate(ShopAdvice $advice, string $locale): bool
    {
        if ($advice->inLocale($locale) !== null) {
            return true;
        }

        if (! $this->mayTry($advice, $locale)) {
            return false;
        }

        $texts = $this->texts($advice);
        $translated = $this->ask($texts, self::LANGUAGES[$advice->locale] ?? 'English', self::LANGUAGES[$locale]);

        if ($translated === null || ! $this->sameShape($texts, $translated)) {
            Log::warning('Marketing advice could not be translated', ['advice' => $advice->id, 'locale' => $locale]);
            Cache::put($this->failedKey($advice, $locale), true, self::RETRY_AFTER_SECONDS);

            return false;
        }

        $translations = [...($advice->translations ?? []), $locale => $this->apply($advice, $translated)];

        // Only onto the advice that was translated: new advice may have been written in the meantime.
        $saved = ShopAdvice::query()
            ->whereKey($advice->id)
            ->where('generated_at', $advice->generated_at)
            ->update(['translations' => json_encode($translations, JSON_UNESCAPED_UNICODE)]);

        if ($saved === 0) {
            return false;
        }

        $advice->translations = $translations;
        $advice->syncOriginalAttribute('translations');

        return true;
    }

    /**
     * Every text of the advice, in one JSON the model translates as a whole. Missing texts are empty strings.
     *
     * @return array<string, mixed>
     */
    private function texts(ShopAdvice $advice): array
    {
        $report = $advice->report ?? [];

        return [
            'summary' => $advice->summary ?? '',
            'actions' => array_map(fn (array $item): array => [
                'title' => $item['title'],
                'detail' => $item['detail'],
                'steps' => array_values($item['steps'] ?? []),
                'impact' => $item['impact'] ?? '',
            ], $advice->items),
            'worked' => array_map(fn (array $row): array => [
                'title' => $row['title'],
                'evidence' => $row['evidence'],
            ], $report['worked'] ?? []),
            'notWorking' => array_map(fn (array $row): array => [
                'title' => $row['title'],
                'evidence' => $row['evidence'],
                'fix' => $row['fix'],
            ], $report['notWorking'] ?? []),
            'campaigns' => array_map(fn (array $campaign): array => [
                'name' => $campaign['name'],
                'audience' => $campaign['audience'] ?? '',
                'placements' => $campaign['placements'] ?? '',
                'creative' => $campaign['creative'] ?? '',
                'caption' => $campaign['caption'] ?? '',
                'offer' => $campaign['offer'] ?? '',
                'measure' => $campaign['measure'] ?? '',
            ], $report['campaigns'] ?? []),
            'contentPlan' => array_map(fn (array $post): array => [
                'day' => $post['day'],
                'idea' => $post['idea'],
            ], $report['contentPlan'] ?? []),
        ];
    }

    /**
     * The advice with its texts swapped for the translated ones; everything else (kinds, products, budgets, times) kept.
     *
     * @param  array<string, mixed>  $texts
     * @return array{summary: string|null, items: list<array<string, mixed>>, report: array<string, mixed>|null}
     */
    private function apply(ShopAdvice $advice, array $texts): array
    {
        $orNull = fn (mixed $original, string $text): ?string => $original === null ? null : trim($text);
        $report = $advice->report;

        if ($report !== null) {
            foreach (['worked', 'notWorking', 'campaigns', 'contentPlan'] as $list) {
                foreach ($report[$list] ?? [] as $index => $row) {
                    foreach ($texts[$list][$index] as $key => $text) {
                        $report[$list][$index][$key] = array_key_exists($key, $row) ? $orNull($row[$key], $text) : null;
                    }
                }
            }
        }

        return [
            'summary' => $orNull($advice->summary, $texts['summary']),
            'items' => array_map(fn (array $item, array $text): array => [
                ...$item,
                'title' => trim($text['title']),
                'detail' => trim($text['detail']),
                'steps' => array_map(trim(...), $text['steps']),
                'impact' => $orNull($item['impact'] ?? null, $text['impact']),
            ], $advice->items, $texts['actions']),
            'report' => $report,
        ];
    }

    /**
     * @param  array<string, mixed>  $texts
     * @return array<string, mixed>|null
     */
    private function ask(array $texts, string $from, string $to): ?array
    {
        try {
            $response = $this->client->messages->create(
                maxTokens: 16000,
                messages: [['role' => 'user', 'content' => json_encode($texts, JSON_UNESCAPED_UNICODE)]],
                model: (string) config('businessos.advisor.translation_model'),
                system: $this->instructions($from, $to),
                outputConfig: OutputConfig::with(effort: 'low', format: JSONOutputFormat::with(schema: $this->schemaOf($texts))),
                requestOptions: ['timeout' => 150],
            );
        } catch (\Throwable $exception) {
            Log::warning('Translating the marketing advice failed', ['error' => Redactor::scrub($exception->getMessage())]);

            return null;
        }

        if ($response->stopReason !== 'end_turn') {
            return null;
        }

        $text = '';

        foreach ($response->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        $answer = json_decode($text, true);

        return is_array($answer) ? $answer : null;
    }

    private function instructions(string $from, string $to): string
    {
        $georgian = $to === 'Georgian'
            ? "\n- Georgian: address the owner politely (თქვენ) and write instructions in the polite imperative (გადაიღეთ, დაამატეთ, გაუგზავნეთ). A noun after a number stays singular (5 შეკვეთა, 3 დღე). Weekdays: ორშაბათი, სამშაბათი, ოთხშაბათი, ხუთშაბათი, პარასკევი, შაბათი, კვირა. Use the words Georgian sellers use: შეკვეთა (order), მყიდველი (buyer), ფასდაკლება (discount), მიწოდება (delivery), რეკლამა (ad), პოსტი, რილსი, სთორი, აღწერა (caption). Marketing terms in plain words: hook → პირველი ფრაზა; tracked / measured → დათვლილი; retarget → რეკლამა მათთვის, ვინც უკვე მოგწერათ; slipping buyers → მყიდველები, რომლებიც აღარ ყიდულობენ; loyal buyers → მუდმივი მყიდველები; store-wide → ყველა ნივთზე. Never coin a long compound word: say it in a few plain words instead."
            : '';

        return <<<TEXT
            You translate a small online shop's marketing advice from {$from} into {$to} for the shop's owner. The user message is JSON holding the advice's texts. Answer with the same JSON, every text translated: the same keys, the same number of entries in every list, in the same order.

            - Translate the meaning naturally, the way a shop owner talks: plain, short sentences, not word for word.
            - Keep every number, amount, percent, date, time and emoji exactly as written. Keep the currency, writing only its word in {$to} (GEL is ლარი in Georgian; ₾, $ and € stay as they are).
            - Keep product names, names in quotes and app names (Instagram, Facebook, WhatsApp, Shopify, Direct, Reels, Stories) as they are.
            - The ad text ("caption") is what buyers will read: make it sound natural in {$to} and keep it under 300 characters.
            - An empty text stays empty.{$georgian}
            TEXT;
    }

    /**
     * The JSON schema of these texts, so the answer has exactly their shape.
     *
     * @return array<string, mixed>
     */
    private function schemaOf(mixed $value): array
    {
        if (is_array($value) && array_is_list($value)) {
            return ['type' => 'array', 'items' => $value === [] ? ['type' => 'string'] : $this->schemaOf($value[0])];
        }

        if (is_array($value)) {
            return [
                'type' => 'object',
                'properties' => array_map($this->schemaOf(...), $value),
                'required' => array_keys($value),
                'additionalProperties' => false,
            ];
        }

        return ['type' => 'string'];
    }

    /**
     * Whether the translation has the original's shape: every list as long, every text there (and not empty when the
     * original was not).
     */
    private function sameShape(mixed $original, mixed $translated): bool
    {
        if (is_string($original)) {
            return is_string($translated) && (trim($original) === '' || trim($translated) !== '');
        }

        if (! is_array($original) || ! is_array($translated)) {
            return false;
        }

        if (array_is_list($original) && count($original) !== count($translated)) {
            return false;
        }

        foreach ($original as $key => $value) {
            if (! array_key_exists($key, $translated) || ! $this->sameShape($value, $translated[$key])) {
                return false;
            }
        }

        return true;
    }

    private function usesClaude(): bool
    {
        return (string) config('services.anthropic.api_key') !== '';
    }

    private function failedKey(ShopAdvice $advice, string $locale): string
    {
        return "advice-translation-failed:{$advice->id}:{$advice->generated_at->getTimestamp()}:{$locale}";
    }
}
