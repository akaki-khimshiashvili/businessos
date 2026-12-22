import { usePage } from '@inertiajs/react';
import { COLORS, colorKey, findColor } from '@/storefront/colors';

/** The ready values of one product option, from the server (App\Services\Catalog\OptionLists). */
export interface OptionList {
    kind: string;
    /** The list cannot be complete (models, flavors), so the owner may add a value of their own. */
    open: boolean;
    groups: { label: string; values: string[] }[];
    /** Values the shop typed itself before. */
    used: string[];
}

const EMPTY: OptionList = { kind: 'any', open: true, groups: [], used: [] };

/** Both lists of this shop: the first option (size, volume…) and the second (color, material…). */
export function useOptionLists(): [OptionList, OptionList] {
    const { optionLists } = usePage<{ optionLists?: [OptionList, OptionList] | null }>().props;

    return [optionLists?.[0] ?? EMPTY, optionLists?.[1] ?? EMPTY];
}

/** Lists whose values have a color dot on the website. */
export const showsColors = (list: OptionList) => list.kind === 'color' || list.kind === 'shade';

export interface OptionChoice {
    value: string;
    /** Everything it can be found by: a color answers to its Georgian, English and Russian names. */
    names: string[];
    fill?: string;
}

/** Every color, named in the language the shop's buyers read. */
export function colorChoices(georgian: boolean): OptionChoice[] {
    return COLORS.map((color) => ({ value: georgian ? color.ka : color.en, names: [color.ka, color.en, ...color.also].map(colorKey), fill: color.fill ?? color.hex }));
}

/** Two spellings of one value ("30ml" and "30 ML", "black" and "შავი" in a color list). */
export function sameOption(list: OptionList, first: string, second: string): boolean {
    const plain = (value: string) => value.trim().toLocaleLowerCase().replace(/\s+/g, '');

    if (plain(first) === plain(second)) {
        return true;
    }

    if (!showsColors(list)) {
        return false;
    }

    const color = findColor(first);

    return color !== null && color === findColor(second) && [first, second].every((name) => [color.ka, color.en, ...color.also].some((known) => colorKey(known) === colorKey(name)));
}

/** Whether two names differ by a slip of the finger or two. */
export function isNearMiss(typed: string, name: string): boolean {
    if (typed.length < 3 || Math.abs(typed.length - name.length) > 2) {
        return false;
    }

    let previous = Array.from({ length: name.length + 1 }, (_, index) => index);

    for (let row = 1; row <= typed.length; row++) {
        const current = [row];

        for (let column = 1; column <= name.length; column++) {
            current[column] = Math.min(previous[column] + 1, current[column - 1] + 1, previous[column - 1] + (typed[row - 1] === name[column - 1] ? 0 : 1));
        }

        previous = current;
    }

    return previous[name.length] <= (typed.length < 5 ? 1 : 2);
}
