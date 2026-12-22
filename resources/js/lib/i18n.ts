import { usePage } from '@inertiajs/react';
import { createContext, useCallback, useContext } from 'react';
import { inflectGeorgianDates } from './georgian-dates';
import { termsFor } from './terms';

type Replacements = Record<string, string | number>;

/**
 * Translations use the English text as the key (same as Laravel's JSON files),
 * so a missing Georgian string falls back to readable English instead of a key.
 */
export function translate(dictionary: Record<string, string>, key: string, replacements: Replacements = {}, appointments = false): string {
    // The clinic words are swapped before the placeholders are filled, so a shop named "Clinic X" keeps its name.
    let text = termsFor(dictionary[key] ?? key, appointments);

    for (const [name, value] of Object.entries(replacements)) {
        text = text.replaceAll(`:${name}`, String(value));
    }

    return inflectGeorgianDates(text);
}

/** Pages with no shared shop (an invite link) wrap their content in this to speak an appointments business's words. */
export const AppointmentsTerms = createContext(false);

export function useT() {
    const forced = useContext(AppointmentsTerms);
    const { translations, shop, clinic } = usePage<{ translations: Record<string, string>; shop?: { businessType?: string } | null; clinic?: { businessType?: string } }>().props;
    // The signed-in app reads the shared shop; the public booking pages have no shop, only the clinic they show.
    const appointments = forced || (clinic?.businessType ?? shop?.businessType) === 'appointments';

    return useCallback((key: string, replacements?: Replacements) => translate(translations, key, replacements, appointments), [translations, appointments]);
}

export function useLocale() {
    return usePage().props.app.locale;
}
