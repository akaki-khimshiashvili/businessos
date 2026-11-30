import { ArrowRight, ArrowUpRight } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type CSSProperties, type ReactNode } from 'react';
import { applyFilters, EMPTY_FILTERS } from './filters';
import { money, useT } from './i18n';
import { EASE, finePointer, gsap, parallax, pointerDrift, prefersReducedMotion, revealOnScroll, useMotion } from './motion';
import { Link, type Nav, type Router } from './router';
import { useTemplate, type HeroStyle } from './themes';
import type { Catalog, Product } from './types';
import { Price, ProductGrid, ProductPhoto } from './ui';

/** Up to this many products, the home page simply shows them all; above it, it shows a few of each kind. */
const SMALL_CATALOG = 12;

/** How many photos each staged hero needs; with fewer, it gives way to a typographic one. */
const HERO_PHOTOS: Partial<Record<HeroStyle, { needs: number; uses: number; fallback: HeroStyle }>> = {
    editorial: { needs: 1, uses: 2, fallback: 'statement' },
    kinetic: { needs: 1, uses: 3, fallback: 'banner' },
    spotlight: { needs: 1, uses: 3, fallback: 'centered' },
    mosaic: { needs: 3, uses: 3, fallback: 'statement' },
    showcase: { needs: 1, uses: 4, fallback: 'statement' },
};

/** The hero intro plays once per page load (and again when the owner switches the hero in the preview). */
let introPlayedFor: string | null = null;

/**
 * The home page. Its imagery is the shop's own product photos, staged differently for each kind of shop (the template
 * decides the hero, the category style and the ribbon); everything links through to the products it shows.
 */
export function Home({ catalog, router }: { catalog: Catalog; router: Router }) {
    const t = useT();
    const { nav } = router;
    const template = useTemplate();
    const perRow = template.columns;
    const products = catalog.products;
    const root = useRef<HTMLDivElement>(null);

    const sections = useMemo(() => {
        const sorted = (sort: typeof EMPTY_FILTERS.sort, extra: Partial<typeof EMPTY_FILTERS> = {}) => applyFilters(products, { ...EMPTY_FILTERS, sort, ...extra });

        return {
            sale: sorted('popular', { sale: true, inStock: true }),
            popular: products.some((product) => product.rank !== null) ? sorted('popular', { inStock: true }) : [],
            newest: sorted('new'),
            all: sorted('popular'),
        };
    }, [products]);

    const photos = useMemo(() => withPhotos(products), [products]);
    const plan = HERO_PHOTOS[template.hero];
    const hero: HeroStyle = plan && photos.length < plan.needs ? plan.fallback : template.hero;
    const heroPhotos = photos.slice(0, plan?.uses ?? 0);
    const used = new Set(heroPhotos.map((product) => product.id));
    const justIn = sections.newest.find((product) => product.image && product.available && !used.has(product.id)) ?? null;
    const small = products.length <= SMALL_CATALOG;

    useMotion(
        root,
        (element) => {
            if (introPlayedFor !== hero) {
                introPlayedFor = hero;
                intro(element);
            }

            parallax(element);
            const stopDrift = pointerDrift(element.querySelector('[data-hero]') ?? element);
            const stopReveal = revealOnScroll(element);

            return () => {
                stopDrift();
                stopReveal();
            };
        },
        [hero, template.categories, template.ribbon, small, router.key],
    );

    const heroProps = { catalog, nav, photos: heroPhotos, saleCount: sections.sale.length };

    return (
        <div ref={root}>
            {hero === 'editorial' ? (
                <EditorialHero {...heroProps} />
            ) : hero === 'kinetic' ? (
                <KineticHero {...heroProps} />
            ) : hero === 'spotlight' ? (
                <SpotlightHero {...heroProps} />
            ) : hero === 'mosaic' ? (
                <MosaicHero {...heroProps} />
            ) : hero === 'showcase' ? (
                <ShowcaseHero {...heroProps} />
            ) : (
                <TypeHero {...heroProps} style={hero} />
            )}

            {template.ribbon && catalog.categories.length >= 2 && <Ribbon items={catalog.categories.map((category) => category.name)} />}

            {catalog.categories.length >= 2 && (template.categories === 'index' ? <CategoryIndex catalog={catalog} nav={nav} /> : <CategoryTiles catalog={catalog} nav={nav} />)}

            {small ? (
                <Section>
                    <Heading title={t('All products')} nav={nav} to="shop" linkLabel={t('Sort and filter')} />
                    <div data-reveal-items="ul">
                        <ProductGrid products={sections.all} nav={nav} historyKey={router.key} list="home-all" />
                    </div>
                </Section>
            ) : (
                <>
                    {sections.sale.length > 0 && (
                        <Section>
                            <Heading eyebrow={t('Sale')} title={t('On sale')} nav={nav} to="shop?sale=1" linkLabel={t('See all :count', { count: sections.sale.length })} />
                            <div data-reveal-items="ul">
                                <ProductGrid products={sections.sale} nav={nav} historyKey={router.key} list="home-sale" limit={perRow} />
                            </div>
                        </Section>
                    )}
                    {sections.popular.length > 0 && (
                        <Section>
                            <Heading title={t('Bestsellers')} nav={nav} to="shop" linkLabel={t('See all')} />
                            <div data-reveal-items="ul">
                                <ProductGrid products={sections.popular} nav={nav} historyKey={router.key} list="home-popular" limit={perRow * 2} />
                            </div>
                        </Section>
                    )}
                    {justIn && <JustIn product={justIn} nav={nav} />}
                    <Section>
                        <Heading title={t('New in')} nav={nav} to="shop?sort=new" linkLabel={t('See all')} />
                        <div data-reveal-items="ul">
                            <ProductGrid products={sections.newest} nav={nav} historyKey={router.key} list="home-new" limit={perRow * 2} />
                        </div>
                    </Section>
                    <div className="mx-auto flex max-w-7xl justify-center px-4 pt-16 sm:px-6 lg:px-8" data-reveal>
                        <Link nav={nav} to="shop" className="press focus-ring rounded-button flex h-14 max-w-full items-center gap-2 bg-accent px-7 text-[0.95rem] font-semibold text-accent-ink">
                            <span className="truncate">{t('See all :count products', { count: products.length })}</span>
                            <ArrowRight className="size-4 shrink-0" />
                        </Link>
                    </div>
                </>
            )}

            {catalog.shop.about && <About text={catalog.shop.about} />}
        </div>
    );
}

