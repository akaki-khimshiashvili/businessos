import { ChevronDown, Search, SlidersHorizontal, X } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, type Router } from './App';
import { activeFilterCount, applyFilters, EMPTY_FILTERS, facets, type Filters, type SortKey } from './filters';
import { money, useT } from './i18n';
import { TEMPLATES } from './themes';
import type { Catalog, Product } from './types';
import { Badges, Chip, ColorDot, Price, ProductPhoto, Sheet } from './ui';
import { sortSizes } from './colors';

interface Props {
    catalog: Catalog;
    filters: Filters;
    onFilters: (filters: Filters) => void;
    router: Router;
}

export function Listing({ catalog, filters, onFilters, router }: Props) {
    const t = useT();
    const [sheetOpen, setSheetOpen] = useState(false);
    const products = useMemo(() => applyFilters(catalog.products, filters), [catalog.products, filters]);
    const template = TEMPLATES[catalog.template];
    const update = (patch: Partial<Filters>) => onFilters({ ...filters, ...patch });
    const filterCount = activeFilterCount(filters);
    // A category that disappeared (all its items sold out or hidden) falls back to everything.
    const category = filters.category && catalog.categories.some((item) => item.name === filters.category) ? filters.category : null;

    return (
        <>
            <Hero catalog={catalog} />

            {/* Every shelf visible at once: pills wrap onto more lines instead of running off the edge. */}
            <nav className="mx-auto flex max-w-7xl flex-wrap gap-1.5 px-4 sm:gap-2 sm:px-6 lg:px-8" aria-label={t('All products')}>
                <CategoryTab selected={category === null} onClick={() => update({ category: null, sizes: [], colors: [] })} count={catalog.products.length}>
                    {t('All')}
                </CategoryTab>
                {catalog.categories.map((item) => (
                    <CategoryTab key={item.name} selected={category === item.name} onClick={() => update({ category: item.name, sizes: [], colors: [] })} count={item.count}>
                        {item.name}
                    </CategoryTab>
                ))}
            </nav>

            <section className="mx-auto max-w-7xl px-4 pt-6 sm:px-6 lg:px-8">
                <div className="flex flex-wrap items-center gap-3">
                    <SearchBox value={filters.query} onChange={(query) => update({ query })} />
                    <button
                        type="button"
                        onClick={() => setSheetOpen(true)}
                        className="press focus-ring rounded-button flex h-11 items-center gap-2 border border-line bg-surface px-4 text-sm font-medium hover:border-ink/40"
                    >
                        <SlidersHorizontal className="size-4" />
                        {t('Filters')}
                        {filterCount > 0 && <span className="flex size-5 items-center justify-center rounded-full bg-accent text-xs font-semibold text-accent-ink tabular-nums">{filterCount}</span>}
                    </button>
                    <SortMenu value={filters.sort} onChange={(sort) => update({ sort })} />
                </div>

                <ActiveFilters filters={filters} onFilters={onFilters} />

                <p className="mt-5 text-sm text-muted tabular-nums" aria-live="polite">
                    {t(':count items', { count: products.length })}
                </p>

                {products.length === 0 ? (
                    <div className="flex flex-col items-center gap-4 py-24 text-center">
                        <p className="text-muted">{t('Nothing matches these filters.')}</p>
                        <button type="button" onClick={() => onFilters({ ...EMPTY_FILTERS, sort: filters.sort })} className="press focus-ring rounded-button h-11 border border-line px-5 text-sm font-medium">
                            {t('Clear all')}
                        </button>
                    </div>
                ) : (
                    <ProductGrid key={`${filters.category}|${filters.query}|${filters.sort}|${filterCount}`} products={products} router={router} columns={template.columns} raised={template.card === 'raised'} />
                )}
            </section>

            <FilterSheet open={sheetOpen} onClose={() => setSheetOpen(false)} catalog={catalog} filters={{ ...filters, category }} onFilters={onFilters} />
        </>
    );
}

/** How many cards are drawn at first, and how many more each time the buyer nears the end of the list. */
const BATCH = 24;

/**
 * The product grid, drawn in batches: big catalogs open fast, and the next cards appear before the buyer reaches the
 * end (a marker below the last card is watched, well ahead of the screen). Photos load only as they come near.
 */
