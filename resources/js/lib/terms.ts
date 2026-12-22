/**
 * The everyday words of an appointments business. The booking engine speaks like a clinic (doctor, patient, clinic);
 * for a barbershop, salon or studio those words are swapped for specialist, client and business, in English and in
 * Georgian (stem swaps, so the case endings stay right). A clinic and every other business are left untouched.
 * The same table lives in app/Support/Terms.php: change both together.
 */

/** English: whole words, matched case-insensitively, the case of the first letter is kept. */
const ENGLISH: Record<string, string> = {
    doctors: 'specialists',
    doctor: 'specialist',
    patients: 'clients',
    patient: 'client',
    clinics: 'businesses',
    clinic: 'business',
};

/** Georgian: longest stems first. */
const GEORGIAN: [string, string][] = [
    ['ექიმმ', 'სპეციალისტმ'],
    ['ექიმ', 'სპეციალისტ'],
    ['პაციენტმ', 'კლიენტმ'],
    ['პაციენტ', 'კლიენტ'],
    ['კლინიკაში', 'ბიზნესში'],
    ['კლინიკამ', 'ბიზნესმა'],
    ['კლინიკას', 'ბიზნესს'],
    ['კლინიკის', 'ბიზნესის'],
    ['კლინიკა', 'ბიზნესი'],
];

const ENGLISH_PATTERN = new RegExp(`(?<!:)\\b(${Object.keys(ENGLISH).join('|')})\\b`, 'giu');

/** The text with the clinic words swapped for everyday ones. */
export function applyTerms(text: string): string {
    if (text === '') {
        return text;
    }

    let result = text.replace(ENGLISH_PATTERN, (word) => {
        const swapped = ENGLISH[word.toLowerCase()];

        return word.charAt(0) !== word.charAt(0).toLowerCase() ? swapped.charAt(0).toUpperCase() + swapped.slice(1) : swapped;
    });

    for (const [stem, replacement] of GEORGIAN) {
        result = result.replaceAll(stem, replacement);
    }

    return result;
}

/** Applies the words only when the business is an appointments one; every other text passes through untouched. */
export function termsFor(text: string, active: boolean): string {
    return active ? applyTerms(text) : text;
}
