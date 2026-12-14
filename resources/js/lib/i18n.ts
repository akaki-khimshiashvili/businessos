import { usePage } from '@inertiajs/react';
import { useCallback } from 'react';
import { inflectGeorgianDates } from './georgian-dates';

type Replacements = Record<string, string | number>;

/**
 * Translations use the English text as the key (same as Laravel's JSON files),
 * so a missing Georgian string falls back to readable English instead of a key.
 */
export function translate(dictionary: Record<string, string>, key: string, replacements: Replacements = {}): string {
    let text = dictionary[key] ?? key;

    for (const [name, value] of Object.entries(replacements)) {
        text = text.replaceAll(`:${name}`, String(value));
    }

    return inflectGeorgianDates(text);
}

export function useT() {
    const { translations } = usePage().props;

    return useCallback((key: string, replacements?: Replacements) => translate(translations, key, replacements), [translations]);
}

export function useLocale() {
    return usePage().props.app.locale;
}
