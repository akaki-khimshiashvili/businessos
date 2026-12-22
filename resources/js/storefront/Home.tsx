import { useEffect, useMemo, useRef, useState, type CSSProperties, type ReactNode } from 'react';
import { LayoutGrid } from 'lucide-react';
import { blankPhoto, CategoryInitial, categoryLink, useCategoryCovers, withPhotos } from './Categories';
import { applyFilters, EMPTY_FILTERS } from './filters';
import { money, useT } from './i18n';
import { EASE, finePointer, gsap, parallax, prefersReducedMotion, useMotion } from './motion';
import { Link, type Nav, type Router } from './router';
import { Slider } from './Slider';
import { useTemplate, type CtaStyle, type HeroStyle } from './themes';
import type { Catalog, Product } from './types';
import { KeepHyphens, Price, ProductGrid, ProductPhoto } from './ui';

/** More categories than this slide sideways instead of all showing at once: as photo tiles, or in the typeset index. */
const TILES_IN_GRID = 4;
const ROWS_IN_INDEX = 6;

/** The home page shows at most this many; the rest are in the panel with all of them. */
const TILES_IN_ROW = 11;
const NAMES_IN_GRID = 7;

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
 * decides the hero and the category style); everything links through to the products it shows. Motion is one entrance
 * for the hero and a slow parallax on its photos; everything below the hero is simply there.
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

    const plan = HERO_PHOTOS[template.hero];
    const heroPhotos = useMemo(() => heroPicks(catalog, withPhotos(products), plan?.uses ?? 0), [catalog, products, plan]);
    const hero: HeroStyle = plan && heroPhotos.length < plan.needs ? plan.fallback : template.hero;
    const used = new Set(heroPhotos.flatMap((pick) => (pick.product ? [pick.product.id] : [])));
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
        },
        [hero, template.categories, small, router.key],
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

            {catalog.categories.length >= 2 && (template.categories === 'index' && catalog.categories.length <= ROWS_IN_INDEX ? <CategoryIndex catalog={catalog} nav={nav} /> : <CategoryTiles catalog={catalog} nav={nav} />)}

            {small ? (
                <Section>
                    <Heading title={t('All products')} nav={nav} to="shop" linkLabel={t('Sort and filter')} />
                    <div>
                        <ProductGrid products={sections.all} nav={nav} historyKey={router.key} list="home-all" />
                    </div>
                </Section>
            ) : (
                <>
                    {sections.sale.length > 0 && (
                        <Section>
                            <Heading title={t('On sale')} nav={nav} to="shop?sale=1" linkLabel={t('See all :count', { count: sections.sale.length })} />
                            <div>
                                <ProductGrid products={sections.sale} nav={nav} historyKey={router.key} list="home-sale" limit={perRow} />
                            </div>
                        </Section>
                    )}
                    {sections.popular.length > 0 && (
                        <Section>
                            <Heading title={t('Bestsellers')} nav={nav} to="shop" linkLabel={t('See all')} />
                            <div>
                                <ProductGrid products={sections.popular} nav={nav} historyKey={router.key} list="home-popular" limit={perRow * 2} />
                            </div>
                        </Section>
                    )}
                    {justIn && <JustIn product={justIn} nav={nav} />}
                    <Section>
                        <Heading title={t('New in')} nav={nav} to="shop?sort=new" linkLabel={t('See all')} />
                        <div>
                            <ProductGrid products={sections.newest} nav={nav} historyKey={router.key} list="home-new" limit={perRow * 2} />
                        </div>
                    </Section>
                    <div className="mx-auto flex max-w-7xl justify-center px-4 pt-16 sm:px-6 lg:px-8" >
                        <Link nav={nav} to="shop" className="press focus-ring rounded-button flex h-14 max-w-full items-center gap-2 bg-accent px-7 text-[0.95rem] font-semibold text-accent-ink">
                            <span className="truncate">{t('See all :count products', { count: products.length })}</span>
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

    const timeline = gsap.timeline({ defaults: { ease: EASE }, paused: true });
    timeline.from(hero.querySelectorAll('h1 .split-word > span'), { yPercent: 115, duration: 0.9, stagger: 0.06, clearProps: 'transform' }, 0);
    timeline.from(hero.querySelectorAll('[data-hero-fade]'), { opacity: 0, y: 14, duration: 0.7, stagger: 0.06, clearProps: 'opacity,transform' }, 0.12);
    timeline.from(hero.querySelectorAll('[data-hero-media]'), { clipPath: 'inset(100% 0% 0% 0%)', duration: 0.95, stagger: 0.08, ease: 'power4.out', clearProps: 'clipPath' }, 0);
    timeline.from(hero.querySelectorAll('[data-hero-media] img'), { scale: 1.14, duration: 1.25, stagger: 0.08, clearProps: 'transform' }, 0);

    // Off once the page has drawn its first frame: drawing it is the longest wait, and would eat the entrance.
    requestAnimationFrame(() => requestAnimationFrame(() => timeline.play()));
}

/* Shared pieces ----------------------------------------------------------------------------------------------- */

/** One photo of the hero: the picture it shows, and the product it leads to (null: the owner's own photo, leading to all products). */
type HeroPick = { key: string; photo: Product; product: Product | null };

/**
 * The hero's photos: the ones the owner chose and framed first (in their order), then product photos for any places
 * left, so a hero never stands half empty.
 */
function heroPicks(catalog: Catalog, photos: Product[], uses: number): HeroPick[] {
    if (uses === 0) {
        return [];
    }

    const byId = new Map(catalog.products.map((product) => [product.id, product]));
    const chosen = (catalog.heroPhotos ?? []).map((hero): HeroPick => {
        const product = hero.product !== null ? (byId.get(hero.product) ?? null) : null;

        return { key: hero.id, photo: { ...(product ?? blankPhoto(catalog.shop.name)), image: hero.image, srcset: hero.srcset }, product };
    });
    const taken = new Set(chosen.flatMap((pick) => (pick.product ? [pick.product.id] : [])));
    const rest = photos.filter((product) => !taken.has(product.id)).map((product): HeroPick => ({ key: String(product.id), photo: product, product }));

    return [...chosen, ...rest].slice(0, uses);
}

/** Where a hero photo leads. */
function pickLink(pick: HeroPick): string {
    return pick.product ? `p/${pick.product.slug}` : 'shop';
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

/** Where each choice of the main button leads (Look → ctaTarget). */
const CTA_TARGETS = { shop: 'shop', new: 'shop?sort=new', sale: 'shop?sale=1' } as const;

/** The main button in the owner's style (Look → ctaStyle): filled, outlined, or an underlined link. */
export function ctaClasses(style: CtaStyle = 'solid', inverted = false): string {
    const base = 'press focus-ring flex h-12 w-fit items-center text-[0.95rem] font-semibold transition-colors duration-150';

    if (style === 'underline') {
        return `${base} underline decoration-2 underline-offset-[6px] ${inverted ? 'text-accent-ink decoration-accent-ink/50 hover:decoration-accent-ink' : 'text-ink decoration-accent hover:decoration-ink'}`;
    }

    if (style === 'outline') {
        return `${base} rounded-button border-2 px-6 ${inverted ? 'border-accent-ink text-accent-ink hover:bg-accent-ink hover:text-accent' : 'border-accent text-ink hover:bg-accent hover:text-accent-ink'}`;
    }

    return `${base} rounded-button px-6 ${inverted ? 'bg-accent-ink text-accent' : 'bg-accent text-accent-ink'}`;
}

/**
 * The hero's buttons: the main one with the owner's words, style and destination, and "On sale" beside it while
 * something is on sale (unless the owner turned it off, or the main one already leads there).
 */
function Actions({ nav, saleCount, inverted = false, className = '' }: { nav: Nav; saleCount: number; inverted?: boolean; className?: string }) {
    const t = useT();
    const { ctaLabel, ctaStyle, ctaTarget = 'shop', ctaSecond = 'sale' } = useTemplate();
    const target = ctaTarget === 'sale' && saleCount === 0 ? 'shop' : ctaTarget;
    const showSale = ctaSecond === 'sale' && saleCount > 0 && target !== 'sale';

    return (
        <div className={`flex flex-wrap items-center gap-3 ${className}`} data-hero-fade>
            <Link nav={nav} to={CTA_TARGETS[target]} className={ctaClasses(ctaStyle, inverted)}>
                <span className="wrap-any">{ctaLabel || t('Shop now')}</span>
            </Link>
            {showSale && (
                <Link
                    nav={nav}
                    to="shop?sale=1"
                    className={`press focus-ring rounded-button flex h-12 items-center px-6 text-[0.95rem] font-semibold ${inverted ? 'border-[1.5px] border-accent-ink/80 text-accent-ink hover:bg-accent-ink/10' : 'border-[1.5px] border-ink/55 bg-surface text-ink hover:border-ink hover:bg-ink/5'}`}
                >
                    {t('On sale')}
                </Link>
            )}
        </div>
    );
}

/** A hero photo: links to its product, unveils on entry and drifts slowly with scroll ([data-parallax]). */
function HeroPhoto({ pick, nav, className = '', sizes, eager = false, drift = 10, style }: { pick: HeroPick; nav: Nav; className?: string; sizes: string; eager?: boolean; drift?: number; style?: CSSProperties }) {
    return (
        <div className={className}>
            <Link nav={nav} to={pickLink(pick)} className="card focus-ring absolute inset-0 block overflow-hidden bg-tint" style={{ borderRadius: 'var(--radius)', ...style }} data-hero-media>
                <span className="absolute inset-x-0 -inset-y-[8%] block" data-parallax={drift}>
                    <ProductPhoto product={pick.photo} sizes={sizes} eager={eager} />
                </span>
            </Link>
        </div>
    );
}

/** The pictured product, quietly: its name and price, so the photo is never a mystery. */
function Caption({ product, className = '' }: { product: Product; className?: string }) {
    return (
        <p className={`flex min-w-0 flex-wrap items-baseline gap-x-3 gap-y-1 text-sm ${className}`} data-hero-fade>
            <span className="text-pretty">{product.name}</span>
            <span className="shrink-0 text-muted tabular-nums">{money(product.price)}</span>
        </p>
    );
}

function Section({ children }: { children: ReactNode }) {
    return <section className="mx-auto max-w-7xl px-4 pt-20 sm:px-6 sm:pt-28 lg:px-8">{children}</section>;
}

function Heading({ title, nav, to, linkLabel, onLink }: { title: string; nav: Nav; to?: string; linkLabel?: string; /** Opens a panel instead of following a link. */ onLink?: () => void }) {
    return (
        <div className="mb-8 flex flex-wrap items-end justify-between gap-x-6 gap-y-3 border-b border-line pb-5">
            <h2 className="display min-w-0 text-[clamp(1.75rem,min(4.5vw,8.5svh),3.25rem)] leading-[1.02] [overflow-wrap:break-word]">{title}</h2>
            {to !== undefined && linkLabel && (
                <Link nav={nav} to={to} className="press focus-ring rounded-button group shrink-0 py-1 text-sm font-semibold">
                    <span className="link-line">{linkLabel}</span>
                </Link>
            )}
            {onLink && linkLabel && (
                <button type="button" onClick={onLink} className="press focus-ring rounded-button group shrink-0 py-1 text-sm font-semibold">
                    <span className="link-line">{linkLabel}</span>
                </button>
            )}
        </div>
    );
}

type HeroProps = { catalog: Catalog; nav: Nav; photos: HeroPick[]; saleCount: number };

/* Heroes -------------------------------------------------------------------------------------------------------- */

/** Fashion, home: the name set large beside two overlapping tall photos, like a magazine opener. */
function EditorialHero({ catalog, nav, photos, saleCount }: HeroProps) {
    const { shop } = catalog;
    const [main, second] = photos;

    return (
        <section data-hero className="mx-auto grid max-w-7xl gap-12 px-4 pt-10 sm:px-6 sm:pt-14 md:grid-cols-12 md:items-center md:gap-8 lg:px-8 lg:pt-16">
            <div className="flex min-w-0 flex-col justify-end gap-7 md:col-span-6 lg:pb-20">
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
                    <HeroPhoto pick={main} nav={nav} eager className="relative ml-auto aspect-[3/4] w-[80%] sm:w-[72%]" sizes="(min-width: 768px) 36vw, 75vw" drift={12} />
                    {second && (
                        <HeroPhoto
                            pick={second}
                            nav={nav}
                            eager
                            className="absolute bottom-[8%] left-0 aspect-[4/5] w-[44%] sm:w-[40%] [&>a]:ring-[10px] [&>a]:ring-bg"
                            sizes="(min-width: 768px) 20vw, 42vw"
                            drift={22}
                        />
                    )}
                </div>
                {main.product && <Caption product={main.product} className="mt-4 ml-auto w-[80%] sm:w-[72%]" />}
            </div>
        </section>
    );
}

/** Shoes, sport: a huge name across the screen, a strip of staggered photos under it. */
function KineticHero({ catalog, nav, photos, saleCount }: HeroProps) {
    const { shop } = catalog;

    return (
        <section data-hero className="mx-auto max-w-7xl px-4 pt-8 sm:px-6 sm:pt-12 lg:px-8 lg:pb-16">
            <h1 className={`display leading-[0.86] ${titleSize(shop.name, ['text-[clamp(3.5rem,min(15vw,28.5svh),13rem)]', 'text-[clamp(3rem,min(11vw,20.9svh),9.5rem)]', 'text-[clamp(2.5rem,min(8vw,15.2svh),6.5rem)]'])}`}>
                <SplitWords text={shop.name} />
            </h1>
            <div className="mt-10 grid gap-10 lg:mt-14 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.9fr)] lg:items-start lg:gap-12">
                <div className="flex min-w-0 flex-col gap-6 lg:pb-14">
                    {shop.tagline && (
                        <p className="max-w-sm text-lg text-pretty sm:text-xl" data-hero-fade>
                            {shop.tagline}
                        </p>
                    )}
                    <Actions nav={nav} saleCount={saleCount} />
                </div>
                <div className={`grid gap-3 sm:gap-4 ${photos.length >= 3 ? 'grid-cols-3' : photos.length === 2 ? 'grid-cols-2' : 'grid-cols-1'}`}>
                    {photos.map((pick, index) => (
                        <HeroPhoto
                            key={pick.key}
                            pick={pick}
                            nav={nav}
                            eager
                            className={`relative aspect-[3/4] ${index === 0 ? 'lg:translate-y-8' : ''} ${index === 2 ? 'lg:translate-y-16' : ''}`}
                            sizes={photos.length >= 3 ? '(min-width: 1024px) 20vw, 32vw' : '(min-width: 1024px) 40vw, 90vw'}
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
    const template = useTemplate();
    const { shop } = catalog;
    const [main, left, right] = photos;
    const sides = left && right;
    // Rounded templates frame the photo in an arch; sharp ones in a thin inset line (a jeweller's display card).
    const sharp = template.radius === '0px';
    // The arch is half the photo's width (40% of its 4:5 height), so its base keeps the template's own corners.
    const frame = sharp ? { outline: '1px solid var(--accent)', outlineOffset: 'clamp(4px, 1vw, 10px)' } : { borderRadius: '50% 50% var(--radius) var(--radius) / 40% 40% var(--radius) var(--radius)' };

    return (
        <section data-hero className="mx-auto max-w-7xl overflow-x-clip px-4 pt-14 text-center sm:px-6 sm:pt-20 lg:px-8">
            <div className="mx-auto flex max-w-4xl flex-col items-center gap-6">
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
                {left && right && <HeroPhoto pick={left} nav={nav} className="relative mb-[18%] aspect-[3/4]" sizes="(min-width: 1024px) 22vw, 28vw" drift={20} />}
                <HeroPhoto pick={main} nav={nav} eager className="relative aspect-[4/5]" style={frame} sizes="(min-width: 1024px) 34vw, 44vw" drift={10} />
                {left && right && <HeroPhoto pick={right} nav={nav} className="relative mb-[30%] aspect-[3/4]" sizes="(min-width: 1024px) 22vw, 28vw" drift={26} />}
            </div>
            {main.product && <Caption product={main.product} className="mx-auto mt-6 max-w-md justify-center" />}
        </section>
    );
}

/** Food, general shops: the name on a card in the shop's tint, set among photo tiles of what it sells. */
function MosaicHero({ catalog, nav, photos, saleCount }: HeroProps) {
    const { shop } = catalog;
    const [tall, top, bottom] = photos;

    const tile = (pick: HeroPick, className: string, sizes: string) => (
        <div className={`relative min-h-0 min-w-0 ${className}`}>
            <HeroPhoto pick={pick} nav={nav} eager className="absolute inset-0" sizes={sizes} drift={8} />
            {pick.product && (
                <span className="pointer-events-none absolute right-2.5 bottom-2.5 left-2.5 flex sm:right-3 sm:bottom-3 sm:left-3" data-hero-fade>
                    <span className="rounded-inner flex max-w-full min-w-0 items-baseline gap-x-2 bg-surface/92 px-3 py-1.5 text-xs font-medium text-ink shadow-sm backdrop-blur">
                        <span className="truncate">{pick.product.name}</span>
                        <span className="shrink-0 text-muted tabular-nums">{money(pick.product.price)}</span>
                    </span>
                </span>
            )}
        </div>
    );

    return (
        <section data-hero className="mx-auto max-w-7xl px-4 pt-5 sm:px-6 lg:px-8">
            <div className="grid grid-cols-2 gap-3 sm:gap-4 lg:h-[min(80vh,46rem)] lg:grid-cols-4 lg:grid-rows-2">
                <div className="rounded-theme col-span-2 flex min-w-0 flex-col gap-10 bg-tint p-6 sm:p-10 lg:row-span-2">
                    <div className="mt-auto flex flex-col gap-5">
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
                {tile(tall, 'aspect-[4/5] lg:row-span-2 lg:aspect-auto', '(min-width: 1024px) 24vw, 48vw')}
                <div className="grid min-h-0 min-w-0 gap-3 sm:gap-4 lg:row-span-2 lg:grid-rows-2">
                    {tile(top, 'aspect-[4/5] lg:aspect-auto', '(min-width: 1024px) 24vw, 48vw')}
                    {tile(bottom, 'hidden lg:block', '24vw')}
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
                    <div className="relative flex-1">
                        {photos.map((pick, index) => (
                            <Link
                                key={pick.key}
                                nav={nav}
                                to={pickLink(pick)}
                                tabIndex={index === selected ? 0 : -1}
                                aria-hidden={index !== selected}
                                className="stage-photo card focus-ring absolute inset-0 overflow-hidden"
                                data-on={index === selected || undefined}
                            >
                                <ProductPhoto product={pick.photo} eager={index === 0} sizes="(min-width: 1024px) 50vw, 100vw" />
                            </Link>
                        ))}
                        <span className="pointer-events-none absolute top-4 left-4 flex flex-wrap gap-2">
                            {current.product?.rank === 1 && <span className="badge bg-accent text-accent-ink">{t('Bestseller')}</span>}
                        </span>
                    </div>
                    <div className="flex flex-wrap items-end justify-between gap-x-4 gap-y-3 border-t border-line bg-surface/80 p-4 backdrop-blur sm:p-5">
                        <div className="flex min-w-[9rem] flex-1 flex-col gap-1" aria-live="polite">
                            <Link nav={nav} to={pickLink(current)} className="focus-ring rounded font-semibold text-pretty hover:underline">
                                {current.product?.name ?? t('All products')}
                            </Link>
                            {current.product && <Price product={current.product} />}
                        </div>
                        {photos.length > 1 && (
                            <div className="flex shrink-0 gap-2" role="group" aria-label={t('Featured')}>
                                {photos.map((pick, index) => (
                                    <button
                                        key={pick.key}
                                        type="button"
                                        onClick={() => setSelected(index)}
                                        aria-pressed={index === selected}
                                        aria-label={t('Show :name', { name: pick.photo.name })}
                                        className={`press focus-ring size-12 overflow-hidden rounded-[calc(var(--radius)*0.6)] bg-tint ring-2 ring-offset-2 ring-offset-surface sm:size-14 ${index === selected ? 'ring-accent' : 'ring-transparent opacity-70 hover:opacity-100'}`}
                                    >
                                        <ProductPhoto product={pick.photo} sizes="56px" plain />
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
 * Categories as photo tiles under their names: a grid of a few, a slider of many. The slider ends with a tile that opens
 * all of them; a shop without photos gets a compact grid of names instead of empty tiles.
 */
function CategoryTiles({ catalog, nav }: { catalog: Catalog; nav: Nav }) {
    const t = useT();
    const covers = useCategoryCovers(catalog);
    const slides = covers.length > TILES_IN_GRID;
    const openAll = () => nav.open('categories');
    const allLabel = t('All categories (:count)', { count: covers.length });
    const heading = slides ? <Heading title={t('Shop by category')} nav={nav} onLink={openAll} linkLabel={t('All (:count)', { count: covers.length })} /> : <Heading title={t('Shop by category')} nav={nav} to="shop" linkLabel={t('All products')} />;

    if (covers.every(({ cover }) => cover === null)) {
        const shown = covers.length > NAMES_IN_GRID + 1 ? covers.slice(0, NAMES_IN_GRID) : covers;
        const box = 'press focus-ring rounded-theme flex h-full min-h-24 w-full flex-col justify-between gap-4 border border-line bg-surface p-4 text-left hover:border-ink/40 sm:min-h-28 sm:p-5';

        return (
            <Section>
                {heading}
                <ul className="grid grid-cols-2 gap-3 sm:gap-4 md:grid-cols-4">
                    {shown.map(({ name, count }) => (
                        <li key={name} className="min-w-0">
                            <Link nav={nav} to={categoryLink(name)} className={box}>
                                <span className="display text-[0.95rem] leading-tight [overflow-wrap:break-word] sm:text-lg">{name}</span>
                                <span className="text-xs text-muted sm:text-sm">{t(':count items', { count })}</span>
                            </Link>
                        </li>
                    ))}
                    {shown.length < covers.length && (
                        <li className="min-w-0">
                            <button type="button" onClick={openAll} className={`${box} bg-tint!`}>
                                <LayoutGrid className="size-5" aria-hidden="true" />
                                <span className="text-sm font-semibold">{allLabel}</span>
                            </button>
                        </li>
                    )}
                </ul>
            </Section>
        );
    }

    const shown = covers.length > TILES_IN_ROW + 1 ? covers.slice(0, TILES_IN_ROW) : covers;
    // Sliding, the widths leave part of the next tile in view, so it is plain there are more.
    const item = slides ? 'w-[44%] shrink-0 snap-start sm:w-[30%] lg:w-[23%]' : 'min-w-0';
    const tile = 'card focus-ring rounded-theme group relative block aspect-[4/5] w-full overflow-hidden bg-tint';
    const title = 'display text-[0.9rem] leading-tight text-pretty [overflow-wrap:break-word] min-[400px]:text-base sm:text-[clamp(1rem,1.5vw,1.375rem)]';

    const tiles = [
        ...shown.map(({ name, count, cover }) => (
            <li key={name} className={item}>
                <Link nav={nav} to={categoryLink(name)} className={tile}>
                    {cover ? <ProductPhoto product={cover} sizes="(min-width: 1024px) 24vw, 48vw" plain /> : <CategoryInitial name={name} className="absolute inset-0 pb-10 text-[clamp(3rem,8vw,6rem)]" />}
                    {cover && <span className="absolute inset-0 bg-gradient-to-t from-black/70 via-black/20 via-35% to-transparent to-70%" aria-hidden="true" />}
                    <span className={`absolute inset-x-0 bottom-0 flex min-w-0 flex-col gap-1 p-3 sm:p-5 ${cover ? 'text-white' : 'text-ink'}`}>
                        <span className={title}>{name}</span>
                        <span className="text-xs opacity-85 sm:text-sm">{t(':count items', { count })}</span>
                    </span>
                </Link>
            </li>
        )),
        ...(shown.length < covers.length
            ? [
                  <li key="*" className={item}>
                      <button type="button" onClick={openAll} className={`press ${tile} flex! flex-col justify-end gap-2 p-3 text-left sm:p-5`}>
                          <LayoutGrid className="size-6" aria-hidden="true" />
                          <span className={title}>{allLabel}</span>
                      </button>
                  </li>,
              ]
            : []),
    ];

    return (
        <Section>
            {heading}
            {slides ? <Slider label={t('Categories')}>{tiles}</Slider> : <ul className={`grid grid-cols-2 gap-3 sm:gap-4 ${covers.length === 3 ? 'md:grid-cols-3' : covers.length === 2 ? '' : 'md:grid-cols-4'}`}>{tiles}</ul>}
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
            <ul ref={list} className="border-b border-line">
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
                            {!follows && cover?.image && (
                                <span className="photo size-12 shrink-0 overflow-hidden bg-tint sm:size-16" style={{ aspectRatio: '1 / 1' }}>
                                    <ProductPhoto product={cover} sizes="64px" plain />
                                </span>
                            )}
                            <span className="index-name display min-w-0 flex-1 text-[clamp(1.2rem,5.5vw,4.25rem)] leading-[1.08] text-pretty [overflow-wrap:break-word]">{name}</span>
                            <span className="shrink-0 text-sm text-muted tabular-nums">{count}</span>
                        </Link>
                    </li>
                ))}
            </ul>
            {follows && (
                <div ref={preview} className="index-preview pointer-events-none fixed top-0 left-0 z-30 w-56 xl:w-64" data-open={(hovered !== null && covers[hovered]?.cover?.image) || undefined} aria-hidden="true">
                    <div className="photo relative overflow-hidden bg-tint shadow-2xl" style={{ aspectRatio: '3 / 4' }}>
                        {covers.map(({ name, cover }, index) =>
                            cover?.image ? (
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
    const template = useTemplate();

    return (
        <section className="mx-auto max-w-7xl px-4 pt-20 sm:px-6 sm:pt-28 lg:px-8">
            <div className="grid items-center gap-8 md:grid-cols-2 md:gap-14">
                <Link nav={nav} to={`p/${product.slug}`} className="card focus-ring rounded-theme relative block aspect-[4/5] overflow-hidden bg-tint lg:aspect-square">
                    <span className="absolute inset-x-0 -inset-y-[10%] block" data-parallax="16">
                        <ProductPhoto product={product} sizes="(min-width: 768px) 46vw, 92vw" />
                    </span>
                </Link>
                <div className="flex min-w-0 flex-col gap-6">
                    <p className="text-sm text-muted">{t('Just in')}</p>
                    <h2 className="display wrap-any text-[clamp(2rem,min(5vw,9.5svh),4rem)] leading-[1.08]">
                        <KeepHyphens text={product.name} />
                    </h2>
                    <Price product={product} large />
                    {(product.sizes.length > 0 || product.colors.length > 0) && <p className="text-pretty text-muted">{[...product.sizes.slice(0, 6), ...product.colors.slice(0, 4)].join(', ')}</p>}
                    <Link nav={nav} to={`p/${product.slug}`} className={ctaClasses(template.ctaStyle)}>
                        {t('View product')}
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
                <h2 id="about-title" className="text-sm text-muted">
                    {t('About us')}
                </h2>
                <p className={`wrap-any text-pretty whitespace-pre-line ${short ? 'display text-[clamp(1.6rem,min(3.4vw,6.5svh),2.75rem)] leading-[1.18]' : 'max-w-3xl text-[1.15rem] leading-relaxed text-muted'}`}>
                    {text}
                </p>
            </div>
        </section>
    );
}
