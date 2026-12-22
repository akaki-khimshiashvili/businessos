import { LayoutGrid, Search, X } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type RefObject } from 'react';
import { useT } from './i18n';
import { Link, type Nav, type Router } from './router';
import { Slider } from './Slider';
import type { Catalog, Product } from './types';
import { ProductPhoto, Sheet } from './ui';

/** From this many categories on, the panel with all of them gets a field to find one by name. */
const FIND_FROM = 10;

export interface CategoryCover {
    name: string;
    count: number;
    cover: Product | null;
}

/** Products that have a photo, the best sellers first, then the newest. */
export function withPhotos(products: Product[]): Product[] {
    return products
        .filter((product) => product.image && product.available)
        .sort((a, b) => (a.rank ?? Number.MAX_SAFE_INTEGER) - (b.rank ?? Number.MAX_SAFE_INTEGER) || b.addedAt.localeCompare(a.addedAt));
}

/** What a photo of the owner's own needs to be drawn like a product photo (its name is the shop's, for screen readers). */
export function blankPhoto(name: string): Product {
    return { id: 0, slug: '', name, category: null, price: 0, regularPrice: null, sale: null, image: null, srcset: null, sizes: [], colors: [], variants: [], available: true, fewLeft: false, addedAt: '', rank: null };
}

/** For each category: the photo the owner chose for it, else its best-selling product's (its cover), and how many items it holds. */
export function useCategoryCovers(catalog: Catalog): CategoryCover[] {
    return useMemo(() => {
        const covers = new Map<string, Product>();
        withPhotos(catalog.products).forEach((product) => product.category !== null && !covers.has(product.category) && covers.set(product.category, product));

        return catalog.categories.map((category) => ({
            name: category.name,
            count: category.count,
            cover: category.image ? { ...blankPhoto(category.name), image: category.image, srcset: category.srcset ?? null } : (covers.get(category.name) ?? null),
        }));
    }, [catalog.products, catalog.categories]);
}

export const categoryLink = (name: string) => `shop?c=${encodeURIComponent(name)}`;

/** A category's first letter in the display face, where it has no photo. */
export function CategoryInitial({ name, className = '' }: { name: string; className?: string }) {
    return (
        <span className={`display flex items-center justify-center leading-none text-ink/30 select-none ${className}`} aria-hidden="true">
            {Array.from(name.trim())[0] ?? ''}
        </span>
    );
}

/**
 * Every category in one panel, with its photo and how many items it holds, however many there are: opened from the home
 * page, the shop's category row and the footer, which each show only a few.
 */
export function CategoriesSheet({ catalog, router }: { catalog: Catalog; router: Router }) {
    const t = useT();
    const open = router.overlay === 'categories';
    const covers = useCategoryCovers(catalog);
    const [query, setQuery] = useState('');
    const input = useRef<HTMLInputElement>(null);
    const findable = covers.length >= FIND_FROM;
    const trimmed = query.trim().toLocaleLowerCase();
    const shown = trimmed ? covers.filter(({ name }) => name.toLocaleLowerCase().includes(trimmed)) : covers;

    useEffect(() => {
        if (open) {
            setQuery('');
        }
    }, [open]);

    return (
        <Sheet
            open={open}
            onClose={() => router.nav.close()}
            title={t('All categories (:count)', { count: covers.length })}
            toolbar={
                findable ? (
                    <label className="rounded-button flex h-11 items-center gap-2 bg-tint px-4 focus-within:shadow-[0_0_0_2px_var(--accent)]">
                        <Search className="size-4 shrink-0 text-muted" aria-hidden="true" />
                        <span className="sr-only">{t('Find a category')}</span>
                        <input ref={input} type="search" value={query} onChange={(event) => setQuery(event.target.value)} placeholder={t('Find a category')} autoComplete="off" className="h-full min-w-0 flex-1 bg-transparent text-base outline-none placeholder:text-muted sm:text-sm" />
                        {query && (
                            <button
                                type="button"
                                onClick={() => {
                                    setQuery('');
                                    input.current?.focus();
                                }}
                                className="press focus-ring -mr-2 flex size-8 shrink-0 items-center justify-center rounded-full text-muted hover:text-ink"
                                aria-label={t('Clear search')}
                            >
                                <X className="size-4" />
                            </button>
                        )}
                    </label>
                ) : undefined
            }
        >
            {shown.length > 0 ? (
                <ul className="flex flex-col p-3">
                    {shown.map(({ name, count, cover }) => (
                        <li key={name}>
                            <Link nav={router.nav} to={categoryLink(name)} className="press focus-ring rounded-panel flex min-h-16 items-center gap-3.5 p-2 hover:bg-tint">
                                <span className="rounded-inner flex size-12 shrink-0 items-center justify-center overflow-hidden bg-tint">
                                    {cover?.image ? <ProductPhoto product={cover} sizes="48px" plain /> : <CategoryInitial name={name} className="text-xl" />}
                                </span>
                                <span className="wrap-any min-w-0 flex-1 font-medium">{name}</span>
                                <span className="shrink-0 pr-1 text-sm text-muted tabular-nums">{count}</span>
                            </Link>
                        </li>
                    ))}
                </ul>
            ) : (
                <p className="px-6 py-16 text-center text-pretty text-muted">{t('No category with that name.')}</p>
            )}
        </Sheet>
    );
}

/**
 * The shop page's categories in one sideways row: the current one is marked and in view. The first button opens all of
 * them at once when the row is long.
 */
export function CategoryRow({ catalog, nav, current, onPick }: { catalog: Catalog; nav: Nav; current: string | null; onPick: (category: string | null) => void }) {
    const t = useT();
    const selected = useRef<HTMLLIElement>(null);
    const items = [{ name: null as string | null, label: t('All products') }, ...catalog.categories.map(({ name }) => ({ name: name as string | null, label: name }))];

    if (catalog.categories.length < 2) {
        return null;
    }

    return (
        <div className="flex items-center gap-2">
            {catalog.categories.length > 6 && (
                <button type="button" onClick={() => nav.open('categories')} aria-label={t('All categories (:count)', { count: catalog.categories.length })} className="press focus-ring rounded-button flex size-10 shrink-0 items-center justify-center border border-line bg-surface hover:border-ink/40">
                    <LayoutGrid className="size-4" aria-hidden="true" />
                </button>
            )}
            <div className="min-w-0 flex-1">
                <Slider label={t('Categories')} slim keepInView={selected as RefObject<HTMLElement | null>} viewKey={current ?? ''}>
                    {items.map(({ name, label }) => {
                        const active = name === current;

                        return (
                            <li key={name ?? '*'} ref={active ? selected : undefined} className="shrink-0">
                                <button
                                    type="button"
                                    onClick={() => onPick(name)}
                                    aria-pressed={active}
                                    className={`press focus-ring rounded-button flex h-10 items-center border px-4 text-sm font-medium whitespace-nowrap ${active ? 'border-ink bg-ink text-bg' : 'border-line bg-surface text-ink hover:border-ink/40'}`}
                                >
                                    {label}
                                </button>
                            </li>
                        );
                    })}
                </Slider>
            </div>
        </div>
    );
}