/* Motion ------------------------------------------------------------------------------------------------------- */

/** The hero's entrance: title words rise, photos unveil from below, the rest follows. Everything is usable at once. */
function intro(root: HTMLElement): void {
    const hero = root.querySelector('[data-hero]');

    if (!hero) {
        return;
    }

    const timeline = gsap.timeline({ defaults: { ease: EASE } });
    timeline.from(hero.querySelectorAll('h1 .split-word > span'), { yPercent: 110, duration: 1.15, stagger: 0.07 }, 0);
    timeline.from(hero.querySelectorAll('[data-hero-fade]'), { opacity: 0, y: 18, duration: 0.9, stagger: 0.08 }, 0.15);
    timeline.from(hero.querySelectorAll('[data-hero-media]'), { clipPath: 'inset(100% 0% 0% 0%)', duration: 1.4, stagger: 0.12, ease: 'expo.inOut' }, 0.05);
    timeline.from(hero.querySelectorAll('[data-hero-media] img'), { scale: 1.25, duration: 1.8, stagger: 0.12, clearProps: 'transform' }, 0.05);
}

/* Shared pieces ----------------------------------------------------------------------------------------------- */

/** Products that have a photo, the best sellers first, then the newest. */
function withPhotos(products: Product[]): Product[] {
    return products
        .filter((product) => product.image && product.available)
        .sort((a, b) => (a.rank ?? Number.MAX_SAFE_INTEGER) - (b.rank ?? Number.MAX_SAFE_INTEGER) || b.addedAt.localeCompare(a.addedAt));
}

/**
 * A title whose words rise one after another. Screen readers read the plain text; the split copy is decoration.
 */
export function SplitWords({ text }: { text: string }) {
    const words = text.trim().split(/\s+/);

    return (
        <>
            <span className="sr-only">{text}</span>
            <span aria-hidden="true">
                {words.map((word, index) => (
                    <span key={index}>
                        <span className="split-word">
                            <span>{word}</span>
                        </span>
                        {index < words.length - 1 ? ' ' : null}
                    </span>
                ))}
            </span>
        </>
    );
}

/** Title sizes that keep a long shop name on the screen without breaking its words. */
function titleSize(name: string, sizes: [string, string, string]): string {
    const longest = Math.max(...name.split(/\s+/).map((word) => Array.from(word).length));

    return longest > 11 || name.length > 24 ? sizes[2] : longest > 7 || name.length > 14 ? sizes[1] : sizes[0];
}

function Eyebrow({ children, className = '' }: { children: ReactNode; className?: string }) {
    return <p className={`flex items-center gap-3 text-xs font-semibold tracking-[0.14em] text-muted uppercase ${className}`}>{children}</p>;
}

function Actions({ nav, saleCount, inverted = false, className = '' }: { nav: Nav; saleCount: number; inverted?: boolean; className?: string }) {
    const t = useT();

    return (
        <div className={`flex flex-wrap gap-3 ${className}`} data-hero-fade>
            <Link nav={nav} to="shop" className={`press focus-ring rounded-button group flex h-12 items-center gap-2 px-6 text-[0.95rem] font-semibold ${inverted ? 'bg-accent-ink text-accent' : 'bg-accent text-accent-ink'}`}>
                {t('Shop now')}
                <ArrowRight className="arrow-nudge size-4" aria-hidden="true" />
            </Link>
            {saleCount > 0 && (
                <Link
                    nav={nav}
                    to="shop?sale=1"
                    className={`press focus-ring rounded-button flex h-12 items-center px-6 text-[0.95rem] font-semibold ${inverted ? 'border border-accent-ink/40 text-accent-ink' : 'border border-line bg-surface text-ink hover:border-ink/40'}`}
                >
                    {t('On sale')}
                </Link>
            )}
        </div>
    );
}