function ProductGrid({ products, router, columns, raised }: { products: Product[]; router: Router; columns: 3 | 4; raised: boolean }) {
    const [shown, setShown] = useState(BATCH);
    const marker = useRef<HTMLLIElement>(null);
    const hasMore = shown < products.length;

    useEffect(() => {
        if (!hasMore || !marker.current) {
            return;
        }

        const observer = new IntersectionObserver(([entry]) => entry.isIntersecting && setShown((count) => count + BATCH), { rootMargin: '1200px 0px' });
        observer.observe(marker.current);

        return () => observer.disconnect();
    }, [hasMore, shown]);

    return (
        <ul className={`mt-4 grid grid-cols-2 gap-x-3 gap-y-8 sm:gap-x-5 md:grid-cols-3 ${columns === 4 ? 'lg:grid-cols-4' : 'lg:gap-x-8'}`}>
            {products.slice(0, shown).map((product, index) => (
                // Only the first batch rises in; later ones appear in place while scrolling.
                <li key={product.id} className={index < BATCH ? 'rise' : undefined} style={{ ['--i' as string]: index }}>
                    <ProductCard product={product} router={router} raised={raised} eager={index < 4} />
                </li>
            ))}
            {hasMore && <li ref={marker} className="col-span-full h-px" aria-hidden="true" />}
        </ul>
    );
}

function Hero({ catalog }: { catalog: Catalog }) {
    const t = useT();
    const { shop } = catalog;
    const template = TEMPLATES[catalog.template];
    const meta = [shop.city, shop.deliveryFee !== null ? t('Delivery :amount', { amount: money(shop.deliveryFee) }) : null].filter(Boolean).join(' · ');

    if (template.hero === 'banner') {
        return (
            <section className="mx-auto max-w-7xl px-4 pt-5 sm:px-6 lg:px-8">
                <div className="rounded-theme flex flex-col gap-4 bg-accent px-6 py-10 text-accent-ink sm:px-10 sm:py-14">
                    <h1 className="display text-[clamp(2.5rem,8vw,5.5rem)] leading-[0.95]">{shop.name}</h1>
                    {shop.tagline && <p className="max-w-2xl text-lg text-pretty opacity-90 sm:text-xl">{shop.tagline}</p>}
                    {meta && <p className="text-sm font-medium opacity-75">{meta}</p>}
                </div>
            </section>
        );
    }

    if (template.hero === 'centered') {
        return (
            <section className="mx-auto flex max-w-3xl flex-col items-center gap-4 px-6 pt-16 pb-12 text-center sm:pt-24 sm:pb-16">
                <span className="h-px w-12 bg-accent" aria-hidden="true" />
                <h1 className="display text-[clamp(2.5rem,7vw,4.75rem)]">{shop.name}</h1>
                {shop.tagline && <p className="text-lg text-pretty text-muted sm:text-xl">{shop.tagline}</p>}
                {meta && <p className="text-sm text-muted">{meta}</p>}
            </section>
        );
    }

    return (
        <section className="mx-auto max-w-7xl px-4 pt-12 pb-10 sm:px-6 sm:pt-20 sm:pb-14 lg:px-8">
            <h1 className="display max-w-5xl text-[clamp(3rem,10vw,7.5rem)] leading-[0.95]">{shop.name}</h1>
            <div className="mt-6 flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between sm:gap-8">
                {shop.tagline ? <p className="max-w-xl text-lg text-pretty text-muted sm:text-xl">{shop.tagline}</p> : <span />}
                {meta && <p className="shrink-0 text-sm text-muted">{meta}</p>}
            </div>
        </section>
    );
}

function CategoryTab({ selected, onClick, count, children }: { selected: boolean; onClick: () => void; count: number; children: string }) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-pressed={selected}
            className={`press focus-ring rounded-button flex min-h-10 max-w-full items-center gap-1.5 border px-3.5 py-1.5 text-left text-sm text-pretty sm:min-h-11 sm:gap-2 sm:px-4 sm:py-2 sm:text-[0.95rem] ${
                selected ? 'border-accent bg-accent font-semibold text-accent-ink' : 'border-line bg-surface text-ink hover:border-ink/40'
            }`}
        >
            {children}
            <span className={`text-xs tabular-nums ${selected ? 'text-accent-ink/70' : 'text-muted'}`}>{count}</span>
        </button>
    );
}

