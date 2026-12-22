<?php

namespace App\Services\Website;

use App\Enums\WebsiteTemplate;
use App\Models\ShopWebsite;
use App\Rules\NoMarkup;
use Illuminate\Validation\Rule;

/**
 * What a clinic owner may change on top of one of the clinic designs (the Studio): five colours (accent, second
 * button, background, text, closing band), two fonts (one for titles, one for everything else), corners, the page's
 * first theme, the text size, a few words and which sections show. Each design is a starting point; every
 * value left empty follows the design. Holds the option lists and rules, cleans what is stored, and turns a look into the
 * CSS variables that override the design's own (contrast is kept at 4.5:1 for text and buttons whatever the accent).
 *
 * The same maths runs in the preview page (resources/views/clinic-site/studio-listener.blade.php) so the editor can show
 * a change without reloading: keep the two in step.
 */
class ClinicLook
{
    /**
     * The font ids a look may hold. A font with a `google` spec is a web font (one stylesheet from Google Fonts, only for
     * the chosen ones); `hidden` fonts are still valid for sites that stored them but are no longer offered. Latin letters
     * come from the font, Georgian letters always fall back to the Georgian faces at the end of each stack.
     */
    public const FONTS = [
        'sans' => ['label' => 'Clean', 'stack' => 'system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Georgian", "BPG Nino Mtavruli", "Helvetica Neue", Arial, sans-serif'],
        'serif' => ['label' => 'Classic', 'stack' => 'Georgia, "Noto Serif Georgian", "Iowan Old Style", "Palatino Linotype", Sylfaen, "Times New Roman", serif'],
        'rounded' => ['label' => 'Rounded', 'stack' => 'ui-rounded, "SF Pro Rounded", "Hiragino Maru Gothic ProN", system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Georgian", "BPG Nino Mtavruli", Arial, sans-serif'],
        'inter' => ['label' => 'Inter', 'stack' => '"Inter", system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Georgian", "BPG Nino Mtavruli", Arial, sans-serif', 'google' => 'Inter:wght@400;500;600;700'],
        'manrope' => ['label' => 'Manrope', 'stack' => '"Manrope", system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Georgian", "BPG Nino Mtavruli", Arial, sans-serif', 'google' => 'Manrope:wght@400;500;600;700'],
        'dmsans' => ['label' => 'DM Sans', 'stack' => '"DM Sans", system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Georgian", "BPG Nino Mtavruli", Arial, sans-serif', 'google' => 'DM+Sans:wght@400;500;600;700'],
        'jakarta' => ['label' => 'Plus Jakarta Sans', 'stack' => '"Plus Jakarta Sans", system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Georgian", "BPG Nino Mtavruli", Arial, sans-serif', 'google' => 'Plus+Jakarta+Sans:wght@400;500;600;700'],
        'playfair' => ['label' => 'Playfair Display', 'stack' => '"Playfair Display", Georgia, "Noto Serif Georgian", "Iowan Old Style", "Palatino Linotype", Sylfaen, "Times New Roman", serif', 'google' => 'Playfair+Display:wght@400;600;700'],
        'lora' => ['label' => 'Lora', 'stack' => '"Lora", Georgia, "Noto Serif Georgian", "Iowan Old Style", "Palatino Linotype", Sylfaen, "Times New Roman", serif', 'google' => 'Lora:wght@400;500;600;700'],
        'fraunces' => ['label' => 'Fraunces', 'stack' => '"Fraunces", Georgia, "Noto Serif Georgian", "Iowan Old Style", "Palatino Linotype", Sylfaen, "Times New Roman", serif', 'google' => 'Fraunces:wght@400;600;700'],
        'humanist' => ['label' => 'Humanist', 'hidden' => true, 'stack' => '"Avenir Next", Avenir, "Segoe UI", Optima, Candara, "Gill Sans", "Noto Sans Georgian", "BPG Nino Mtavruli", system-ui, sans-serif'],
        'mono' => ['label' => 'Mono', 'hidden' => true, 'stack' => 'ui-monospace, SFMono-Regular, Menlo, Consolas, "Noto Sans Georgian", "BPG Nino Mtavruli", monospace'],
    ];

    private const FONTS_URL = 'https://fonts.googleapis.com/css2?family=';