/** A hero photo: links to its product, unveils on entry, drifts with scroll ([data-parallax]) and the mouse. */
function HeroPhoto({ product, nav, className = '', sizes, eager = false, depth = 1, drift = 10, style }: { product: Product; nav: Nav; className?: string; sizes: string; eager?: boolean; depth?: number; drift?: number; style?: CSSProperties }) {
    return (
        <div className={className} data-drift={depth}>
            <Link nav={nav} to={`p/${product.slug}`} className="card focus-ring absolute inset-0 block overflow-hidden bg-tint" style={{ borderRadius: 'var(--radius)', ...style }} data-hero-media>
                <span className="absolute inset-x-0 -inset-y-[8%] block" data-parallax={drift}>
                    <ProductPhoto product={product} sizes={sizes} eager={eager} />
                </span>
            </Link>
        </div>
    );
}

function Caption({ product, className = '' }: { product: Product; className?: string }) {
    const t = useT();

    return (
        <p className={`flex min-w-0 flex-wrap items-baseline gap-x-2 gap-y-1 text-xs text-muted ${className}`} data-hero-fade>
            <span className="shrink-0 tracking-[0.14em] uppercase">{t('Pictured')}</span>
            <span className="h-px w-6 shrink-0 translate-y-[-0.2em] bg-line" aria-hidden="true" />
            <span className="text-pretty text-ink">{product.name}</span>
            <span className="shrink-0 tabular-nums">{money(product.price)}</span>
        </p>
    );
}

function Section({ children }: { children: ReactNode }) {
    return <section className="mx-auto max-w-7xl px-4 pt-20 sm:px-6 sm:pt-28 lg:px-8">{children}</section>;
}

function Heading({ eyebrow, title, nav, to, linkLabel }: { eyebrow?: string; title: string; nav: Nav; to?: string; linkLabel?: string }) {
    return (
        <div className="mb-8 flex flex-wrap items-end justify-between gap-x-6 gap-y-3 border-b border-line pb-5">
            <div className="flex max-w-full flex-col gap-2">
                {eyebrow && <Eyebrow>{eyebrow}</Eyebrow>}
                <h2 className="display text-[clamp(1.75rem,min(4.5vw,8.5svh),3.25rem)] leading-[1.02] [overflow-wrap:break-word]" data-reveal data-split>
                    <SplitWords text={title} />
                </h2>
            </div>
            {to !== undefined && linkLabel && (
                <Link nav={nav} to={to} className="press focus-ring rounded-button group flex shrink-0 items-center gap-1.5 py-1 text-sm font-semibold">
                    <span className="link-line">{linkLabel}</span>
                    <ArrowUpRight className="arrow-nudge size-4" aria-hidden="true" />
                </Link>
            )}
        </div>
    );
}

type HeroProps = { catalog: Catalog; nav: Nav; photos: Product[]; saleCount: number };

/* Heroes -------------------------------------------------------------------------------------------------------- */

/** Fashion, home: the name set large beside two overlapping tall photos, like a magazine opener. */
function EditorialHero({ catalog, nav, photos, saleCount }: HeroProps) {
    const t = useT();
    const { shop } = catalog;
    const [main, second] = photos;

    return (
        <section data-hero className="mx-auto grid max-w-7xl gap-12 px-4 pt-10 sm:px-6 sm:pt-14 md:grid-cols-12 md:items-center md:gap-8 lg:px-8 lg:pt-16">
            <div className="flex min-w-0 flex-col justify-end gap-7 md:col-span-6 lg:pb-20">
                <Eyebrow>
                    <span data-hero-fade>{t(':count items', { count: catalog.products.length })}</span>
                </Eyebrow>
                <h1 className={`display leading-[0.92] ${titleSize(shop.name, ['text-[clamp(3.25rem,min(10vw,19.0svh),8.5rem)]', 'text-[clamp(2.75rem,min(8vw,15.2svh),6.5rem)]', 'text-[clamp(2.25rem,min(6vw,11.4svh),4.75rem)]'])}`}>
                    <SplitWords text={shop.name} />
                </h1>
                {shop.tagline && (
                    <p className="max-w-md text-lg text-pretty text-muted sm:text-xl" data-hero-fade>
                        {shop.tagline}
                    </p>
                )}
                <Actions nav={nav} saleCount={saleCount} />
            </div>
            <div className="min-w-0 md:col-span-6 md:col-start-7">
                <div className="relative">
                    <HeroPhoto product={main} nav={nav} eager className="relative ml-auto aspect-[3/4] w-[80%] sm:w-[72%]" sizes="(min-width: 768px) 36vw, 75vw" depth={1} drift={12} />
                    {second && (
                        <HeroPhoto
                            product={second}
                            nav={nav}
                            eager
                            className="absolute bottom-[8%] left-0 aspect-[4/5] w-[44%] sm:w-[40%] [&>a]:ring-[10px] [&>a]:ring-bg"
                            sizes="(min-width: 768px) 20vw, 42vw"
                            depth={2.4}
                            drift={22}
                        />
                    )}
                </div>
                <Caption product={main} className="mt-4 ml-auto w-[80%] sm:w-[72%]" />
            </div>
        </section>
    );
}