function SearchBox({ value, onChange }: { value: string; onChange: (value: string) => void }) {
    const t = useT();
    const [text, setText] = useState(value);

    useEffect(() => setText(value), [value]);

    // Typing updates the list after a short pause, so the address does not change on every key.
    useEffect(() => {
        if (text === value) {
            return;
        }

        const timer = window.setTimeout(() => onChange(text), 250);

        return () => window.clearTimeout(timer);
    }, [text, value, onChange]);

    return (
        <label className="rounded-button flex h-11 min-w-0 flex-1 basis-56 items-center gap-2 border border-line bg-surface px-4 focus-within:border-ink/50">
            <Search className="size-4 shrink-0 text-muted" />
            <span className="sr-only">{t('Search products')}</span>
            <input
                type="search"
                value={text}
                onChange={(event) => setText(event.target.value)}
                placeholder={t('Search products')}
                className="h-full min-w-0 flex-1 bg-transparent text-base outline-none placeholder:text-muted sm:text-sm"
            />
        </label>
    );
}

function SortMenu({ value, onChange }: { value: SortKey; onChange: (value: SortKey) => void }) {
    const t = useT();
    const options: [SortKey, string][] = [
        ['popular', t('Popular')],
        ['new', t('Newest')],
        ['price-asc', t('Price: low to high')],
        ['price-desc', t('Price: high to low')],
    ];

    return (
        <label className="press rounded-button relative flex h-11 items-center gap-2 border border-line bg-surface pr-9 pl-4 text-sm font-medium focus-within:border-ink/50">
            <span className="sr-only">{t('Sort')}</span>
            <select value={value} onChange={(event) => onChange(event.target.value as SortKey)} className="absolute inset-0 cursor-pointer opacity-0">
                {options.map(([key, label]) => (
                    <option key={key} value={key}>
                        {label}
                    </option>
                ))}
            </select>
            {options.find(([key]) => key === value)?.[1]}
            <ChevronDown className="pointer-events-none absolute right-3 size-4 text-muted" />
        </label>
    );
}

function ActiveFilters({ filters, onFilters }: { filters: Filters; onFilters: (filters: Filters) => void }) {
    const t = useT();
    const chips: { key: string; label: string; remove: () => void }[] = [
        ...filters.sizes.map((size) => ({ key: `s-${size}`, label: size, remove: () => onFilters({ ...filters, sizes: filters.sizes.filter((item) => item !== size) }) })),
        ...filters.colors.map((color) => ({ key: `c-${color}`, label: color, remove: () => onFilters({ ...filters, colors: filters.colors.filter((item) => item !== color) }) })),
        ...(filters.min !== null || filters.max !== null
            ? [{ key: 'price', label: `${filters.min ?? 0} – ${filters.max ?? '∞'} ₾`, remove: () => onFilters({ ...filters, min: null, max: null }) }]
            : []),
        ...(filters.inStock ? [{ key: 'stock', label: t('In stock only'), remove: () => onFilters({ ...filters, inStock: false }) }] : []),
    ];

    if (chips.length === 0) {
        return null;
    }

    return (
        <div className="mt-4 flex flex-wrap gap-2">
            {chips.map((chip) => (
                <button key={chip.key} type="button" onClick={chip.remove} className="press focus-ring rounded-button flex h-9 items-center gap-1.5 bg-tint pr-2.5 pl-3.5 text-sm font-medium">
                    {chip.label}
                    <X className="size-3.5 text-muted" />
                </button>
            ))}
        </div>
    );
}

