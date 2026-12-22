import { Check, Search, SlidersHorizontal, X } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { CategoryRow } from './Categories';
import { activeFilterCount, applyFilters, EMPTY_FILTERS, facets, isFiltered, type Filters, type SortKey } from './filters';
import { storeCurrencySymbol, useT } from './i18n';
import { jumpTo } from './motion';
import type { Router } from './router';
import type { Catalog } from './types';
import { Breadcrumbs, ColorDot, Dropdown, EmptyState, FoldButton, ProductGrid, Sheet, useFold } from './ui';

/** How much of each long list the Filters panel shows before "all". */
const CATEGORIES_SHOWN = 7;
const SIZES_SHOWN = 16;
const COLORS_SHOWN = 10;

interface Props {
    catalog: Catalog;
    filters: Filters;
    onFilters: (filters: Filters) => void;
    router: Router;
}

/**
 * The shop: every product, narrowed by category, search, sizes, colors and price, in the chosen order. All of it lives
 * in the address (?c=…&size=…), so a filtered list can be shared and Back returns to it.
 *
 * The page itself holds the categories in one sideways row, then search, Filters and Sort in a slim bar that stays under
 * the header while scrolling. Every
 * filter (categories, sizes, colors, price, sale, stock) is in the Filters panel, so the products start high up.
 */
export function Listing({ catalog, filters, onFilters: change, router }: Props) {
    const t = useT();
    const results = useRef<HTMLElement>(null);

    // A new set of filters makes a new list: when the buyer was further down, they land at its start, not in empty space.
    const onFilters = (next: Filters) => {
        change(next);
        requestAnimationFrame(() => {
            const top = (results.current?.getBoundingClientRect().top ?? 0) + window.scrollY - 140;

            if (results.current && window.scrollY > top) {
                jumpTo(top);
            }
        });
    };
    // A category that disappeared (all its items sold out or hidden) falls back to everything.
    const category = filters.category && catalog.categories.some((item) => item.name === filters.category) ? filters.category : null;
    const current = useMemo(() => ({ ...filters, category }), [filters, category]);
    const products = useMemo(() => applyFilters(catalog.products, current), [catalog.products, current]);
    const update = (patch: Partial<Filters>) => onFilters({ ...current, ...patch });
    const filterCount = activeFilterCount(current) + (category ? 1 : 0);
    const query = current.query.trim();
    const title = category ?? (query ? t('Results for “:query”', { query }) : current.sale ? t('On sale') : t('All products'));
    const clearAll = () => onFilters({ ...EMPTY_FILTERS, sort: current.sort });

    return (
        <>
            <header className="mx-auto max-w-7xl px-4 pt-6 sm:px-6 lg:px-8">
                <Breadcrumbs nav={router.nav} items={[{ label: t('Home'), to: '' }, { label: category ?? t('Shop') }]} />
                <div className="mt-4 flex items-baseline justify-between gap-4 sm:gap-6">
                    <h1 className="display wrap-any min-w-0 text-[clamp(1.9rem,5vw,3.25rem)]">{title}</h1>
                    <p className="shrink-0 text-sm text-muted tabular-nums" aria-live="polite">
                        {t(':count items', { count: products.length })}
                    </p>
                </div>
                <div className="mt-5">
                    {/* Sizes and colors belong to a category: another one starts without them. */}
                    <CategoryRow catalog={catalog} nav={router.nav} current={category} onPick={(name) => update({ category: name, sizes: [], colors: [] })} />
                </div>
            </header>

            {/* Search, Filters and Sort, always within reach. */}
            <div className="filter-bar sticky top-16 z-30 mt-3 bg-bg/90 backdrop-blur-xl">
                <div className="mx-auto flex max-w-7xl gap-2 px-4 py-2.5 sm:gap-3 sm:px-6 lg:px-8">
                    <div className="hidden min-w-0 flex-1 sm:flex">
                        <SearchBox value={current.query} onChange={(value) => update({ query: value })} />
                    </div>
                    <button
                        type="button"
                        onClick={() => router.nav.open('filters')}
                        className="press focus-ring rounded-button flex h-11 min-w-0 flex-1 items-center justify-center gap-2 border border-line bg-surface px-4 text-sm font-semibold hover:border-ink/40 sm:flex-none sm:px-5"
                    >
                        <SlidersHorizontal className="size-4 shrink-0" />
                        <span className="truncate">{t('Filters')}</span>
                        {filterCount > 0 && <span className="flex size-5 shrink-0 items-center justify-center rounded-full bg-accent text-xs font-semibold text-accent-ink tabular-nums">{filterCount}</span>}
                    </button>
                    <SortMenu value={current.sort} onChange={(sort) => update({ sort })} className="flex-1 sm:flex-none" />
                </div>
            </div>

            <section ref={results} className="mx-auto max-w-7xl scroll-mt-36 px-4 pt-3 sm:px-6 lg:px-8">
                <div className="sm:hidden">
                    <SearchBox value={current.query} onChange={(value) => update({ query: value })} />
                </div>

                <ActiveFilters filters={current} onFilters={onFilters} onClear={clearAll} withCategory={catalog.categories.length < 2} />

                <div className="mt-6">
                    {products.length === 0 ? (
                        <EmptyState
                            title={t('Nothing matches these filters.')}
                            text={t('Try fewer filters, or another word.')}
                            action={
                                <button type="button" onClick={clearAll} className="press focus-ring rounded-button h-12 border border-line bg-surface px-6 text-sm font-semibold">
                                    {t('Clear all')}
                                </button>
                            }
                        />
                    ) : (
                        <ProductGrid
                            // A new set of filters starts a new list (drawn from the top).
                            key={router.search}
                            products={products}
                            nav={router.nav}
                            historyKey={router.key}
                            list={`shop${router.search}`}
                        />
                    )}
                </div>

                {isFiltered(current) && products.length > 0 && (
                    <div className="mt-12 flex justify-center">
                        <button type="button" onClick={clearAll} className="press focus-ring rounded-button h-11 px-5 text-sm font-semibold text-muted hover:text-ink">
                            {t('Show all products')}
                        </button>
                    </div>
                )}
            </section>

            <FilterSheet open={router.overlay === 'filters'} onClose={router.nav.close} catalog={catalog} filters={current} onFilters={onFilters} />
        </>
    );
}