/** Shoes, sport: a huge name across the screen, a strip of staggered photos under it. */
function KineticHero({ catalog, nav, photos, saleCount }: HeroProps) {
    const t = useT();
    const { shop } = catalog;

    return (
        <section data-hero className="mx-auto max-w-7xl px-4 pt-8 sm:px-6 sm:pt-12 lg:px-8">
            <h1 className={`display leading-[0.86] ${titleSize(shop.name, ['text-[clamp(3.5rem,min(15vw,28.5svh),13rem)]', 'text-[clamp(3rem,min(11vw,20.9svh),9.5rem)]', 'text-[clamp(2.5rem,min(8vw,15.2svh),6.5rem)]'])}`}>
                <SplitWords text={shop.name} />
            </h1>
            <div className="mt-10 grid gap-10 lg:mt-14 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.9fr)] lg:items-start lg:gap-12">
                <div className="flex min-w-0 flex-col gap-6 lg:pb-14">
                    <span className="h-1.5 w-16 rounded-full bg-accent" data-hero-fade aria-hidden="true" />
                    {shop.tagline && (
                        <p className="max-w-sm text-lg text-pretty sm:text-xl" data-hero-fade>
                            {shop.tagline}
                        </p>
                    )}
                    <Actions nav={nav} saleCount={saleCount} />
                    <Eyebrow>
                        <span data-hero-fade>
                            {t(':count items', { count: catalog.products.length })} · {t(':count categories', { count: catalog.categories.length })}
                        </span>
                    </Eyebrow>
                </div>
                <div className={`grid gap-3 sm:gap-4 ${photos.length >= 3 ? 'grid-cols-3' : photos.length === 2 ? 'grid-cols-2' : 'grid-cols-1'}`}>
                    {photos.map((product, index) => (
                        <HeroPhoto
                            key={product.id}
                            product={product}
                            nav={nav}
                            eager
                            className={`relative aspect-[3/4] ${index === 0 ? 'lg:translate-y-8' : ''} ${index === 2 ? 'lg:translate-y-16' : ''}`}
                            sizes={photos.length >= 3 ? '(min-width: 1024px) 20vw, 32vw' : '(min-width: 1024px) 40vw, 90vw'}
                            depth={1 + index * 0.8}
                            drift={10 + index * 6}
                        />
                    ))}
                </div>
            </div>
        </section>
    );
}

/** Cosmetics, jewelry: a quiet centred name and one framed photo between two smaller ones. */
function SpotlightHero({ catalog, nav, photos, saleCount }: HeroProps) {
    const t = useT();
    const template = useTemplate();
    const { shop } = catalog;
    const [main, left, right] = photos;
    const sides = left && right;
    // Rounded templates frame the photo in an arch; sharp ones in a thin inset line (a jeweller's display card).
    const sharp = template.radius === '0px';
    const frame = sharp ? { outline: '1px solid var(--accent)', outlineOffset: '10px' } : { borderRadius: '999px 999px var(--radius) var(--radius)' };

    return (
        <section data-hero className="mx-auto max-w-7xl overflow-x-clip px-4 pt-14 text-center sm:px-6 sm:pt-20 lg:px-8">
            <div className="mx-auto flex max-w-4xl flex-col items-center gap-6">
                <Eyebrow>
                    <span className="h-px w-8 bg-accent" aria-hidden="true" />
                    <span data-hero-fade>{t(':count items', { count: catalog.products.length })}</span>
                    <span className="h-px w-8 bg-accent" aria-hidden="true" />
                </Eyebrow>
                <h1 className={`display max-w-full ${titleSize(shop.name, ['text-[clamp(3rem,min(9vw,17.1svh),7.5rem)]', 'text-[clamp(2.5rem,min(7vw,13.3svh),5.75rem)]', 'text-[clamp(2.1rem,min(5.5vw,10.4svh),4.25rem)]'])}`}>
                    <SplitWords text={shop.name} />
                </h1>
                {shop.tagline && (
                    <p className="max-w-xl text-lg text-pretty text-muted sm:text-xl" data-hero-fade>
                        {shop.tagline}
                    </p>
                )}
                <Actions nav={nav} saleCount={saleCount} className="justify-center" />
            </div>
            <div className={`mx-auto mt-14 grid max-w-5xl items-end gap-3 sm:mt-16 sm:gap-8 ${sides ? 'grid-cols-[1fr_1.55fr_1fr]' : 'max-w-md grid-cols-1'}`}>
                {left && right && <HeroPhoto product={left} nav={nav} className="relative mb-[18%] aspect-[3/4]" sizes="(min-width: 1024px) 22vw, 28vw" depth={2.2} drift={20} />}
                <HeroPhoto product={main} nav={nav} eager className="relative aspect-[4/5]" style={frame} sizes="(min-width: 1024px) 34vw, 44vw" depth={1} drift={10} />
                {left && right && <HeroPhoto product={right} nav={nav} className="relative mb-[30%] aspect-[3/4]" sizes="(min-width: 1024px) 22vw, 28vw" depth={2.2} drift={26} />}
            </div>
            <Caption product={main} className="mx-auto mt-6 max-w-md justify-center" />
        </section>
    );
}

