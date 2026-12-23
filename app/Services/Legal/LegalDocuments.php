<?php

namespace App\Services\Legal;

use Illuminate\Support\Str;

/**
 * The legal documents in resources/legal/{locale}/{slug}.md, filled in from config('businessos.legal'): who runs the
 * service, the version, and the retention periods the clean-up jobs use, so the text and the app always agree.
 */
class LegalDocuments
{
    /** Published documents, in the order they are listed. */
    public const SLUGS = ['privacy', 'terms', 'dpa', 'data-deletion'];

    private const OPERATOR_FIELDS = [
        'operator_name' => 'name',
        'operator_id' => 'id_code',
        'operator_address' => 'address',
        'contact_email' => 'email',
    ];

    /**
     * @param  array<string, string>  $values  More placeholders, as plain text (escaped here)
     * @return array{title: string, html: string}
     */
    public function render(string $slug, string $locale, array $values = []): array
    {
        $markdown = $this->fill((string) file_get_contents($this->path($slug, $locale)), $locale);

        foreach ($values as $name => $value) {
            $plain = trim((string) preg_replace('/\s+/u', ' ', $value));
            $markdown = str_replace('{{'.$name.'}}', (string) preg_replace('/([\\\\`*_{}\[\]()#+\-.!|<>~&:])/', '\\\\$1', $plain), $markdown);
        }

        // The first line is the title ("# Privacy Policy"); the page shows it in its own header.
        [$heading, $body] = explode("\n", $markdown, 2);

        return [
            'title' => trim(ltrim($heading, '# ')),
            'html' => Str::markdown($body, ['html_input' => 'strip', 'allow_unsafe_links' => false]),
        ];
    }

    /**
     * The document titles in this language, for the links between documents.
     *
     * @return list<array{slug: string, title: string}>
     */
    public function index(string $locale): array
    {
        return array_map(fn (string $slug): array => [
            'slug' => $slug,
            'title' => trim(ltrim(strtok((string) file_get_contents($this->path($slug, $locale)), "\n"), '# ')),
        ], self::SLUGS);
    }

    /**
     * Operator details that are still missing (they must be filled in before launch).
     *
     * @return list<string>
     */
    public function missingOperatorDetails(): array
    {
        return array_values(array_filter(self::OPERATOR_FIELDS, fn (string $field): bool => blank(config("businessos.legal.operator.{$field}"))));
    }

    private function path(string $slug, string $locale): string
    {
        $file = resource_path("legal/{$locale}/{$slug}.md");

        return is_file($file) ? $file : resource_path("legal/en/{$slug}.md");
    }

    private function fill(string $markdown, string $locale): string
    {
        $legal = config('businessos.legal');
        $values = [
            'app_name' => (string) config('app.name'),
            'version' => (string) $legal['version'],
            'booking_chat_days' => (string) config('businessos.booking.chat_kept_days_after_visit'),
            // Set in .env in English; shown in the document's language when there is a translation.
            'hosting' => __((string) $legal['hosting'], [], $locale),
        ];

        foreach (self::OPERATOR_FIELDS as $placeholder => $field) {
            // A detail not filled in yet stays visible as a marker instead of quietly disappearing.
            $values[$placeholder] = filled($legal['operator'][$field] ?? null) ? (string) $legal['operator'][$field] : '['.str_replace('_', ' ', strtoupper($placeholder)).']';
        }

        foreach ($legal['retention'] as $key => $value) {
            $values[$key] = (string) $value;
        }

        return (string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', fn (array $match): string => $values[$match[1]] ?? $match[0], $markdown);
    }
}