/**
 * Every filter in one column: category, sizes, colors, price, sale and stock. Controlled: the panel keeps the choices as
 * a draft until "Show".
 */
function FilterPanel({ catalog, value, onChange }: { catalog: Catalog; value: Filters; onChange: (filters: Filters) => void }) {
    const t = useT();
    const { sizes, colors, maxPrice } = useMemo(() => facets(catalog.products, value.category), [catalog.products, value.category]);
    const [first, second] = catalog.shop.options;
    const hasSale = catalog.products.some((product) => product.regularPrice !== null);
    const categories = useFold(
        [{ name: null as string | null, label: t('All products'), count: catalog.products.length }, ...catalog.categories.map((item) => ({ name: item.name as string | null, label: item.name, count: item.count }))],
        CATEGORIES_SHOWN,
        (item) => item.name === value.category,
    );
    const sizeFold = useFold(sizes, SIZES_SHOWN, (size) => value.sizes.includes(size));
    const colorFold = useFold(colors, COLORS_SHOWN, (color) => value.colors.includes(color));
    const toggle = (list: string[], item: string) => (list.includes(item) ? list.filter((entry) => entry !== item) : [...list, item]);

    return (
        <div className="flex flex-col divide-y divide-line">
            {catalog.categories.length > 0 && (
                <Group title={t('Category')}>
                    <ul className="-mx-2 flex flex-col">
                        {categories.shown.map((item) => {
                            const selected = value.category === item.name;

                            return (
                                <li key={item.name ?? '*'}>
                                    <button
                                        type="button"
                                        // Sizes and colors belong to a category: a new one starts without them.
                                        onClick={() => onChange({ ...value, category: item.name, sizes: [], colors: [] })}
                                        aria-pressed={selected}
                                        className={`press focus-ring flex min-h-10 w-full items-center gap-3 rounded-lg px-2 py-1.5 text-left text-[0.95rem] ${selected ? 'font-semibold text-ink' : 'text-muted hover:bg-tint hover:text-ink'}`}
                                    >
                                        <span className={`flex size-4 shrink-0 items-center justify-center rounded-full border ${selected ? 'border-accent bg-accent text-accent-ink' : 'border-line'}`} aria-hidden="true">
                                            {selected && <Check className="size-2.5" strokeWidth={4} />}
                                        </span>
                                        <span className="wrap-any min-w-0 flex-1">{item.label}</span>
                                        <span className="shrink-0 text-xs text-muted tabular-nums">{item.count}</span>
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                    {categories.folds && <FoldButton open={categories.open} onClick={categories.toggle} label={t('All categories (:count)', { count: catalog.categories.length })} />}
                </Group>
            )}

            {sizes.length > 0 && (
                <Group title={first}>
                    <div className="flex flex-wrap gap-1.5">
                        {sizeFold.shown.map((size) => {
                            const selected = value.sizes.includes(size);

                            return (
                                <button
                                    key={size}
                                    type="button"
                                    aria-pressed={selected}
                                    onClick={() => onChange({ ...value, sizes: toggle(value.sizes, size) })}
                                    className={`press focus-ring rounded-button flex h-10 max-w-full min-w-10 items-center justify-center border px-3 text-sm font-medium ${
                                        selected ? 'border-accent bg-accent text-accent-ink' : 'border-line bg-surface hover:border-ink/40'
                                    }`}
                                >
                                    <span className="truncate">{size}</span>
                                </button>
                            );
                        })}
                    </div>
                    {sizeFold.folds && <FoldButton open={sizeFold.open} onClick={sizeFold.toggle} label={t('See all :count', { count: sizes.length })} className="mt-1" />}
                </Group>
            )}

            {colors.length > 0 && (
                <Group title={second}>
                    <ul className="-mx-2 grid grid-cols-2 gap-x-1">
                        {colorFold.shown.map((color) => {
                            const selected = value.colors.includes(color);

                            return (
                                <li key={color} className="min-w-0">
                                    <button
                                        type="button"
                                        aria-pressed={selected}
                                        onClick={() => onChange({ ...value, colors: toggle(value.colors, color) })}
                                        className={`press focus-ring flex min-h-10 w-full items-center gap-2.5 rounded-lg px-2 py-1.5 text-left text-[0.95rem] ${selected ? 'font-semibold text-ink' : 'text-muted hover:bg-tint hover:text-ink'}`}
                                    >
                                        <span className={`flex size-4 shrink-0 items-center justify-center rounded border ${selected ? 'border-accent bg-accent text-accent-ink' : 'border-line'}`} aria-hidden="true">
                                            {selected && <Check className="size-3" strokeWidth={3.5} />}
                                        </span>
                                        <ColorDot name={color} className="size-3.5" />
                                        <span className="truncate">{color}</span>
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                    {colorFold.folds && <FoldButton open={colorFold.open} onClick={colorFold.toggle} label={t('See all :count', { count: colors.length })} />}
                </Group>
            )}

            <Group title={`${t('Price')}, ${storeCurrencySymbol()}`}>
                <PriceRange min={value.min} max={value.max} placeholderMax={maxPrice} onChange={(min, max) => onChange({ ...value, min, max })} />
            </Group>

            <div className="flex flex-col py-3">
                {hasSale && <Switch label={t('On sale')} checked={value.sale} onChange={(sale) => onChange({ ...value, sale })} />}
                <Switch label={t('In stock only')} checked={value.inStock} onChange={(inStock) => onChange({ ...value, inStock })} />
            </div>
        </div>
    );
}

function Group({ title, children }: { title: string; children: ReactNode }) {
    return (
        <fieldset className="py-5 first:pt-0">
            <legend className="float-left mb-3 w-full text-sm font-semibold">{title}</legend>
            <div className="clear-left">{children}</div>
        </fieldset>
    );
}

function Switch({ label, checked, onChange }: { label: string; checked: boolean; onChange: (checked: boolean) => void }) {
    return (
        <label className="flex min-h-12 cursor-pointer items-center justify-between gap-4 text-[0.95rem] font-medium">
            <span>{label}</span>
            <input type="checkbox" role="switch" checked={checked} onChange={(event) => onChange(event.target.checked)} className="switch shrink-0" />
        </label>
    );
}

/** From–to in the shop's currency. Typed numbers are taken when the field is left or Enter is pressed, not on every key. */
function PriceRange({ min, max, placeholderMax, onChange }: { min: number | null; max: number | null; placeholderMax: number; onChange: (min: number | null, max: number | null) => void }) {
    const t = useT();
    const [text, setText] = useState({ min: min?.toString() ?? '', max: max?.toString() ?? '' });

    useEffect(() => setText({ min: min?.toString() ?? '', max: max?.toString() ?? '' }), [min, max]);

    const parse = (value: string) => {
        const number = Number.parseFloat(value.replace(',', '.'));

        return value.trim() === '' || !Number.isFinite(number) ? null : Math.max(0, number);
    };
    const commit = () => {
        const next = [parse(text.min), parse(text.max)] as const;

        if (next[0] !== min || next[1] !== max) {
            onChange(next[0], next[1]);
        }
    };

    return (
        <div className="grid grid-cols-2 gap-2">
            {(['min', 'max'] as const).map((key) => (
                <label key={key} className="rounded-button flex h-11 min-w-0 items-center gap-2 border border-line bg-surface px-3 focus-within:border-ink/50">
                    <span className="shrink-0 text-xs text-muted">{key === 'min' ? t('From') : t('To')}</span>
                    <input
                        type="text"
                        inputMode="decimal"
                        value={text[key]}
                        placeholder={key === 'min' ? '0' : String(placeholderMax)}
                        onChange={(event) => setText({ ...text, [key]: event.target.value.replace(/[^\d.,]/g, '') })}
                        onBlur={commit}
                        onKeyDown={(event) => event.key === 'Enter' && commit()}
                        className="h-full w-full min-w-0 flex-1 bg-transparent text-base tabular-nums outline-none placeholder:text-muted/70"
                    />
                </label>
            ))}
        </div>
    );
}

function SearchBox({ value, onChange }: { value: string; onChange: (value: string) => void }) {
    const t = useT();
    const [text, setText] = useState(value);

    useEffect(() => setText(value), [value]);

    // The list follows after a short pause, so the address does not change on every key.
    useEffect(() => {
        if (text === value) {
            return;
        }

        const timer = window.setTimeout(() => onChange(text), 220);

        return () => window.clearTimeout(timer);
    }, [text, value, onChange]);

    return (
        <label className="rounded-button flex h-11 min-w-0 flex-1 items-center gap-2 border border-line bg-surface px-4 focus-within:border-ink/50">
            <Search className="size-4 shrink-0 text-muted" />
            <span className="sr-only">{t('Search products')}</span>
            <input
                type="search"
                value={text}
                onChange={(event) => setText(event.target.value)}
                onKeyDown={(event) => event.key === 'Enter' && onChange(text)}
                placeholder={t('Search products')}
                enterKeyHint="search"
                className="h-full min-w-0 flex-1 bg-transparent text-base outline-none placeholder:text-muted sm:text-sm"
            />
            {text && (
                <button type="button" onClick={() => onChange('')} className="press -mr-2 flex size-8 shrink-0 items-center justify-center rounded-full text-muted hover:text-ink" aria-label={t('Clear search')}>
                    <X className="size-4" />
                </button>
            )}
        </label>
    );
}

function SortMenu({ value, onChange, className = '' }: { value: SortKey; onChange: (value: SortKey) => void; className?: string }) {
    const t = useT();

    return (
        <Dropdown
            value={value}
            onChange={onChange}
            label={t('Sort')}
            className={`sm:min-w-52 ${className}`}
            options={[
                { value: 'popular', label: t('Popular') },
                { value: 'new', label: t('Newest') },
                { value: 'price-asc', label: t('Price: low to high') },
                { value: 'price-desc', label: t('Price: high to low') },
            ]}
        />
    );
}

function ActiveFilters({ filters, onFilters, onClear, withCategory }: { filters: Filters; onFilters: (filters: Filters) => void; onClear: () => void; /** The row of categories above already marks the current one. */ withCategory: boolean }) {
    const t = useT();
    const chips: { key: string; label: string; remove: () => void }[] = [
        ...(withCategory && filters.category ? [{ key: 'category', label: filters.category, remove: () => onFilters({ ...filters, category: null, sizes: [], colors: [] }) }] : []),
        ...(filters.sale ? [{ key: 'sale', label: t('On sale'), remove: () => onFilters({ ...filters, sale: false }) }] : []),
        ...filters.sizes.map((size) => ({ key: `s-${size}`, label: size, remove: () => onFilters({ ...filters, sizes: filters.sizes.filter((item) => item !== size) }) })),
        ...filters.colors.map((color) => ({ key: `c-${color}`, label: color, remove: () => onFilters({ ...filters, colors: filters.colors.filter((item) => item !== color) }) })),
        ...(filters.min !== null || filters.max !== null
            ? [{ key: 'price', label: `${filters.min ?? 0} – ${filters.max ?? '∞'} ${storeCurrencySymbol()}`, remove: () => onFilters({ ...filters, min: null, max: null }) }]
            : []),
        ...(filters.inStock ? [{ key: 'stock', label: t('In stock only'), remove: () => onFilters({ ...filters, inStock: false }) }] : []),
    ];

    if (chips.length === 0) {
        return null;
    }

    return (
        <div className="mt-3 flex flex-wrap gap-2">
            {chips.map((chip) => (
                <button
                    key={chip.key}
                    type="button"
                    onClick={chip.remove}
                    className="press focus-ring rounded-button flex h-9 max-w-full items-center gap-1.5 bg-tint pr-2.5 pl-3.5 text-sm font-medium"
                    aria-label={`${chip.label}: ${t('Remove')}`}
                >
                    <span className="truncate">{chip.label}</span>
                    <X className="size-3.5 shrink-0 text-muted" />
                </button>
            ))}
            {chips.length > 1 && (
                <button type="button" onClick={onClear} className="press focus-ring h-9 px-2 text-sm font-semibold text-muted underline-offset-4 hover:text-ink hover:underline">
                    {t('Clear all')}
                </button>
            )}
        </div>
    );
}

/** The filters panel (a side panel on wider screens, a bottom sheet on phones), applied together with "Show". */
function FilterSheet({ open, onClose, catalog, filters, onFilters }: { open: boolean; onClose: (then?: () => void) => void; catalog: Catalog; filters: Filters; onFilters: (filters: Filters) => void }) {
    const t = useT();
    const [draft, setDraft] = useState(filters);
    const count = useMemo(() => applyFilters(catalog.products, draft).length, [catalog.products, draft]);

    useEffect(() => {
        if (open) {
            setDraft(filters);
        }
        // Only when it opens: later changes are the buyer's own.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    return (
        <Sheet
            open={open}
            onClose={() => onClose()}
            title={t('Filters')}
            footer={
                <div className="flex gap-3">
                    <button
                        type="button"
                        onClick={() => setDraft({ ...EMPTY_FILTERS, query: filters.query, sort: filters.sort })}
                        className="press focus-ring rounded-button h-12 flex-1 border border-line text-sm font-semibold"
                    >
                        {t('Clear all')}
                    </button>
                    <button
                        type="button"
                        // Closed first: the filters then change the page's own history entry, not the panel's.
                        onClick={() => onClose(() => onFilters(draft))}
                        disabled={count === 0}
                        className="press focus-ring rounded-button h-12 flex-[1.4] bg-accent text-sm font-semibold text-accent-ink tabular-nums disabled:opacity-50"
                    >
                        {count === 0 ? t('Nothing matches') : t('Show :count', { count })}
                    </button>
                </div>
            }
        >
            <div className="px-5 py-5">
                <FilterPanel catalog={catalog} value={draft} onChange={setDraft} />
            </div>
        </Sheet>
    );
}