/** Food, general shops: the name on a card in the shop's tint, set among photo tiles of what it sells. */
function MosaicHero({ catalog, nav, photos, saleCount }: HeroProps) {
    const { shop } = catalog;
    const [tall, top, bottom] = photos;

    const tile = (product: Product, className: string, sizes: string, depth: number) => (
        <div className={`relative min-h-0 ${className}`}>
            <HeroPhoto product={product} nav={nav} eager className="absolute inset-0" sizes={sizes} depth={depth} drift={8} />
            <span className="pointer-events-none absolute bottom-3 left-3 right-3 flex" data-hero-fade>
                <span className="rounded-button flex max-w-full flex-wrap items-baseline gap-x-2 bg-surface/92 px-3 py-1.5 text-xs font-medium text-ink shadow-sm backdrop-blur">
                    <span className="text-pretty">{product.name}</span>
                    <span className="shrink-0 text-muted tabular-nums">{money(product.price)}</span>
                </span>
            </span>
        </div>
    );

    return (
        <section data-hero className="mx-auto max-w-7xl px-4 pt-5 sm:px-6 lg:px-8">
            <div className="grid grid-cols-2 gap-3 sm:gap-4 lg:h-[min(80vh,46rem)] lg:grid-cols-4 lg:grid-rows-2">
                <div className="rounded-theme col-span-2 flex min-w-0 flex-col justify-between gap-10 bg-tint p-6 sm:p-10 lg:row-span-2">
                    <span className="h-1.5 w-14 rounded-full bg-accent" data-hero-fade aria-hidden="true" />
                    <div className="flex flex-col gap-5">
                        <h1 className={`display leading-[0.95] ${titleSize(shop.name, ['text-[clamp(3rem,min(8vw,15.2svh),6.75rem)]', 'text-[clamp(2.5rem,min(6.5vw,12.3svh),5rem)]', 'text-[clamp(2.1rem,min(5vw,9.5svh),3.75rem)]'])}`}>
                            <SplitWords text={shop.name} />
                        </h1>
                        {shop.tagline && (
                            <p className="max-w-md text-lg text-pretty text-muted" data-hero-fade>
                                {shop.tagline}
                            </p>
                        )}
                        <Actions nav={nav} saleCount={saleCount} className="mt-1" />
                    </div>
                </div>
                {tile(tall, 'aspect-[3/4] lg:row-span-2 lg:aspect-auto', '(min-width: 1024px) 24vw, 48vw', 1.2)}
                <div className="grid min-h-0 gap-3 sm:gap-4 lg:row-span-2 lg:grid-rows-2">
                    {tile(top, 'aspect-[4/5] lg:aspect-auto', '(min-width: 1024px) 24vw, 48vw', 2)}
                    {tile(bottom, 'hidden lg:block', '24vw', 2.6)}
                </div>
            </div>
        </section>
    );
}

