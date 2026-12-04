import { sortSizes } from './colors';
import type { Product } from './types';

export type SortKey = 'popular' | 'new' | 'price-asc' | 'price-desc';

/** What the buyer narrowed the list to. Kept in the address (?c=…&size=…), so a filtered list can be shared. */
export interface Filters {
    category: string | null;
    sizes: string[];
    colors: string[];
    min: number | null;
    max: number | null;
    inStock: boolean;
    /** Only items on sale. */
    sale: boolean;
    query: string;
    sort: SortKey;
}

export const EMPTY_FILTERS: Filters = { category: null, sizes: [], colors: [], min: null, max: null, inStock: false, sale: false, query: '', sort: 'popular' };

const SORTS: SortKey[] = ['popular', 'new', 'price-asc', 'price-desc'];

export function readFilters(search: string): Filters {
    const params = new URLSearchParams(search);
    const list = (name: string) => (params.get(name) ?? '').split(',').map((value) => value.trim()).filter(Boolean);
    const number = (name: string) => {
        const value = Number.parseFloat(params.get(name) ?? '');

        return Number.isFinite(value) && value >= 0 ? value : null;
    };
    const sort = params.get('sort') as SortKey | null;

    return {
        category: params.get('c') || null,
        sizes: list('size'),
        colors: list('color'),
        min: number('min'),
        max: number('max'),
        inStock: params.get('stock') === '1',
        sale: params.get('sale') === '1',
        query: params.get('q') ?? '',
        sort: sort !== null && SORTS.includes(sort) ? sort : 'popular',
    };
}

export function writeFilters(filters: Filters): string {
    const params = new URLSearchParams();

    if (filters.category) params.set('c', filters.category);
    if (filters.sizes.length) params.set('size', filters.sizes.join(','));
    if (filters.colors.length) params.set('color', filters.colors.join(','));
    if (filters.min !== null) params.set('min', String(filters.min));
    if (filters.max !== null) params.set('max', String(filters.max));
    if (filters.inStock) params.set('stock', '1');
    if (filters.sale) params.set('sale', '1');
    if (filters.query.trim()) params.set('q', filters.query.trim());
    if (filters.sort !== 'popular') params.set('sort', filters.sort);

    const query = params.toString();

    return query ? `?${query}` : '';
}

/** How many of the side filters (not category, search or order) are on, for the "Filters (2)" badge. */
export function activeFilterCount(filters: Filters): number {
    return filters.sizes.length + filters.colors.length + (filters.min !== null || filters.max !== null ? 1 : 0) + (filters.inStock ? 1 : 0) + (filters.sale ? 1 : 0);
}

/** Whether the buyer narrowed the list in any way (the list then says so, and offers to clear it). */
export function isFiltered(filters: Filters): boolean {
    return filters.category !== null || filters.query.trim() !== '' || activeFilterCount(filters) > 0;
}

/** Whether a product's name or category holds the words typed (each word anywhere, in any order). */
export function matchesQuery(product: Product, query: string): boolean {
    const words = normalize(query).split(/\s+/).filter(Boolean);
    const haystack = normalize(`${product.name} ${product.otherName ?? ''} ${product.category ?? ''} ${product.colors.join(' ')}`);

    return words.every((word) => haystack.includes(word));
}

const normalize = (value: string) => value.trim().toLocaleLowerCase();

/**
 * The products to show, in order. Sizes and colors match when the product has any of the picked ones; with
 * "in stock only", the picked size and color must be available together.
 */
export function applyFilters(products: Product[], filters: Filters): Product[] {
    const sizes = filters.sizes.map(normalize);
    const colors = filters.colors.map(normalize);
    const query = normalize(filters.query);

    const matches = products.filter((product) => {
        if (filters.category && product.category !== filters.category) return false;
        if (query && !matchesQuery(product, query)) return false;
        if (filters.sale && product.regularPrice === null) return false;
        if (filters.min !== null && product.price < filters.min * 100) return false;
        if (filters.max !== null && product.price > filters.max * 100) return false;

        const variants = product.variants.filter(
            (variant) =>
                (!sizes.length || sizes.includes(normalize(variant.size ?? ''))) &&
                (!colors.length || colors.includes(normalize(variant.color ?? ''))) &&
                (!filters.inStock || variant.available),
        );

        return variants.length > 0;
    });

    const byNewest = (a: Product, b: Product) => b.addedAt.localeCompare(a.addedAt) || b.id - a.id;
    const sorters: Record<SortKey, (a: Product, b: Product) => number> = {
        // Bestsellers first, then the newest; sold-out items sink to the end in every order but price.
        popular: (a, b) => (a.rank ?? Infinity) - (b.rank ?? Infinity) || byNewest(a, b),
        new: byNewest,
        'price-asc': (a, b) => a.price - b.price,
        'price-desc': (a, b) => b.price - a.price,
    };

    return matches.sort((a, b) => {
        if (filters.sort !== 'price-asc' && filters.sort !== 'price-desc' && a.available !== b.available) {
            return a.available ? -1 : 1;
        }

        return sorters[filters.sort](a, b);
    });
}

/** The sizes and colors that exist among the products (in the chosen category), for the filter sheet. */
export function facets(products: Product[], category: string | null): { sizes: string[]; colors: string[]; maxPrice: number } {
    const pool = category ? products.filter((product) => product.category === category) : products;
    const sizes = new Set<string>();
    const colors = new Set<string>();

    for (const product of pool) {
        product.sizes.forEach((size) => sizes.add(size));
        product.colors.forEach((color) => colors.add(color));
    }

    return {
        sizes: sortSizes([...sizes]),
        colors: [...colors].sort((a, b) => a.localeCompare(b)),
        maxPrice: Math.ceil(Math.max(0, ...pool.map((product) => product.price)) / 100),
    };
}
