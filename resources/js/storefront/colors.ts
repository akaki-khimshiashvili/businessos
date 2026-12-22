import colors from '../../data/colors.json';

/**
 * The one list of colors: the product form offers these names and the website draws its color dots from them. The server
 * reads the same file (App\Services\Catalog\OptionLists).
 */
export interface ShopColor {
    ka: string;
    en: string;
    /** Other spellings and languages of the same color. */
    also: string[];
    hex: string;
    /** How the dot is painted when one plain color cannot show it (striped, multicolor). */
    fill?: string;
}

export const COLORS: ShopColor[] = colors;

/** One spelling for comparing names: case, spaces and dashes do not matter. */
export function colorKey(name: string): string {
    return name.trim().toLocaleLowerCase().replaceAll('ё', 'е').replace(/[\s\-–]+/g, ' ');
}

const BY_NAME = new Map(COLORS.flatMap((color) => [color.ka, color.en, ...color.also].map((name): [string, ShopColor] => [colorKey(name), color])));

/** Longest names first, so "dark blue dress" is dark blue and not blue. */
const NAMES = [...BY_NAME.keys()].sort((a, b) => b.length - a.length);

/** The color of a name: the name itself, or a color word inside it ("matte black"). Whole words only: "blackberry" is not black. */
export function findColor(name: string | null | undefined): ShopColor | null {
    const key = colorKey(name ?? '');

    if (key === '') {
        return null;
    }

    const exact = BY_NAME.get(key);

    if (exact) {
        return exact;
    }

    const words = ` ${key.replace(/[^\p{L}\p{N}]+/gu, ' ')} `;
    const inside = NAMES.find((candidate) => words.includes(` ${candidate} `));

    return inside ? (BY_NAME.get(inside) ?? null) : null;
}

/** One plain color for a name, for tints. Unknown names get none. */
export function swatch(name: string | null | undefined): string | null {
    return findColor(name)?.hex ?? null;
}

/** What the dot next to a name is painted with (a CSS background). */
export function swatchFill(name: string | null | undefined): string | null {
    const color = findColor(name);

    return color ? (color.fill ?? color.hex) : null;
}

/** Sizes in the order people read them: XS → XXL, then numbers ascending, then the rest as typed. */
const LETTER_SIZES = ['XXS', 'XS', 'S', 'S/M', 'M', 'M/L', 'L', 'L/XL', 'XL', 'XXL', 'XXXL', '3XL', '4XL', '5XL'];

export function sortSizes(sizes: string[]): string[] {
    const rank = (size: string): [number, number, string] => {
        const upper = size.trim().toUpperCase();
        const letter = LETTER_SIZES.indexOf(upper);

        if (letter >= 0) {
            return [0, letter, upper];
        }

        const number = Number.parseFloat(upper.replace(',', '.'));

        return Number.isFinite(number) ? [1, number, upper] : [2, 0, upper];
    };

    return [...sizes].sort((a, b) => {
        const [groupA, valueA, textA] = rank(a);
        const [groupB, valueB, textB] = rank(b);

        return groupA - groupB || valueA - valueB || textA.localeCompare(textB);
    });
}