/** Electronics: a featured item on a stage the buyer can switch, beside the shop's facts set like a spec sheet. */
function ShowcaseHero({ catalog, nav, photos, saleCount }: HeroProps) {
    const t = useT();
    const { shop } = catalog;
    const [selected, setSelected] = useState(0);
    const current = photos[Math.min(selected, photos.length - 1)];
    const lowest = Math.min(...catalog.products.map((product) => product.price));
    const facts = [
        { label: t('Products'), value: String(catalog.products.length) },
        { label: t('Categories'), value: String(Math.max(1, catalog.categories.length)) },
        { label: t('Prices from'), value: money(lowest) },
        ...(shop.deliveryFee !== null ? [{ label: t('Delivery'), value: money(shop.deliveryFee) }] : []),
    ];

    return (
        <section data-hero className="mx-auto max-w-7xl px-4 pt-5 sm:px-6 lg:px-8">
            <div className="rounded-theme grid overflow-hidden border border-line bg-surface md:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]">
                <div className="flex min-w-0 flex-col justify-between gap-10 p-6 sm:p-8 lg:p-14">
                    <div className="flex flex-col gap-6">
                        <Eyebrow>
                            <span className="size-2 rounded-full bg-accent" aria-hidden="true" />
                            <span data-hero-fade>{t(':count items', { count: catalog.products.length })} · {t(':count categories', { count: catalog.categories.length })}</span>
                        </Eyebrow>
                        <h1 className={`display leading-[0.95] ${titleSize(shop.name, ['text-[clamp(3rem,min(8vw,15.2svh),6.5rem)]', 'text-[clamp(2.5rem,min(6.5vw,12.3svh),5rem)]', 'text-[clamp(2.1rem,min(5vw,9.5svh),3.75rem)]'])}`}>
                            <SplitWords text={shop.name} />
                        </h1>
                        {shop.tagline && (
                            <p className="max-w-md text-lg text-pretty text-muted" data-hero-fade>
                                {shop.tagline}
                            </p>
                        )}
                        <Actions nav={nav} saleCount={saleCount} />
                    </div>
                    <dl className="grid grid-cols-2 gap-x-6 gap-y-5 border-t border-line pt-6 xl:grid-cols-4" data-hero-fade>
                        {facts.map((fact) => (
                            <div key={fact.label} className="flex min-w-0 flex-col gap-1">
                                <dt className="text-xs text-pretty text-muted">{fact.label}</dt>
                                <dd className="text-xl font-semibold tabular-nums">{fact.value}</dd>
                            </div>
                        ))}
                    </dl>
                </div>
                <div className="relative flex min-h-[22rem] flex-col bg-tint sm:min-h-[28rem] md:min-h-0" data-hero-media>
                    <div className="relative flex-1" data-drift="1.2">
                        {photos.map((product, index) => (
                            <Link
                                key={product.id}
                                nav={nav}
                                to={`p/${product.slug}`}
                                tabIndex={index === selected ? 0 : -1}
                                aria-hidden={index !== selected}
                                className="stage-photo card focus-ring absolute inset-0 overflow-hidden"
                                data-on={index === selected || undefined}
                            >
                                <ProductPhoto product={product} eager={index === 0} sizes="(min-width: 1024px) 50vw, 100vw" />
                            </Link>
                        ))}
                        <span className="pointer-events-none absolute top-4 left-4 flex flex-wrap gap-2">
                            {current.rank === 1 && <span className="badge bg-accent text-accent-ink">{t('Bestseller')}</span>}
                        </span>
                    </div>
                    <div className="flex flex-wrap items-end justify-between gap-x-4 gap-y-3 border-t border-line bg-surface/80 p-4 backdrop-blur sm:p-5">
                        <div className="flex min-w-[9rem] flex-1 flex-col gap-1" aria-live="polite">
                            <Link nav={nav} to={`p/${current.slug}`} className="focus-ring rounded font-semibold text-pretty hover:underline">
                                {current.name}
                            </Link>
                            <Price product={current} />
                        </div>
                        {photos.length > 1 && (
                            <div className="flex shrink-0 gap-2" role="group" aria-label={t('Featured')}>
                                {photos.map((product, index) => (
                                    <button
                                        key={product.id}
                                        type="button"
                                        onClick={() => setSelected(index)}
                                        aria-pressed={index === selected}
                                        aria-label={t('Show :name', { name: product.name })}
                                        className={`press focus-ring size-12 overflow-hidden rounded-[calc(var(--radius)*0.6)] bg-tint ring-2 ring-offset-2 ring-offset-surface sm:size-14 ${index === selected ? 'ring-accent' : 'ring-transparent opacity-70 hover:opacity-100'}`}
                                    >
                                        <ProductPhoto product={product} sizes="56px" plain />
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </section>
    );
}

/** The typographic heroes: while a shop has no photos yet, or when the owner prefers type alone. */
function TypeHero({ catalog, nav, saleCount, style }: HeroProps & { style: HeroStyle }) {
    const { shop } = catalog;

    if (style === 'banner') {
        return (
            <section data-hero className="mx-auto max-w-7xl px-4 pt-5 sm:px-6 lg:px-8">
                <div className="rounded-theme flex flex-col gap-6 bg-accent px-6 py-14 text-accent-ink sm:px-12 sm:py-20">
                    <h1 className="display text-[clamp(2.6rem,min(9vw,17.1svh),7rem)] leading-[0.92]">
                        <SplitWords text={shop.name} />
                    </h1>
                    {shop.tagline && (
                        <p className="max-w-2xl text-lg text-pretty opacity-90 sm:text-xl" data-hero-fade>
                            {shop.tagline}
                        </p>
                    )}
                    <Actions nav={nav} saleCount={saleCount} inverted className="mt-2" />
                </div>
            </section>
        );
    }

    if (style === 'centered') {
        return (
            <section data-hero className="mx-auto flex max-w-3xl flex-col items-center gap-6 px-6 pt-20 pb-4 text-center sm:pt-28">
                <span className="h-px w-12 bg-accent" aria-hidden="true" data-hero-fade />
                <h1 className="display max-w-full text-[clamp(2.6rem,min(7.5vw,14.2svh),5.5rem)]">
                    <SplitWords text={shop.name} />
                </h1>
                {shop.tagline && (
                    <p className="text-lg text-pretty text-muted sm:text-xl" data-hero-fade>
                        {shop.tagline}
                    </p>
                )}
                <Actions nav={nav} saleCount={saleCount} className="mt-2 justify-center" />
            </section>
        );
    }

    return (
        <section data-hero className="mx-auto max-w-7xl px-4 pt-14 pb-4 sm:px-6 sm:pt-24 lg:px-8">
            <h1 className="display max-w-5xl text-[clamp(2.9rem,min(11vw,20.9svh),8.5rem)] leading-[0.92]">
                <SplitWords text={shop.name} />
            </h1>
            <div className="mt-8 flex flex-col gap-6 sm:flex-row sm:items-end sm:justify-between sm:gap-8">
                {shop.tagline ? (
                    <p className="max-w-xl text-lg text-pretty text-muted sm:text-xl" data-hero-fade>
                        {shop.tagline}
                    </p>
                ) : (
                    <span />
                )}
                <Actions nav={nav} saleCount={saleCount} className="shrink-0" />
            </div>
        </section>
    );
}

/* Sections ------------------------------------------------------------------------------------------------------ */

/**
 * The shop's categories running slowly sideways. Decorative (the category section right after lists them as links),
 * so screen readers skip it; it holds still while off screen, under the mouse, and when the buyer wants less motion.
 */
function Ribbon({ items }: { items: string[] }) {
    const ref = useRef<HTMLDivElement>(null);
    const [running, setRunning] = useState(false);

    useEffect(() => {
        const element = ref.current;

        if (!element) {
            return;
        }

        const observer = new IntersectionObserver(([entry]) => setRunning(entry.isIntersecting));
        observer.observe(element);

        return () => observer.disconnect();
    }, []);

    const run = Array.from({ length: Math.max(2, Math.ceil(8 / items.length)) }, () => items).flat();

    return (
        <div ref={ref} className="ribbon mt-16 overflow-hidden border-y border-line py-5 sm:mt-24 sm:py-7" aria-hidden="true" data-running={running || undefined}>
            <div className="ribbon-track flex w-max">
                {[0, 1].map((copy) => (
                    <div key={copy} className="flex shrink-0">
                        {run.map((item, index) => (
                            <span key={index} className="display flex items-center gap-8 pr-8 text-[clamp(1.75rem,min(4vw,7.6svh),3rem)] whitespace-nowrap sm:gap-12 sm:pr-12">
                                {item}
                                <span className="size-2 shrink-0 rounded-full bg-accent sm:size-2.5" />
                            </span>
                        ))}
                    </div>
                ))}
            </div>
        </div>
    );
}

/** For each category: its best-selling product with a photo (its cover), and how many items it holds. */
function useCategoryCovers(catalog: Catalog): { name: string; count: number; cover: Product | null }[] {
    return useMemo(() => {
        const photos = withPhotos(catalog.products);

        return catalog.categories.map((category) => ({
            ...category,
            cover: photos.find((product) => product.category === category.name) ?? catalog.products.find((product) => product.category === category.name) ?? null,
        }));
    }, [catalog.products, catalog.categories]);
}

/** Categories as photo tiles, each one its best seller's photo under the category name. */
function CategoryTiles({ catalog, nav }: { catalog: Catalog; nav: Nav }) {
    const t = useT();
    const covers = useCategoryCovers(catalog).slice(0, 8);
    const columns = covers.length % 3 === 0 && covers.length <= 6 ? 'lg:grid-cols-3' : 'lg:grid-cols-4';

    return (
        <Section>
            <Heading title={t('Shop by category')} nav={nav} to="shop" linkLabel={t('All products')} />
            <ul className={`grid grid-cols-2 gap-3 sm:gap-4 md:grid-cols-3 ${columns}`} data-reveal-items="">
                {covers.map(({ name, count, cover }) => (
                    <li key={name} className="min-w-0">
                        <Link nav={nav} to={`shop?c=${encodeURIComponent(name)}`} className="card focus-ring rounded-theme group relative block aspect-[4/5] overflow-hidden bg-tint">
                            {cover && <ProductPhoto product={cover} sizes="(min-width: 1024px) 24vw, 48vw" plain />}
                            {cover?.image && <span className="absolute inset-0 bg-gradient-to-t from-black/65 via-black/10 to-transparent" aria-hidden="true" />}
                            <span className="tile-arrow absolute top-3 right-3 flex size-9 items-center justify-center rounded-full bg-white/90 text-black">
                                <ArrowUpRight className="size-4" aria-hidden="true" />
                            </span>
                            <span className={`absolute inset-x-0 bottom-0 flex min-w-0 flex-col gap-1 p-3 sm:p-5 ${cover?.image ? 'text-white' : 'text-ink'}`}>
                                <span className="display text-[0.9rem] leading-tight text-pretty [overflow-wrap:break-word] min-[400px]:text-base sm:text-[clamp(1rem,1.5vw,1.375rem)]">{name}</span>
                                <span className="text-xs opacity-80 sm:text-sm">{t(':count items', { count })}</span>
                            </span>
                        </Link>
                    </li>
                ))}
            </ul>
        </Section>
    );
}

/**
 * Categories as a large typeset index. With a mouse, the hovered category's cover photo follows the pointer; on touch
 * screens each row carries a small photo of its own.
 */
function CategoryIndex({ catalog, nav }: { catalog: Catalog; nav: Nav }) {
    const t = useT();
    const covers = useCategoryCovers(catalog);
    const list = useRef<HTMLUListElement>(null);
    const preview = useRef<HTMLDivElement>(null);
    const [hovered, setHovered] = useState<number | null>(null);
    const [follows, setFollows] = useState(false);

    useEffect(() => setFollows(finePointer() && !prefersReducedMotion()), []);

    useEffect(() => {
        const area = list.current;
        const card = preview.current;

        if (!follows || !area || !card) {
            return;
        }

        const x = gsap.quickTo(card, 'x', { duration: 0.6, ease: 'power3.out' });
        const y = gsap.quickTo(card, 'y', { duration: 0.6, ease: 'power3.out' });
        const move = (event: PointerEvent) => {
            x(event.clientX + 28);
            y(event.clientY - card.offsetHeight / 2);
        };
        const leave = () => setHovered(null);

        area.addEventListener('pointermove', move);
        area.addEventListener('pointerleave', leave);
        window.addEventListener('blur', leave);

        return () => {
            area.removeEventListener('pointermove', move);
            area.removeEventListener('pointerleave', leave);
            window.removeEventListener('blur', leave);
        };
    }, [follows]);

    return (
        <Section>
            <Heading title={t('Shop by category')} nav={nav} to="shop" linkLabel={t('All products')} />
            <ul ref={list} className="border-b border-line" data-reveal-items="">
                {covers.map(({ name, count, cover }, index) => (
                    <li key={name} className="border-t border-line first:border-t-0">
                        <Link
                            nav={nav}
                            to={`shop?c=${encodeURIComponent(name)}`}
                            onPointerEnter={() => setHovered(index)}
                            onFocus={() => setHovered(null)}
                            className="index-row focus-ring group flex items-center gap-3 py-4 sm:gap-6 sm:py-7"
                            data-dim={hovered !== null && hovered !== index ? '' : undefined}
                        >
                            <span className="hidden w-12 shrink-0 text-xs text-muted tabular-nums sm:block">{String(index + 1).padStart(2, '0')}</span>
                            {!follows && cover && (
                                <span className="photo size-12 shrink-0 overflow-hidden bg-tint sm:size-16" style={{ aspectRatio: '1 / 1' }}>
                                    <ProductPhoto product={cover} sizes="64px" plain />
                                </span>
                            )}
                            <span className="index-name display min-w-0 flex-1 text-[clamp(1.2rem,5.5vw,4.25rem)] leading-[1.08] text-pretty [overflow-wrap:break-word]">{name}</span>
                            <span className="shrink-0 text-sm text-muted tabular-nums">{count}</span>
                            <ArrowUpRight className="arrow-nudge hidden size-5 shrink-0 text-muted group-hover:text-accent sm:block" aria-hidden="true" />
                        </Link>
                    </li>
                ))}
            </ul>
            {follows && (
                <div ref={preview} className="index-preview pointer-events-none fixed top-0 left-0 z-30 w-56 xl:w-64" data-open={hovered !== null || undefined} aria-hidden="true">
                    <div className="photo relative overflow-hidden bg-tint shadow-2xl" style={{ aspectRatio: '3 / 4' }}>
                        {covers.map(({ name, cover }, index) =>
                            cover ? (
                                <span key={name} className="stage-photo absolute inset-0" data-on={hovered === index || undefined}>
                                    <ProductPhoto product={cover} sizes="256px" plain />
                                </span>
                            ) : null,
                        )}
                    </div>
                </div>
            )}
        </Section>
    );
}

/** The newest arrival, given the room of a magazine spread. */
function JustIn({ product, nav }: { product: Product; nav: Nav }) {
    const t = useT();

    return (
        <section className="mx-auto max-w-7xl px-4 pt-20 sm:px-6 sm:pt-28 lg:px-8">
            <div className="grid items-center gap-8 md:grid-cols-2 md:gap-14">
                <Link nav={nav} to={`p/${product.slug}`} className="card focus-ring rounded-theme relative block aspect-[4/5] overflow-hidden bg-tint" data-reveal>
                    <span className="absolute inset-x-0 -inset-y-[10%] block" data-parallax="16">
                        <ProductPhoto product={product} sizes="(min-width: 768px) 46vw, 92vw" />
                    </span>
                </Link>
                <div className="flex min-w-0 flex-col gap-6" data-reveal>
                    <Eyebrow>
                        <span className="h-px w-8 bg-accent" aria-hidden="true" />
                        {t('Just in')}
                    </Eyebrow>
                    <h2 className="display wrap-any text-[clamp(2rem,min(5vw,9.5svh),4rem)] leading-[1.02]">{product.name}</h2>
                    <Price product={product} large />
                    {(product.sizes.length > 0 || product.colors.length > 0) && <p className="text-pretty text-muted">{[...product.sizes.slice(0, 6), ...product.colors.slice(0, 4)].join(' · ')}</p>}
                    <Link nav={nav} to={`p/${product.slug}`} className="press focus-ring rounded-button group flex h-12 w-fit items-center gap-2 bg-accent px-6 text-[0.95rem] font-semibold text-accent-ink">
                        {t('View product')}
                        <ArrowRight className="arrow-nudge size-4" aria-hidden="true" />
                    </Link>
                </div>
            </div>
        </section>
    );
}

/** The shop's own words. A short text is set large, like a pull quote; a long one stays comfortable to read. */
function About({ text }: { text: string }) {
    const t = useT();
    const short = text.length <= 260;

    return (
        <section className="mx-auto max-w-7xl px-4 pt-24 sm:px-6 sm:pt-32 lg:px-8" aria-labelledby="about-title">
            <div className="grid gap-6 border-t border-line pt-10 md:grid-cols-[1fr_3fr] md:gap-12">
                <Eyebrow>
                    <span id="about-title">{t('About us')}</span>
                </Eyebrow>
                <p className={`wrap-any text-pretty whitespace-pre-line ${short ? 'display text-[clamp(1.6rem,min(3.4vw,6.5svh),2.75rem)] leading-[1.18]' : 'max-w-3xl text-[1.15rem] leading-relaxed text-muted'}`} data-reveal>
                    {text}
                </p>
            </div>
        </section>
    );
}
