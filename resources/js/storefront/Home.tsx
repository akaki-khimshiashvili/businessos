import { ArrowRight } from 'lucide-react';
import { useMemo } from 'react';
import { applyFilters, EMPTY_FILTERS } from './filters';
import { useT } from './i18n';
import { Link, type Router } from './router';
import { useTemplate } from './themes';
import type { Catalog } from './types';
import { ProductGrid, SectionHeader } from './ui';

/** Up to this many products, the home page simply shows them all; above it, it shows a few of each kind. */
const SMALL_CATALOG = 12;

export function Home({ catalog, router }: { catalog: Catalog; router: Router }) {
    const t = useT();
    const { nav } = router;
    const template = useTemplate();
    const perRow = template.columns;
    const products = catalog.products;

    const sections = useMemo(() => {
        const sorted = (sort: typeof EMPTY_FILTERS.sort, extra: Partial<typeof EMPTY_FILTERS> = {}) => applyFilters(products, { ...EMPTY_FILTERS, sort, ...extra });

        return {
            sale: sorted('popular', { sale: true, inStock: true }),
            popular: products.some((product) => product.rank !== null) ? sorted('popular', { inStock: true }) : [],
            newest: sorted('new'),
            all: sorted('popular'),
        };
    }, [products]);

    const small = products.length <= SMALL_CATALOG;

    return (
        <>
            <Hero catalog={catalog} router={router} saleCount={sections.sale.length} />

            {small ? (
                <section className="mx-auto max-w-7xl px-4 pt-16 sm:px-6 sm:pt-20 lg:px-8">
                    <SectionHeader title={t('All products')} nav={nav} to="shop" linkLabel={t('Sort and filter')} />
                    <ProductGrid products={sections.all} nav={nav} historyKey={router.key} list="home-all" />
                </section>
            ) : (
                <>
                    {sections.sale.length > 0 && (
                        <section className="mx-auto max-w-7xl px-4 pt-16 sm:px-6 sm:pt-20 lg:px-8">
                            <SectionHeader title={t('On sale')} nav={nav} to="shop?sale=1" linkLabel={t('See all :count', { count: sections.sale.length })} />
                            <ProductGrid products={sections.sale} nav={nav} historyKey={router.key} list="home-sale" limit={perRow} />
                        </section>
                    )}
                    {sections.popular.length > 0 && (
                        <section className="mx-auto max-w-7xl px-4 pt-16 sm:px-6 sm:pt-20 lg:px-8">
                            <SectionHeader title={t('Bestsellers')} nav={nav} to="shop" linkLabel={t('See all')} />
                            <ProductGrid products={sections.popular} nav={nav} historyKey={router.key} list="home-popular" limit={perRow * 2} />
                        </section>
                    )}
                    <section className="mx-auto max-w-7xl px-4 pt-16 sm:px-6 sm:pt-20 lg:px-8">
                        <SectionHeader title={t('New in')} nav={nav} to="shop?sort=new" linkLabel={t('See all')} />
                        <ProductGrid products={sections.newest} nav={nav} historyKey={router.key} list="home-new" limit={perRow * 2} />
                    </section>
                    <div className="mx-auto flex max-w-7xl justify-center px-4 pt-14 sm:px-6 lg:px-8">
                        <Link nav={nav} to="shop" className="press focus-ring rounded-button flex h-14 max-w-full items-center gap-2 bg-accent px-7 text-[0.95rem] font-semibold text-accent-ink">
                            <span className="truncate">{t('See all :count products', { count: products.length })}</span>
                            <ArrowRight className="size-4 shrink-0" />
                        </Link>
                    </div>
                </>
            )}

            {catalog.shop.about && (
                <section className="mx-auto max-w-7xl px-4 pt-20 sm:px-6 lg:px-8" aria-labelledby="about-title">
                    <div className="rounded-theme grid gap-4 border border-line bg-surface px-6 py-10 sm:px-10 md:grid-cols-[1fr_2fr] md:gap-10">
                        <h2 id="about-title" className="display text-[clamp(1.5rem,3.5vw,2.25rem)]">
                            {t('About us')}
                        </h2>
                        <p className="max-w-2xl text-[1.05rem] leading-relaxed text-pretty whitespace-pre-line text-muted wrap-any">{catalog.shop.about}</p>
                    </div>
                </section>
            )}
        </>
    );
}

function Hero({ catalog, router, saleCount }: { catalog: Catalog; router: Router; saleCount: number }) {
    const t = useT();
    const { shop } = catalog;
    const template = useTemplate();

    const actions = (inverted: boolean) => (
        <div className="flex flex-wrap gap-3">
            <Link
                nav={router.nav}
                to="shop"
                className={`press focus-ring rounded-button flex h-12 items-center gap-2 px-6 text-[0.95rem] font-semibold ${inverted ? 'bg-accent-ink text-accent' : 'bg-accent text-accent-ink'}`}
            >
                {t('Shop now')}
                <ArrowRight className="size-4" />
            </Link>
            {saleCount > 0 && (
                <Link
                    nav={router.nav}
                    to="shop?sale=1"
                    className={`press focus-ring rounded-button flex h-12 items-center px-6 text-[0.95rem] font-semibold ${inverted ? 'border border-accent-ink/40 text-accent-ink' : 'border border-line bg-surface text-ink hover:border-ink/40'}`}
                >
                    {t('On sale')}
                </Link>
            )}
        </div>
    );

    if (template.hero === 'banner') {
        return (
            <section className="mx-auto max-w-7xl px-4 pt-5 sm:px-6 lg:px-8">
                <div className="rounded-theme flex flex-col gap-5 bg-accent px-6 py-12 text-accent-ink sm:px-10 sm:py-16">
                    <h1 className="display wrap-any text-[clamp(2.4rem,8vw,5.5rem)] leading-[0.95]">{shop.name}</h1>
                    {shop.tagline && <p className="max-w-2xl text-lg text-pretty opacity-90 sm:text-xl">{shop.tagline}</p>}
                    <div className="mt-2">{actions(true)}</div>
                </div>
            </section>
        );
    }

    if (template.hero === 'centered') {
        return (
            <section className="mx-auto flex max-w-3xl flex-col items-center gap-5 px-6 pt-16 pb-4 text-center sm:pt-24">
                <span className="h-px w-12 bg-accent" aria-hidden="true" />
                <h1 className="display wrap-any max-w-full text-[clamp(2.4rem,7vw,4.75rem)]">{shop.name}</h1>
                {shop.tagline && <p className="text-lg text-pretty text-muted sm:text-xl">{shop.tagline}</p>}
                <div className="mt-3">{actions(false)}</div>
            </section>
        );
    }

    return (
        <section className="mx-auto max-w-7xl px-4 pt-12 pb-4 sm:px-6 sm:pt-20 lg:px-8">
            <h1 className="display wrap-any max-w-5xl text-[clamp(2.75rem,10vw,7.5rem)] leading-[0.95]">{shop.name}</h1>
            <div className="mt-6 flex flex-col gap-6 sm:flex-row sm:items-end sm:justify-between sm:gap-8">
                {shop.tagline ? <p className="max-w-xl text-lg text-pretty text-muted sm:text-xl">{shop.tagline}</p> : <span />}
                <div className="shrink-0">{actions(false)}</div>
            </div>
        </section>
    );
}