    /** The colour roles of the Studio (each "#rrggbb" or empty: the design's own). */
    public const COLORS = ['accent', 'secondary', 'background', 'text', 'band'];

    /** Every key a look may hold. */
    public const KEYS = ['accent', 'secondary', 'background', 'text', 'band', 'headingFont', 'bodyFont', 'corners', 'theme', 'textSize'];

    public const CORNERS = ['sharp' => 'Sharp', 'soft' => 'Soft', 'round' => 'Round'];

    public const THEMES = ['auto' => 'Auto', 'light' => 'Light', 'dark' => 'Dark'];

    public const TEXT_SIZES = ['small' => 'Small', 'normal' => 'Normal', 'large' => 'Large'];

    /** Root font-size per text size. */
    private const SIZES = ['small' => '93.75%', 'normal' => '100%', 'large' => '112.5%'];

    public const LIMITS = ['headline' => 60, 'tagline' => 120, 'about' => 600, 'ctaLabel' => 24];

    public const SECTIONS = ['doctors', 'services', 'search', 'hours'];

    /** Sixteen accents to pick from, with each design's own among them. */
    public const ACCENTS = ['#0f766e', '#7c2d2d', '#6d5bd0', '#c8f23a', '#2563eb', '#0891b2', '#16a34a', '#d97706', '#dc2626', '#db2777', '#9333ea', '#1e293b', '#8a6320', '#47663f', '#b0356a', '#c2410c'];

    private const LIGHT_INK = '#0b0b0c';

