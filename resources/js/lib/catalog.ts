import { usePage } from '@inertiajs/react';
import type { ShopType } from '@/types/global';

/** The kinds of shop, in the order the settings list them (labels are translation keys). */
export const SHOP_TYPES: { value: ShopType; label: string }[] = [
    { value: 'clothing', label: 'Clothing' },
    { value: 'shoes', label: 'Shoes' },
    { value: 'cosmetics', label: 'Cosmetics and perfume' },
    { value: 'jewelry', label: 'Jewelry and accessories' },
    { value: 'electronics', label: 'Electronics' },
    { value: 'food', label: 'Food and sweets' },
    { value: 'home', label: 'Home and decor' },
    { value: 'other', label: 'Something else' },
];

/**
 * What a product's two options are called in this shop ("Size" and "Color" for clothes, "Volume" and "Shade" for
 * cosmetics, or the owner's own words), already in the reader's language, plus the one-tap values for the first one.
 */
export function useCatalog() {
    const { catalog } = usePage().props;
    const [first, second] = catalog?.options ?? ['Option', 'Color'];

    return {
        type: catalog?.type ?? 'other',
        first,
        second,
        /** "Size or color", for labels that cover both options. */
        both: `${first} / ${second}`,
        quickValues: catalog?.quickValues ?? [],
        /** One row of one-tap values per kind of goods the shop sells (clothes sizes, shoe sizes). */
        quickGroups: catalog?.quickGroups ?? [],
    };
}
