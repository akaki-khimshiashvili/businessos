import { ArrowRight, Search as SearchIcon, X } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { applyFilters, EMPTY_FILTERS, matchesQuery } from './filters';
import { useT } from './i18n';
import { Link, type Router } from './router';
import type { Catalog, Product } from './types';
import { FoldButton, Price, ProductPhoto, Sheet, preloadPhoto, useFold } from './ui';

/**
 * Search over everything, as you type (the whole catalog is already on the page, so results are instant).
 *
 * Before typing: the categories on one side, what sells most on the other, with photos. While typing: the matching
 * categories and the products found, with photos; Enter or "See all" opens the shop with the search applied.
 */
export function Search({ catalog, router }: { catalog: Catalog; router: Router }) {
    const t = useT();
    const open = router.overlay === 'search';
    const [query, setQuery] = useState('');
    const input = useRef<HTMLInputElement>(null);
    const trimmed = query.trim();

    useEffect(() => {
        if (open) {
            setQuery('');
        }
    }, [open]);

    const results = useMemo(() => (trimmed ? catalog.products.filter((product) => matchesQuery(product, trimmed)) : []), [catalog.products, trimmed]);
    const popular = useMemo(() => applyFilters(catalog.products, { ...EMPTY_FILTERS, inStock: true }).slice(0, 4), [catalog.products]);
    const shelves = useMemo(
        () => (trimmed ? catalog.categories.filter((category) => category.name.toLocaleLowerCase().includes(trimmed.toLocaleLowerCase())) : catalog.categories),
        [catalog.categories, trimmed],
    );
    const fold = useFold(shelves, 8);
    const seeAll = () => trimmed && router.nav.go(`shop?q=${encodeURIComponent(trimmed)}`);
    const shown = trimmed ? results.slice(0, 8) : popular;

    return (
        <Sheet open={open} onClose={() => router.nav.close()} title={t('Search')} placement="top" initialFocus={input} hideTitle>
            <div className="mx-auto flex max-w-6xl flex-col px-4 pt-[max(1rem,env(safe-area-inset-top))] pb-8 sm:px-8">
                <form
                    role="search"
                    onSubmit={(event) => {
                        event.preventDefault();
                        seeAll();
                    }}
                    className="flex items-center gap-3"
                >
                    <label className="flex h-14 rounded-button min-w-0 flex-1 items-center gap-3 bg-tint px-5 transition-shadow duration-150 focus-within:shadow-[0_0_0_2px_var(--accent)]">
                        <SearchIcon className="size-5 shrink-0 text-muted" aria-hidden="true" />
                        <span className="sr-only">{t('Search products')}</span>
                        <input
                            ref={input}
                            id="site-search"
                            type="search"
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            placeholder={t('Search products')}
                            enterKeyHint="search"
                            autoComplete="off"
                            className="h-full min-w-0 flex-1 bg-transparent text-lg outline-none placeholder:text-muted"
                        />
                        {query && (
                            <button type="button" onClick={() => {
                                    setQuery('');
                                    input.current?.focus();
                                }} className="press -mr-2 flex size-9 shrink-0 items-center justify-center rounded-full bg-ink/10 text-ink" aria-label={t('Clear search')}>
                                <X className="size-4" />
                            </button>
                        )}
                    </label>
                    <button type="button" onClick={() => router.nav.close()} className="press focus-ring rounded-button h-12 shrink-0 px-3 text-[0.95rem] font-semibold hover:bg-tint">
                        {t('Cancel')}
                    </button>
                </form>

                <div className="mt-7 grid gap-8 md:grid-cols-[13rem_minmax(0,1fr)] md:gap-12" aria-live="polite">
                    <div className="min-w-0">
                        <p className="mb-2 text-sm text-muted">{trimmed ? t('Categories') : t('Shop by category')}</p>
                        {shelves.length > 0 ? (
                            <ul className="flex flex-col">
                                {fold.shown.map((category) => (
                                    <li key={category.name}>
                                        <Link nav={router.nav} to={`shop?c=${encodeURIComponent(category.name)}`} className="focus-ring group block rounded py-1.5 text-[1.02rem] leading-snug font-medium">
                                            <span className="group-hover:underline [overflow-wrap:break-word]">{category.name}</span>
                                            <span className="ml-1.5 text-xs font-normal whitespace-nowrap text-muted tabular-nums">{category.count}</span>
                                        </Link>
                                    </li>
                                ))}
                                {fold.folds && (
                                    <li>
                                        <FoldButton open={fold.open} onClick={fold.toggle} label={t('See all :count', { count: shelves.length })} />
                                    </li>
                                )}
                            </ul>
                        ) : (
                            <button type="button" onClick={seeAll} className="focus-ring rounded py-1.5 text-left text-[1.02rem] font-medium hover:underline">
                                {t('All results for “:query”', { query: trimmed })}
                            </button>
                        )}
                    </div>

                    <div className="min-w-0">
                        <div className="mb-3 flex items-baseline justify-between gap-4">
                            <p className="text-sm text-muted">
                                {trimmed ? t(':count items', { count: results.length }) : t('Popular right now')}
                            </p>
                            {trimmed && results.length > shown.length && (
                                <button type="button" onClick={seeAll} className="press focus-ring flex items-center gap-1 rounded text-sm font-semibold hover:underline">
                                    {t('See all :count', { count: results.length })}
                                    <ArrowRight className="size-4" />
                                </button>
                            )}
                        </div>

                        {trimmed && results.length === 0 ? (
                            <div className="rounded-theme bg-tint px-6 py-10 text-center">
                                <p className="font-semibold">{t('Nothing found for “:query”.', { query: trimmed })}</p>
                                <p className="mt-1 text-sm text-pretty text-muted">{t('Check the spelling, or try a shorter word.')}</p>
                            </div>
                        ) : (
                            <ul className="grid grid-cols-2 gap-x-3 gap-y-5 sm:grid-cols-4 sm:gap-x-4">
                                {shown.map((product) => (
                                    <li key={product.id} className="min-w-0">
                                        <Result product={product} router={router} />
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </div>
            </div>
        </Sheet>
    );
}

function Result({ product, router }: { product: Product; router: Router }) {
    return (
        <Link nav={router.nav} to={`p/${product.slug}`} onIntent={() => preloadPhoto(product)} className="card focus-ring group flex flex-col gap-2 rounded-theme">
            <span className={`photo block overflow-hidden bg-tint ${product.available ? '' : 'sold-out'}`}>
                <ProductPhoto product={product} sizes="(min-width: 640px) 200px, 45vw" />
            </span>
            <span className="flex min-w-0 flex-col gap-0.5">
                <span className="wrap-any line-clamp-2 text-sm leading-snug group-hover:underline">{product.name}</span>
                <Price product={product} />
            </span>
        </Link>
    );
}
