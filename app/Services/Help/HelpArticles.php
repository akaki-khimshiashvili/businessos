<?php

namespace App\Services\Help;

use App\Http\Controllers\AppPagesController;
use App\Models\Shop;
use App\Support\Terms;

/**
 * The help center's articles as plain text for the assistant, read from the files the help pages show
 * (resources/js/lib/help), so it never says something different from them.
 */
class HelpArticles
{
    /** A quoted TypeScript string, single or double quoted. */
    private const STRING = '\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\])*"';

    /**
     * The articles this person may read on the help pages, in their language. Button and page names are written as
     * the screen shows them. $isClinic means any business on the booking engine; for an appointments $shop the clinic's
     * articles are worded for specialists and clients (see Terms).
     */
    public function text(string $locale, bool $isClinic, bool $isDoctor, bool $isResponder = false, ?Shop $shop = null): string
    {
        $sections = match (true) {
            $isResponder => ['responder', 'accounts', 'chats', 'plan', 'team-account'],
            ! $isClinic => array_diff(AppPagesController::HELP_SECTIONS, ['clinic', 'responder']),
            $isDoctor => ['clinic'],
            default => ['clinic', 'accounts', 'chats', 'plan', 'team-account'],
        };
        $locale = $locale === 'ka' ? 'ka' : 'en';
        $text = [];

        foreach ($sections as $section) {
            $content = (string) file_get_contents(resource_path("js/lib/help/sections/{$section}.ts"));

            foreach (array_slice(preg_split('/(?=\bid: \')/', $content) ?: [], 1) as $article) {
                if (($isClinic || $isResponder) && str_contains($article, 'shopOnly: true') || $isDoctor && ! str_contains($article, 'forDoctors: true')) {
                    continue;
                }

                // Only for clinics, not every business on the booking engine.
                if (str_contains($article, 'clinicOnly: true') && $shop?->isClinic() === false) {
                    continue;
                }

                $question = $this->pair($article, 'q', $locale);
                $answer = $this->pair($article, 'a', $locale);

                if ($question === null || $answer === null) {
                    continue;
                }

                $steps = '';

                if (preg_match('/steps: \{\s*en: \[(.*?)\],\s*ka: \[(.*?)\],?\s*\}/s', $article, $found) === 1) {
                    preg_match_all('/'.self::STRING.'/', $found[$locale === 'ka' ? 2 : 1], $lines);

                    foreach ($lines[0] as $index => $line) {
                        $steps .= "\n".($index + 1).'. '.$this->unquote($line);
                    }
                }

                $text[] = "## {$question}\n{$answer}{$steps}";
            }
        }

        $text = (string) preg_replace_callback('/\{([^{}\n]+)\}/', fn (array $name): string => (string) __($name[1], [], $locale), implode("\n\n", $text));

        return Terms::forShop($shop)->apply($text);
    }

    private function pair(string $article, string $key, string $locale): ?string
    {
        $string = self::STRING;

        if (preg_match("/\\b{$key}: \\{\\s*en: ({$string}),\\s*ka: ({$string})/", $article, $found) !== 1) {
            return null;
        }

        return $this->unquote($found[$locale === 'ka' ? 2 : 1]);
    }

    private function unquote(string $quoted): string
    {
        return stripslashes(substr($quoted, 1, -1));
    }
}