    /**
     * Per design: the kind of button/band it draws, its own accent and fonts, the page, recessed and card colours and the
     * text colour (each light, dark), how strong the accent wash and the hairlines are (light %, dark %), soft's category
     * tints, and the radii for each corners setting (sm, md, lg, xl, pill).
     *
     * @var array<string, array<string, mixed>>
     */
    private const DESIGNS = [
        'clinic' => [
            'kind' => 'calm', 'accent' => '#0f766e', 'headingFont' => 'sans', 'bodyFont' => 'sans',
            'bg' => ['#fbfcfb', '#0b0f0e'], 'surface' => ['#f0f4f3', '#111716'], 'card' => ['#ffffff', '#171e1d'], 'text' => ['#0e1514', '#eef3f2'], 'tint' => [9, 24], 'line' => [10, 10],
            'radii' => ['sharp' => [2, 2, 4, 4, 4], 'soft' => [12, 14, 20, 24, 999], 'round' => [18, 22, 28, 36, 999]],
        ],
        'clinic-editorial' => [
            'kind' => 'editorial', 'accent' => '#7c2d2d', 'headingFont' => 'serif', 'bodyFont' => 'sans',
            'bg' => ['#f5f0e8', '#14110f'], 'surface' => ['#ece5d8', '#1d1915'], 'card' => ['#faf6ef', '#1a1613'], 'text' => ['#1c1814', '#f1e9dc'], 'tint' => [7, 10], 'line' => [16, 16],
            'radii' => ['sharp' => [0, 0, 0, 0, 0], 'soft' => [4, 4, 4, 4, 4], 'round' => [10, 14, 20, 28, 999]],
        ],
        'clinic-soft' => [
            'kind' => 'soft', 'accent' => '#6d5bd0', 'headingFont' => 'rounded', 'bodyFont' => 'rounded',
            'bg' => ['#fbf7f4', '#17141f'], 'surface' => ['#f5eee9', '#1f1b2a'], 'card' => ['#ffffff', '#262135'], 'text' => ['#231f2e', '#f3f0fa'], 'tint' => [9, 14], 'line' => [10, 12],
            'tints' => [['#fde9de', '#def3ea', '#e0eefa'], ['#3a2b34', '#1f3430', '#1f3041']],
            'radii' => ['sharp' => [2, 4, 6, 8, 6], 'soft' => [16, 20, 28, 32, 999], 'round' => [20, 28, 36, 44, 999]],
        ],
        'clinic-bold' => [
            'kind' => 'bold', 'accent' => '#c8f23a', 'headingFont' => 'sans', 'bodyFont' => 'sans',
            'bg' => ['#ffffff', '#000000'], 'surface' => ['#f2f2ef', '#0e0e0f'], 'card' => ['#ffffff', '#000000'], 'text' => ['#0b0b0c', '#ffffff'], 'tint' => [38, 16], 'line' => [20, 22],
            'radii' => ['sharp' => [0, 0, 0, 0, 0], 'soft' => [8, 8, 8, 8, 8], 'round' => [14, 18, 24, 28, 999]],
        ],
        'clinic-noir' => [
            'kind' => 'calm', 'accent' => '#8a6320', 'headingFont' => 'serif', 'bodyFont' => 'sans',
            'bg' => ['#f6f2ea', '#0f0e0c'], 'surface' => ['#ede7da', '#17150f'], 'card' => ['#fdfbf6', '#1a1813'], 'text' => ['#17140f', '#f4efe4'], 'tint' => [10, 18], 'line' => [14, 14],
            'radii' => ['sharp' => [0, 0, 0, 0, 0], 'soft' => [2, 2, 4, 4, 2], 'round' => [10, 14, 20, 28, 999]],
        ],
        'clinic-botanical' => [
            'kind' => 'calm', 'accent' => '#47663f', 'headingFont' => 'serif', 'bodyFont' => 'sans',
            'bg' => ['#faf8f1', '#111511'], 'surface' => ['#eef0e5', '#171d17'], 'card' => ['#fffefa', '#1d241d'], 'text' => ['#1d241b', '#edf0e6'], 'tint' => [10, 22], 'line' => [11, 12],
            'radii' => ['sharp' => [2, 2, 4, 4, 4], 'soft' => [12, 16, 24, 32, 999], 'round' => [18, 24, 32, 40, 999]],
        ],
        'clinic-blush' => [
            'kind' => 'calm', 'accent' => '#b0356a', 'headingFont' => 'rounded', 'bodyFont' => 'rounded',
            'bg' => ['#fffafb', '#171016'], 'surface' => ['#fbeef2', '#201620'], 'card' => ['#ffffff', '#281c27'], 'text' => ['#2b1a26', '#f8eef4'], 'tint' => [9, 22], 'line' => [10, 12],
            'radii' => ['sharp' => [2, 4, 6, 8, 6], 'soft' => [12, 16, 24, 32, 999], 'round' => [20, 28, 36, 44, 999]],
        ],
        'clinic-motor' => [
            'kind' => 'calm', 'accent' => '#c2410c', 'headingFont' => 'sans', 'bodyFont' => 'sans',
            'bg' => ['#f5f6f8', '#101215'], 'surface' => ['#e9ebef', '#171a1f'], 'card' => ['#ffffff', '#1d2127'], 'text' => ['#14171c', '#f2f4f7'], 'tint' => [10, 20], 'line' => [13, 13],
            'radii' => ['sharp' => [0, 0, 0, 0, 0], 'soft' => [6, 6, 8, 8, 6], 'round' => [14, 18, 24, 28, 999]],
        ],
    ];

    /**
     * The one-line words with their inner whitespace collapsed (a pasted line break becomes a space), so that the plain-text
     * check only refuses real markup. The about text keeps its line breaks.
     *
     * @return array<mixed>|mixed
     */
    public static function squishWords(mixed $words): mixed
    {
        if (! is_array($words)) {
            return $words;
        }

        foreach (['headline', 'tagline', 'ctaLabel'] as $key) {
            if (is_string($words[$key] ?? null)) {
                $words[$key] = trim(preg_replace('/\s+/u', ' ', $words[$key]) ?? '');
            }
        }

        return $words;
    }