function FilterSheet({ open, onClose, catalog, filters, onFilters }: { open: boolean; onClose: () => void; catalog: Catalog; filters: Filters; onFilters: (filters: Filters) => void }) {
    const t = useT();
    const [draft, setDraft] = useState(filters);
    const { sizes, colors, maxPrice } = useMemo(() => facets(catalog.products, filters.category), [catalog.products, filters.category]);
    const count = useMemo(() => applyFilters(catalog.products, draft).length, [catalog.products, draft]);
    const [first, second] = catalog.shop.options;

    useEffect(() => {
        if (open) {
            setDraft(filters);
        }
        // Only when it opens: later changes are the buyer's own.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const toggle = (list: string[], value: string) => (list.includes(value) ? list.filter((item) => item !== value) : [...list, value]);
    const price = (value: string) => {
        const number = Number.parseFloat(value);

        return value.trim() === '' || !Number.isFinite(number) ? null : Math.max(0, number);
    };

    return (
        <Sheet
            open={open}
            onClose={onClose}
            title={t('Filters')}
            footer={
                <div className="flex gap-3">
                    <button type="button" onClick={() => setDraft({ ...EMPTY_FILTERS, category: filters.category, query: filters.query, sort: filters.sort })} className="press focus-ring rounded-button h-12 flex-1 border border-line text-sm font-semibold">
                        {t('Clear all')}
                    </button>
                    <button
                        type="button"
                        onClick={() => {
                            onFilters(draft);
                            onClose();
                        }}
                        className="press focus-ring rounded-button h-12 flex-[1.4] bg-accent text-sm font-semibold text-accent-ink tabular-nums"
                    >
                        {t('Show :count', { count })}
                    </button>
                </div>
            }
        >
            <div className="flex flex-col gap-8">
                {sizes.length > 0 && (
                    <fieldset className="flex flex-col gap-3">
                        <legend className="mb-3 font-semibold">{first}</legend>
                        <div className="flex flex-wrap gap-2">
                            {sizes.map((size) => (
                                <Chip key={size} selected={draft.sizes.includes(size)} onClick={() => setDraft({ ...draft, sizes: toggle(draft.sizes, size) })}>
                                    {size}
                                </Chip>
                            ))}
                        </div>
                    </fieldset>
                )}
                {colors.length > 0 && (
                    <fieldset className="flex flex-col gap-3">
                        <legend className="mb-3 font-semibold">{second}</legend>
                        <div className="flex flex-wrap gap-2">
                            {colors.map((color) => (
                                <Chip key={color} selected={draft.colors.includes(color)} onClick={() => setDraft({ ...draft, colors: toggle(draft.colors, color) })}>
                                    <ColorDot name={color} />
                                    {color}
                                </Chip>
                            ))}
                        </div>
                    </fieldset>
                )}
                <fieldset>
                    <legend className="mb-3 font-semibold">{t('Price')}, ₾</legend>
                    <div className="grid grid-cols-2 gap-3">
                        {(['min', 'max'] as const).map((key) => (
                            <label key={key} className="rounded-theme flex h-12 items-center gap-2 border border-line bg-bg px-4 focus-within:border-ink/50">
                                <span className="text-sm text-muted">{key === 'min' ? t('From') : t('To')}</span>
                                <input
                                    type="number"
                                    inputMode="decimal"
                                    min={0}
                                    value={draft[key] ?? ''}
                                    placeholder={key === 'min' ? '0' : String(maxPrice)}
                                    onChange={(event) => setDraft({ ...draft, [key]: price(event.target.value) })}
                                    className="h-full min-w-0 flex-1 bg-transparent text-base tabular-nums outline-none"
                                />
                            </label>
                        ))}
                    </div>
                </fieldset>
                <label className="flex min-h-12 cursor-pointer items-center justify-between gap-4">
                    <span className="font-semibold">{t('In stock only')}</span>
                    <input type="checkbox" checked={draft.inStock} onChange={(event) => setDraft({ ...draft, inStock: event.target.checked })} className="size-5 accent-accent" />
                </label>
            </div>
        </Sheet>
    );
}

export function ProductCard({ product, router, raised, eager = false }: { product: Product; router: Router; raised: boolean; eager?: boolean }) {
    const sizes = sortSizes(product.sizes);
    const sizeSummary = sizes.length > 3 ? `${sizes[0]}–${sizes[sizes.length - 1]}` : sizes.join(' · ');

    return (
        <Link router={router} to={`p/${product.slug}`} className={`card press focus-ring flex flex-col gap-3 ${raised ? 'rounded-theme bg-surface p-2 shadow-[0_1px_2px_rgb(0_0_0/0.04),0_8px_24px_-12px_rgb(0_0_0/0.12)]' : ''}`}>
            <div className={`photo relative overflow-hidden ${product.available ? '' : 'opacity-60 grayscale-[0.6]'}`}>
                <ProductPhoto product={product} eager={eager} />
                <span className="absolute top-2.5 left-2.5">
                    <Badges product={product} />
                </span>
            </div>
            <div className={`flex flex-col gap-1 ${raised ? 'px-1.5 pb-2' : ''}`}>
                <h3 className="text-[0.95rem] leading-snug text-pretty">{product.name}</h3>
                <Price product={product} />
                {(product.colors.length > 1 || sizeSummary) && (
                    <p className="flex items-center gap-2 text-xs text-muted">
                        {product.colors.length > 1 && (
                            <span className="flex gap-1">
                                {product.colors.slice(0, 4).map((color) => (
                                    <ColorDot key={color} name={color} className="size-2.5" />
                                ))}
                            </span>
                        )}
                        {sizeSummary}
                    </p>
                )}
            </div>
        </Link>
    );
}