    /**
     * The validation rules of the Studio's fields (the same for saving a draft, saving and the first deploy).
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'look' => ['sometimes', 'nullable', 'array'],
            ...array_combine(
                array_map(fn (string $key): string => 'look.'.$key, self::COLORS),
                array_fill(0, count(self::COLORS), ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/']),
            ),
            'look.headingFont' => ['nullable', 'string', Rule::in(array_keys(self::FONTS))],
            'look.bodyFont' => ['nullable', 'string', Rule::in(array_keys(self::FONTS))],
            'look.corners' => ['nullable', 'string', Rule::in(array_keys(self::CORNERS))],
            'look.theme' => ['nullable', 'string', Rule::in(array_keys(self::THEMES))],
            'look.textSize' => ['nullable', 'string', Rule::in(array_keys(self::TEXT_SIZES))],
            'words' => ['sometimes', 'nullable', 'array'],
            'words.headline' => ['nullable', 'string', new NoMarkup, 'max:'.self::LIMITS['headline']],
            'words.tagline' => ['nullable', 'string', new NoMarkup, 'max:'.self::LIMITS['tagline']],
            'words.about' => ['nullable', 'string', 'max:'.self::LIMITS['about']],
            'words.ctaLabel' => ['nullable', 'string', new NoMarkup, 'max:'.self::LIMITS['ctaLabel']],
            'sections' => ['sometimes', 'nullable', 'array'],
            ...array_combine(
                array_map(fn (string $section): string => 'sections.'.$section, self::SECTIONS),
                array_fill(0, count(self::SECTIONS), ['nullable', 'boolean']),
            ),
        ];
    }

    /**
     * Keeps only valid values: unknown keys and invalid values are dropped (the design's own is used), words are
     * trimmed and cut to their limit, sections are on unless switched off.
     *
     * @return array{look: array<string, string>, words: array{headline: string|null, tagline: string|null, about: string|null, ctaLabel: string|null}, sections: array<string, bool>}
     */
    public static function clean(mixed $look, mixed $words = null, mixed $sections = null): array
    {
        $look = is_array($look) ? $look : [];
        $words = is_array($words) ? $words : [];
        $sections = is_array($sections) ? $sections : [];
        $cleanLook = [];

        foreach (self::COLORS as $role) {
            $color = $look[$role] ?? null;

            if (is_string($color) && preg_match('/^#[0-9a-f]{6}$/i', $color) === 1) {
                $cleanLook[$role] = mb_strtolower($color);
            }
        }

        foreach (['headingFont' => self::FONTS, 'bodyFont' => self::FONTS, 'corners' => self::CORNERS, 'theme' => self::THEMES, 'textSize' => self::TEXT_SIZES] as $key => $options) {
            if (is_string($look[$key] ?? null) && array_key_exists($look[$key], $options)) {
                $cleanLook[$key] = $look[$key];
            }
        }

        $cleanWords = [];

        foreach (self::LIMITS as $key => $limit) {
            $value = is_string($words[$key] ?? null) ? trim($words[$key]) : '';
            $value = $key === 'about' ? $value : trim(preg_replace('/\s+/u', ' ', $value) ?? '');
            $cleanWords[$key] = $value === '' ? null : mb_substr($value, 0, $limit);
        }

        $cleanSections = [];

        foreach (self::SECTIONS as $section) {
            $cleanSections[$section] = ! array_key_exists($section, $sections) || $sections[$section] === null || filter_var($sections[$section], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
        }

        return ['look' => $cleanLook, 'words' => $cleanWords, 'sections' => $cleanSections];
    }

    /**
     * The look, words and sections kept in settings-shaped data (settings, or a draft), with the tagline and about
     * written before the Studio existed as the fallback of the words.
     *
     * @param  array<string, mixed>  $source
     * @return array{look: array<string, string>, words: array{headline: string|null, tagline: string|null, about: string|null, ctaLabel: string|null}, sections: array<string, bool>}
     */
    public static function fromSettings(array $source): array
    {
        $words = is_array($source['words'] ?? null) ? $source['words'] : [];

        foreach (['tagline', 'about'] as $key) {
            if (! array_key_exists($key, $words)) {
                $words[$key] = $source[$key] ?? null;
            }
        }

        return self::clean($source['look'] ?? [], $words, $source['sections'] ?? []);
    }

    /**
     * What is saved on the site (the design, look, words and sections).
     *
     * @return array{template: string, look: array<string, string>, words: array<string, string|null>, sections: array<string, bool>}
     */
    public static function saved(ShopWebsite $website): array
    {
        return ['template' => self::design($website->template)->value, ...self::fromSettings($website->settings ?? [])];
    }

    /**
     * What the Studio shows: the draft when there is one, else what is saved.
     *
     * @return array{template: string, look: array<string, string>, words: array<string, string|null>, sections: array<string, bool>}
     */
    public static function current(ShopWebsite $website): array
    {
        $draft = $website->draft();

        if ($draft === null || ! WebsiteTemplate::from($draft['template'])->isClinic()) {
            return self::saved($website);
        }

        return ['template' => $draft['template'], ...self::fromSettings($draft)];
    }

    /**
     * What is written into the settings: only the look values that are set; the words, all four (empty ones null).
     *
     * @param  array{look: array<string, string>, words: array<string, string|null>, sections: array<string, bool>}  $state
     * @return array{look: array<string, string>, words: array<string, string|null>, sections: array<string, bool>}
     */
    public static function toSettings(array $state): array
    {
        return ['look' => $state['look'], 'words' => $state['words'], 'sections' => $state['sections']];
    }

    /**
     * The design if it is one of the clinic's, else the first.
     */
    public static function design(WebsiteTemplate|string|null $template): WebsiteTemplate
    {
        $template = $template instanceof WebsiteTemplate ? $template : WebsiteTemplate::tryFrom((string) $template);

        return $template?->isClinic() ? $template : WebsiteTemplate::Clinic;
    }

    /**
     * What each design uses when nothing is overridden (the colours as hex, for the Studio to show as "the design's own").
     *
     * @return array{accent: string, secondary: string, background: string, text: string, band: string, headingFont: string, bodyFont: string, corners: string, theme: string, textSize: string}
     */
    public static function defaults(WebsiteTemplate|string $template): array
    {
        $design = self::DESIGNS[self::design($template)->value];
        $paper = self::paper($design, [], 0);

        return [
            'accent' => $design['accent'],
            'secondary' => $design['accent'],
            'background' => $design['bg'][0],
            'text' => $design['text'][0],
            'band' => self::accentTokens($design, $design['accent'], 0, $paper)['--band'] ?? $design['bg'][0],
            'headingFont' => $design['headingFont'],
            'bodyFont' => $design['bodyFont'],
            'corners' => 'soft',
            'theme' => 'auto',
            'textSize' => 'normal',
        ];
    }

    /**
     * The options the Studio offers.
     *
     * @return array<string, mixed>
     */
    public static function options(): array
    {
        $labelled = fn (array $options): array => array_map(fn (string $id, string $label): array => ['id' => $id, 'label' => __($label)], array_keys($options), array_values($options));
        $offered = array_filter(self::FONTS, fn (array $font): bool => ! ($font['hidden'] ?? false));

        return [
            'fonts' => array_values(array_map(fn (string $id, array $font): array => ['id' => $id, 'label' => __($font['label']), 'stack' => $font['stack'], 'web' => isset($font['google']), 'sample' => 'Aa გა'], array_keys($offered), array_values($offered))),
            'fontsHref' => self::fontsHref(array_keys($offered)),
            'corners' => $labelled(self::CORNERS),
            'themes' => $labelled(self::THEMES),
            'textSizes' => $labelled(self::TEXT_SIZES),
            'accents' => self::ACCENTS,
        ];
    }

    /**
     * The one Google Fonts stylesheet that covers the web fonts among the given font ids (null: only system fonts).
     *
     * @param  list<string>  $ids
     */
    public static function fontsHref(array $ids): ?string
    {
        $families = [];

        foreach ($ids as $id) {
            if (isset(self::FONTS[$id]['google'])) {
                $families[self::FONTS[$id]['google']] = true;
            }
        }

        return $families === [] ? null : self::FONTS_URL.implode('&family=', array_keys($families)).'&display=swap';
    }

    /**
     * The stylesheet the page needs for the fonts a look chooses (titles and text), if any is a web font.
     *
     * @param  array<string, string>  $look
     */
    public static function fontHref(array $look, WebsiteTemplate|string $template): ?string
    {
        $design = self::DESIGNS[self::design($template)->value];

        return self::fontsHref([$look['headingFont'] ?? $design['headingFont'], $look['bodyFont'] ?? $design['bodyFont']]);
    }

    /**
     * The page colour in light and dark (for the browser's theme colour).
     *
     * @param  array<string, string>  $look
     * @return array{0: string, 1: string}
     */
    public static function pageColors(array $look, WebsiteTemplate|string $template): array
    {
        $design = self::DESIGNS[self::design($template)->value];

        return [self::paper($design, $look, 0)['bg'], self::paper($design, $look, 1)['bg']];
    }

    /**
     * The CSS that puts a look over the design: nothing when the look is empty.
     *
     * @param  array<string, string>  $look
     */
    public static function css(array $look, WebsiteTemplate|string $template): string
    {
        $tokens = self::tokens($look, $template);
        $block = fn (array $vars): string => implode('', array_map(fn (string $name, string $value): string => $name.':'.$value.';', array_keys($vars), array_values($vars)));
        $css = $tokens['root'] === [] && $tokens['light'] === [] ? '' : ':root{'.$block($tokens['root']).$block($tokens['light']).'}';

        if ($tokens['dark'] !== []) {
            $css .= 'html[data-theme="dark"]{'.$block($tokens['dark']).'}@media (prefers-color-scheme: dark){html:not([data-theme]){'.$block($tokens['dark']).'}}';
        }

        return $css;
    }

    /**
     * The variables a look sets: for both modes (colours), and once (shape, type, size).
     *
     * @param  array<string, string>  $look
     * @return array{root: array<string, string>, light: array<string, string>, dark: array<string, string>}
     */
    public static function tokens(array $look, WebsiteTemplate|string $template): array
    {
        $design = self::DESIGNS[self::design($template)->value];
        $root = [];

        if (isset($look['corners']) && $look['corners'] !== 'soft') {
            foreach (['--r-sm', '--r-md', '--r-lg', '--r-xl', '--r-pill'] as $index => $name) {
                $root[$name] = $design['radii'][$look['corners']][$index].'px';
            }
        }

        if (isset($look['bodyFont']) || isset($look['headingFont'])) {
            $heading = $look['headingFont'] ?? $design['headingFont'];
            $body = $look['bodyFont'] ?? $design['bodyFont'];
            $root['--font-body'] = self::FONTS[$body]['stack'];
            $root['--font-display'] = self::FONTS[$heading]['stack'];
        }

        if (isset($look['textSize']) && $look['textSize'] !== 'normal') {
            $root['font-size'] = self::SIZES[$look['textSize']];
        }

        return ['root' => $root, 'light' => self::colorTokens($design, $look, 0), 'dark' => self::colorTokens($design, $look, 1)];
    }

    /**
     * What the preview page needs to run the same maths in the browser.
     *
     * @return array<string, mixed>
     */
    public static function spec(WebsiteTemplate|string $template): array
    {
        $design = self::DESIGNS[self::design($template)->value];

        return [
            ...array_diff_key($design, ['accent' => true]),
            'defaults' => self::defaults($template),
            'stacks' => array_map(fn (array $font): string => $font['stack'], self::FONTS),
            'google' => array_filter(array_map(fn (array $font): ?string => $font['google'] ?? null, self::FONTS)),
            'fontsUrl' => self::FONTS_URL,
            'sizes' => self::SIZES,
            'ink' => self::LIGHT_INK,
        ];
    }

    /**
     * The colour variables of one mode (0 light, 1 dark): page, text, accent, second button and closing band.
     *
     * @param  array<string, mixed>  $design
     * @param  array<string, string>  $look
     * @return array<string, string>
     */
    private static function colorTokens(array $design, array $look, int $mode): array
    {
        $paper = self::paper($design, $look, $mode);
        $tokens = $paper['tokens'];

        if (isset($look['accent'])) {
            $tokens = [...$tokens, ...self::accentTokens($design, $look['accent'], $mode, $paper)];
        }

        if (isset($look['secondary'])) {
            $percent = max($design['tint'][$mode], 12) / 100;
            $quiet = self::mix($paper['bg'], $look['secondary'], $percent);
            $tokens['--quiet-bg'] = $quiet;
            $tokens['--quiet-ink'] = self::settle($look['secondary'], self::toward($quiet), [$quiet], 4.5);
        }

        if (isset($look['band'])) {
            $tokens['--band'] = $look['band'];
            $tokens['--on-band'] = self::readable($look['band']);
        } elseif ($design['kind'] === 'editorial' && $paper['tokens'] !== []) {
            $tokens['--band'] = $paper['bg'];
            $tokens['--on-band'] = $paper['ink'];
        }

        return $tokens;
    }

    /**
     * The page colours of one mode: the design's own, or the owner's background and text with everything derived from
     * them (recessed and card colours, muted text, hairlines), each text colour settled to read at 4.5:1 on all of them.
     * Dark mode takes the background mixed far toward near-black, and the text mixed toward white.
     *
     * @param  array<string, mixed>  $design
     * @param  array<string, string>  $look
     * @return array{bg: string, surface: string, ink: string, tokens: array<string, string>}
     */
    private static function paper(array $design, array $look, int $mode): array
    {
        $bg = $design['bg'][$mode];
        $surface = $design['surface'][$mode];
        $card = $design['card'][$mode];
        $hasBackground = isset($look['background']);

        if (! $hasBackground && ! isset($look['text'])) {
            return ['bg' => $bg, 'surface' => $surface, 'ink' => $design['text'][$mode], 'tokens' => []];
        }

        $tints = $design['tints'][$mode] ?? [];

        if ($hasBackground) {
            $bg = $mode === 0 ? $look['background'] : self::mix($look['background'], '#0b0b0c', .88);
            $level = self::luminance($bg);

            // Recessed and card colours move away from the text's end of the scale, so text keeps its margin on them.
            if (self::toward($bg) === '#000000') {
                $surface = self::mix($bg, $level > .45 ? '#000000' : '#ffffff', $level > .45 ? .04 : .06);
                $card = self::mix($bg, '#ffffff', $level > .45 ? .55 : .3);
            } else {
                $surface = self::mix($bg, $level < .05 ? '#ffffff' : '#000000', .06);
                $card = self::mix($bg, $level < .05 ? '#ffffff' : '#000000', $level < .05 ? .05 : .04);
            }

            if ($design['kind'] === 'soft') {
                $tints = array_map(fn (string $hue): string => self::chip($bg, $hue, $mode === 0 ? .14 : .16), ['#ff9a6a', '#3fcf9a', '#4aa3f0']);
            }
        }

        if ($design['kind'] === 'soft' && isset($look['accent'])) {
            $tints[] = $mode === 0 ? self::chip($hasBackground ? $bg : '#ffffff', $look['accent'], .14) : self::settle(self::mix($bg, $look['accent'], .2), '#000000', ['#f3f0fa'], 4.5);
        }

        $against = [$bg, $surface, $card, ...$tints];
        $text = isset($look['text']) ? ($mode === 0 ? $look['text'] : self::mix($look['text'], '#ffffff', .85)) : $design['text'][$mode];
        $ink = self::settle($text, self::toward($bg), $against, 4.5);
        $muted = self::settle(self::mix($ink, $bg, .4), $ink, $against, 4.5);
        $strong = in_array($design['kind'], ['editorial', 'bold'], true);

        $tokens = [
            '--ink' => $ink,
            '--muted' => $muted,
            '--line' => 'color-mix(in srgb, '.$ink.' '.$design['line'][$mode].'%, transparent)',
            '--rule' => $strong ? $ink : 'color-mix(in srgb, '.$ink.' 20%, transparent)',
        ];

        if ($hasBackground) {
            $tokens = ['--bg' => $bg, '--surface' => $surface, '--card' => $card, '--glass' => 'color-mix(in srgb, '.$bg.' 78%, transparent)', ...$tokens];

            if ($design['kind'] === 'soft') {
                $tokens = [...$tokens, '--t2' => $tints[0], '--t3' => $tints[1], '--t4' => $tints[2]];
            }
        }

        if ($design['kind'] === 'bold') {
            $tokens['--edge'] = $ink;
        }

        if ($design['kind'] === 'editorial') {
            $tokens['--btn-bg'] = $ink;
            $tokens['--btn-ink'] = $bg;
        }

        return ['bg' => $bg, 'surface' => $surface, 'ink' => $ink, 'tokens' => $tokens];
    }

    /**
     * @param  array<string, mixed>  $design
     * @param  array{bg: string, surface: string, ink: string, tokens: array<string, string>}  $paper
     * @return array<string, string>
     */
    private static function accentTokens(array $design, string $accent, int $mode, array $paper): array
    {
        $dark = $mode === 1;
        $on = self::readable($accent);
        $tokens = [
            '--accent' => $accent,
            '--accent-ink' => self::settle($accent, self::toward($paper['bg']), [$paper['bg'], $paper['surface']], 4.5),
            '--on-accent' => $on,
            '--tint' => 'color-mix(in srgb, '.$accent.' '.$design['tint'][$mode].'%, transparent)',
        ];

        if ($design['kind'] === 'editorial') {
            return $tokens;
        }

        $tokens['--btn-bg'] = $accent;
        $tokens['--btn-ink'] = $on;

        if ($design['kind'] === 'bold') {
            return [...$tokens, '--band' => $accent, '--on-band' => $on];
        }

        if ($design['kind'] === 'calm') {
            return [...$tokens, '--band' => self::settle($accent, '#000000', ['#ffffff'], 4.5, $dark ? 38 : 12), '--on-band' => '#ffffff'];
        }

        // Soft: a pale wash of the accent as the band and chips, its own dark shade as their text.
        if (! $dark) {
            $wash = self::chip(isset($paper['tokens']['--bg']) ? $paper['bg'] : '#ffffff', $accent, .14);

            return [...$tokens, '--band' => $wash, '--on-band' => self::settle($accent, self::toward($wash), [$wash], 4.5, 45), '--t1' => $wash];
        }

        $band = self::settle(self::mix($paper['bg'], $accent, .22), '#000000', ['#f1edff'], 4.5);

        return [...$tokens, '--band' => $band, '--on-band' => '#f1edff', '--t1' => self::settle(self::mix($paper['bg'], $accent, .2), '#000000', ['#f3f0fa'], 4.5)];
    }

    /**
     * A pale wash of $color over $base, kept light (or dark) enough for text at the end of the scale to read on it.
     */
    private static function chip(string $base, string $color, float $amount): string
    {
        return self::settle(self::mix($base, $color, $amount), $base, [self::toward($base)], 4.5);
    }

    /**
     * Black or white, whichever the colour reads on (the end of the scale to settle toward).
     */
    private static function toward(string $color): string
    {
        return self::luminance($color) > .179 ? '#000000' : '#ffffff';
    }

    /**
     * Text on the colour: the design's near-black or white, and pure black when neither reaches 4.5:1.
     */
    public static function readable(string $color): string
    {
        $on = self::onAccent($color);

        if (self::contrast($on, $color) >= 4.5) {
            return $on;
        }

        return self::contrast('#ffffff', $color) >= self::contrast('#000000', $color) ? '#ffffff' : '#000000';
    }

    /**
     * Black or white, whichever reads better on the colour (always at least 4.5:1).
     */
    public static function onAccent(string $color): string
    {
        return self::contrast('#ffffff', $color) >= self::contrast(self::LIGHT_INK, $color) ? '#ffffff' : self::LIGHT_INK;
    }

    /**
     * The colour moved toward $toward, a step at a time from $from percent, until it reads at $min:1 on every colour.
     *
     * @param  list<string>  $against
     */
    public static function settle(string $color, string $toward, array $against, float $min, int $from = 0): string
    {
        for ($step = $from; $step <= 100; $step += 2) {
            $candidate = self::mix($color, $toward, $step / 100);

            if (min(array_map(fn (string $other): float => self::contrast($candidate, $other), $against)) >= $min) {
                return $candidate;
            }
        }

        return $toward;
    }

    public static function mix(string $from, string $to, float $amount): string
    {
        $a = self::rgb($from);
        $b = self::rgb($to);

        return '#'.implode('', array_map(fn (int $index): string => str_pad(dechex((int) round($a[$index] * (1 - $amount) + $b[$index] * $amount)), 2, '0', STR_PAD_LEFT), [0, 1, 2]));
    }

    /**
     * WCAG contrast ratio of two "#rrggbb" colours.
     */
    public static function contrast(string $first, string $second): float
    {
        $one = self::luminance($first);
        $two = self::luminance($second);

        return (max($one, $two) + .05) / (min($one, $two) + .05);
    }

    public static function luminance(string $color): float
    {
        [$red, $green, $blue] = array_map(function (int $channel): float {
            $value = $channel / 255;

            return $value <= .03928 ? $value / 12.92 : (($value + .055) / 1.055) ** 2.4;
        }, self::rgb($color));

        return .2126 * $red + .7152 * $green + .0722 * $blue;
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private static function rgb(string $color): array
    {
        $hex = ltrim($color, '#');

        return [(int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2))];
    }
}
