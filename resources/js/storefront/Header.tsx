import { ChevronDown, ChevronRight, Heart, Menu, Moon, Search as SearchIcon, ShoppingBag, Sun } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { type Lang, useT } from './i18n';
import { Link, type Router } from './router';
import { bag, saved, useStore } from './store';
import type { Catalog, Channel, Product } from './types';
import { useTemplate, type MenuSide } from './themes';
import { ChannelIcon, FoldButton, ModeChoice, ProductPhoto, Sheet, ShopMark, useFold, type Mode } from './ui';

const CHANNELS: Channel[] = ['instagram', 'messenger', 'whatsapp'];

/** The phone menu shows this many categories at first, so what comes after them stays within reach. */
const MENU_CATEGORIES = 8;

/** With more categories than this, they take the whole Products panel (its photo makes room). */
const PANEL_WITH_PHOTO = 24;

/** The links every shop has (and the ones it has something for): all, new, bestsellers, sale. */
function shopLinks(catalog: Catalog, t: (key: string) => string): { label: string; to: string; count?: number; sale?: boolean }[] {
    const onSale = catalog.products.filter((product) => product.regularPrice !== null).length;
    const hasBestsellers = catalog.products.some((product) => product.rank !== null);

    return [
        { label: t('All products'), to: 'shop', count: catalog.products.length },
        { label: t('New in'), to: 'shop?sort=new' },
        ...(hasBestsellers ? [{ label: t('Bestsellers'), to: 'shop' }] : []),
        ...(onSale > 0 ? [{ label: t('On sale'), to: 'shop?sale=1', count: onSale, sale: true }] : []),
    ];
}

/**
 * The top bar, in the owner's style (Look → nav):
 * - mega: Products opens a panel with every category on hover (like big fashion stores), and Sale beside it;
 * - centered: the shop's name in the middle, the menu button on every screen.
 * Then search, saved, bag and language. On phones a menu button opens the same in a drawer (Look → menu: from the
 * left, the right or the top).
 */
export function Header({ catalog, router, lang, onLang, dark, onMode }: { catalog: Catalog; router: Router; lang: Lang; onLang: (lang: Lang) => void; dark: boolean; onMode: (mode: Mode) => void }) {
    const t = useT();
    const lines = useStore(bag);
    const savedIds = useStore(saved);
    const count = lines.reduce((sum, line) => sum + line.qty, 0);
    const scrolled = useScrolled();
    const [panel, setPanel] = useState(false);
    const openTimer = useRef<number | undefined>(undefined);
    const closeTimer = useRef<number | undefined>(undefined);
    const trigger = useRef<HTMLButtonElement>(null);
    const hasSale = catalog.products.some((product) => product.regularPrice !== null);
    const { nav: style = 'mega', menu: side = 'left' } = useTemplate();
    const centered = style === 'centered';
    const onSalePage = router.path === 'shop' && new URLSearchParams(router.search).get('sale') === '1';

    // Hover intent: a pointer crossing the bar on its way somewhere else does not flash the panel open.
    const openSoon = () => {
        window.clearTimeout(closeTimer.current);
        openTimer.current = window.setTimeout(() => setPanel(true), 110);
    };
    const closeSoon = () => {
        window.clearTimeout(openTimer.current);
        closeTimer.current = window.setTimeout(() => setPanel(false), 160);
    };

    // Any navigation (a link in it was followed, Back) closes it.
    useEffect(() => setPanel(false), [router.path, router.search]);

    useEffect(() => {
        if (!panel) {
            return;
        }

        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                setPanel(false);
                trigger.current?.focus();
            }
        };
        document.addEventListener('keydown', onKey);

        return () => document.removeEventListener('keydown', onKey);
    }, [panel]);

    useEffect(
        () => () => {
            window.clearTimeout(openTimer.current);
            window.clearTimeout(closeTimer.current);
        },
        [],
    );

    return (
        <>
            <header
                className="header sticky top-0 z-40 bg-bg/85 backdrop-blur-xl backdrop-saturate-150"
                data-scrolled={scrolled || panel || undefined}
                onMouseLeave={closeSoon}
                onBlur={(event) => !event.currentTarget.contains(event.relatedTarget as Node | null) && setPanel(false)}
            >
                <div className={`mx-auto h-16 max-w-7xl items-center gap-1 px-4 sm:px-6 lg:gap-2 lg:px-8 ${centered ? 'grid grid-cols-[1fr_auto_1fr]' : 'flex'}`}>
                    {centered ? (
                        <>
                            <div className="flex items-center">
                                <IconButton label={t('Menu')} onClick={() => router.nav.open('menu')} className="-ml-2">
                                    <Menu className="size-5" />
                                </IconButton>
                                <span className="hidden sm:block">
                                    <IconButton label={t('Search')} onClick={() => router.nav.open('search')}>
                                        <SearchIcon className="size-5" />
                                    </IconButton>
                                </span>
                            </div>
                            <Link nav={router.nav} to="" className="press focus-ring display max-w-[50vw] min-w-0 truncate rounded text-center text-xl sm:text-2xl">
                                <ShopMark shop={catalog.shop} className="mx-auto h-9 sm:h-10 sm:max-w-[12rem]!" />
                            </Link>
                        </>
                    ) : (
                        <>
                            <IconButton label={t('Menu')} onClick={() => router.nav.open('menu')} className="-ml-2 lg:hidden">
                                <Menu className="size-5" />
                            </IconButton>
                            <Link nav={router.nav} to="" className="press focus-ring display min-w-0 truncate rounded text-xl sm:text-2xl">
                                <ShopMark shop={catalog.shop} className="h-9 sm:h-10 sm:max-w-[12rem]!" />
                            </Link>
                        </>
                    )}

                    {style === 'mega' && (
                        <nav className="ml-8 hidden h-16 items-stretch lg:flex" aria-label={t('Shop')}>
                            <button
                                ref={trigger}
                                type="button"
                                onMouseEnter={openSoon}
                                onClick={() => setPanel((open) => !open)}
                                aria-expanded={panel}
                                aria-controls="shop-panel"
                                className="nav-item focus-ring flex items-center gap-1 px-3.5 text-[0.95rem] font-semibold"
                                data-active={panel || (router.path === 'shop' && !onSalePage) || undefined}
                            >
                                {t('Products')}
                                <ChevronDown className={`size-4 transition-transform duration-200 ${panel ? 'rotate-180' : ''}`} aria-hidden="true" />
                            </button>
                            {/* New in, bestsellers and the categories are all in the Products panel; only Sale stands out on its own. */}
                            {hasSale && (
                                <Link nav={router.nav} to="shop?sale=1" className="nav-item focus-ring flex items-center px-3.5 text-[0.95rem] font-semibold text-sale" data-active={onSalePage || undefined} onMouseEnter={closeSoon}>
                                    {t('On sale')}
                                </Link>
                            )}
                        </nav>
                    )}

                    <div className={`flex shrink-0 items-center ${centered ? 'justify-end' : 'ml-auto'}`}>
                        {!centered && (
                            <IconButton label={t('Search')} onClick={() => router.nav.open('search')}>
                                <SearchIcon className="size-5" />
                            </IconButton>
                        )}
                        {centered && (
                            <span className="sm:hidden">
                                <IconButton label={t('Search')} onClick={() => router.nav.open('search')}>
                                    <SearchIcon className="size-5" />
                                </IconButton>
                            </span>
                        )}
                        <Link nav={router.nav} to="saved" label={savedIds.length > 0 ? `${t('Saved')} (${savedIds.length})` : t('Saved')} className="press focus-ring relative flex size-10 items-center justify-center rounded-full text-ink hover:bg-tint">
                            <Heart className="size-5" />
                            {savedIds.length > 0 && <span className="absolute top-2 right-2 size-2 rounded-full bg-sale ring-2 ring-bg" aria-hidden="true" />}
                        </Link>
                        <IconButton label={count > 0 ? t('Bag (:count)', { count }) : t('Bag')} onClick={() => router.nav.open('bag')}>
                            <ShoppingBag className="size-5" />
                            {count > 0 && (
                                <span key={count} className="bump absolute -top-0.5 -right-0.5 flex h-5 min-w-5 items-center justify-center rounded-full bg-accent px-1 text-[0.7rem] font-semibold text-accent-ink tabular-nums" aria-hidden="true">
                                    {count > 99 ? '99+' : count}
                                </span>
                            )}
                        </IconButton>
                        {/* On phones it is in the menu, with the language: the bar has no room beside the shop's name. */}
                        <span className="hidden sm:block">
                            <IconButton label={dark ? t('Switch to light mode') : t('Switch to dark mode')} onClick={() => onMode(dark ? 'light' : 'dark')}>
                                {dark ? <Sun className="size-5" /> : <Moon className="size-5" />}
                            </IconButton>
                        </span>
                        <button
                            type="button"
                            onClick={() => onLang(lang === 'ka' ? 'en' : 'ka')}
                            className="press focus-ring ml-0.5 hidden h-10 w-12 rounded-full text-sm font-semibold text-muted hover:bg-tint hover:text-ink sm:block"
                            aria-label={t('Language')}
                        >
                            {lang === 'ka' ? 'EN' : 'ქარ'}
                        </button>
                    </div>
                </div>

                {style === 'mega' && <ShopPanel catalog={catalog} router={router} open={panel} onEnter={() => window.clearTimeout(closeTimer.current)} />}
            </header>

            {/* The page dims under the open panel; moving onto it closes the panel. */}
            {style === 'mega' && <div className="mega-scrim fixed inset-0 top-16 z-30 hidden bg-black/25 lg:block" data-open={panel} onMouseEnter={closeSoon} onClick={() => setPanel(false)} aria-hidden="true" />}

            <MobileMenu catalog={catalog} router={router} lang={lang} onLang={onLang} side={side} dark={dark} onMode={onMode} />
        </>
    );
}

/** The panel under Products: the shop's own links, every category in columns, and something new with its photo. */
function ShopPanel({ catalog, router, open, onEnter }: { catalog: Catalog; router: Router; open: boolean; onEnter: () => void }) {
    const t = useT();
    const many = catalog.categories.length > PANEL_WITH_PHOTO;
    const newest = useMemo(() => newestWithPhoto(catalog.products), [catalog.products]);
    const featured = many ? undefined : newest;
    const columns = many ? 'columns-3 xl:columns-4' : catalog.categories.length > 12 ? 'columns-3' : catalog.categories.length > 5 ? 'columns-2' : '';

    return (
        <div id="shop-panel" className="mega-panel absolute inset-x-0 top-full hidden border-b border-line bg-surface shadow-[0_24px_48px_-24px_rgb(0_0_0/0.25)] lg:block" data-open={open} inert={!open} onMouseEnter={onEnter}>
            <div className={`mx-auto grid max-h-[calc(100dvh-4rem)] max-w-7xl gap-10 px-8 pt-8 ${featured ? 'grid-cols-[12rem_minmax(0,1fr)_16rem]' : 'grid-cols-[12rem_minmax(0,1fr)]'}`}>
                <div className="pb-10">
                    <PanelHeading>{t('Shop')}</PanelHeading>
                    <ul className="flex flex-col gap-1">
                        {shopLinks(catalog, t).map((link) => (
                            <li key={link.to + link.label}>
                                <Link nav={router.nav} to={link.to} className={`focus-ring flex items-baseline gap-2 rounded py-1 text-[1.05rem] font-semibold hover:underline ${link.sale ? 'text-sale' : ''}`}>
                                    {link.label}
                                    {link.count !== undefined && <span className="text-xs font-normal text-muted tabular-nums">{link.count}</span>}
                                </Link>
                            </li>
                        ))}
                    </ul>
                </div>

                <div className="flex min-h-0 min-w-0 flex-col">
                    <PanelHeading>{t('Categories')}</PanelHeading>
                    {catalog.categories.length > 0 ? (
                        <div className="scroll-fade -ml-2 max-h-[30rem] min-h-0 overflow-y-auto overscroll-contain pr-3 pb-10 pl-2">
                        <ul className={`gap-x-8 ${columns}`}>
                            {catalog.categories.map((category) => (
                                <li key={category.name} className="break-inside-avoid">
                                    <Link nav={router.nav} to={`shop?c=${encodeURIComponent(category.name)}`} className="focus-ring group block rounded py-1.5 text-[0.95rem] leading-snug text-muted hover:text-ink">
                                        {/* The count follows the name's last word, also when the name takes two lines. */}
                                        <span className="group-hover:underline [overflow-wrap:break-word]">{category.name}</span>
                                        <span className="ml-1.5 text-xs whitespace-nowrap tabular-nums opacity-70">{category.count}</span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                        </div>
                    ) : (
                        <p className="text-sm text-muted">{t('All products')}</p>
                    )}
                </div>

                {featured && (
                    <Link nav={router.nav} to={`p/${featured.slug}`} className="card focus-ring rounded-theme group mb-10 block">
                        <span className="rounded-theme block aspect-[4/3] overflow-hidden bg-tint">
                            <ProductPhoto product={featured} sizes="256px" />
                        </span>
                        <span className="mt-3 block text-sm text-muted">{t('New in')}</span>
                        <span className="mt-0.5 block truncate text-[0.95rem] font-semibold group-hover:underline">{featured.name}</span>
                    </Link>
                )}
            </div>
        </div>
    );
}

/**
 * Everything the top bar holds, in a drawer from the side the owner picked. From the top on a wide screen it lays the
 * same out in three columns, like the Products panel.
 */
function MobileMenu({ catalog, router, lang, onLang, side, dark, onMode }: { catalog: Catalog; router: Router; lang: Lang; onLang: (lang: Lang) => void; side: MenuSide; dark: boolean; onMode: (mode: Mode) => void }) {
    const t = useT();
    const savedIds = useStore(saved);
    const channels = CHANNELS.filter((channel) => catalog.contacts[channel]);
    const wide = side === 'top';
    // From the top on a wide screen there is room for all of them; a phone shows the first few.
    const categories = useFold(catalog.categories, MENU_CATEGORIES);

    return (
        <Sheet open={router.overlay === 'menu'} onClose={() => router.nav.close()} title={catalog.shop.name} placement={side}>
            <div className={wide ? 'mx-auto grid w-full max-w-7xl gap-8 px-5 py-5 lg:grid-cols-[15rem_minmax(0,1fr)_14rem] lg:gap-12 lg:px-8 lg:py-8' : 'flex flex-col gap-7 px-5 py-5'}>
                <ul className="flex flex-col">
                    {shopLinks(catalog, t).map((link) => (
                        <li key={link.to + link.label}>
                            <Link nav={router.nav} to={link.to} className={`press focus-ring flex min-h-12 items-center justify-between gap-3 rounded-lg text-xl font-semibold ${wide ? 'lg:min-h-11 lg:text-lg' : ''} ${link.sale ? 'text-sale' : ''}`}>
                                <span>{link.label}</span>
                                {link.count !== undefined && <span className="text-sm font-normal text-muted tabular-nums">{link.count}</span>}
                            </Link>
                        </li>
                    ))}
                </ul>

                {catalog.categories.length > 0 && (
                    <div>
                        <PanelHeading>{t('Categories')}</PanelHeading>
                        <ul className={`-mx-2 ${wide && catalog.categories.length > 6 ? `flex flex-col lg:block lg:gap-x-8 ${catalog.categories.length > 14 ? 'lg:columns-2 xl:columns-3' : 'lg:columns-2'}` : 'flex flex-col'}`}>
                            {catalog.categories.map((category) => (
                                <li key={category.name} className={`break-inside-avoid ${categories.shown.includes(category) ? '' : wide ? 'hidden lg:block' : 'hidden'}`}>
                                    <Link nav={router.nav} to={`shop?c=${encodeURIComponent(category.name)}`} className={`press focus-ring flex min-h-12 items-center gap-3 rounded-lg px-2 text-[1.02rem] hover:bg-tint ${wide ? 'lg:min-h-10 lg:gap-2 lg:py-1 lg:text-[0.95rem] lg:leading-snug' : ''}`}>
                                        <span className={`min-w-0 [overflow-wrap:break-word] ${wide ? 'flex-1 lg:flex-none lg:shrink' : 'flex-1'}`}>{category.name}{wide && <span className="ml-1.5 hidden text-xs whitespace-nowrap text-muted tabular-nums lg:inline">{category.count}</span>}</span>
                                        <span className={`shrink-0 text-sm text-muted tabular-nums ${wide ? 'lg:hidden' : ''}`}>{category.count}</span>
                                        <ChevronRight className={`size-4 shrink-0 text-muted ${wide ? 'lg:hidden' : ''}`} aria-hidden="true" />
                                    </Link>
                                </li>
                            ))}
                        </ul>
                        {categories.folds && <FoldButton open={categories.open} onClick={categories.toggle} label={t('All categories (:count)', { count: catalog.categories.length })} className={wide ? 'lg:hidden' : ''} />}
                    </div>
                )}

                <div className={`flex flex-col gap-4 border-t border-line pt-6 ${wide ? 'lg:border-t-0 lg:pt-0' : ''}`}>
                    <Link nav={router.nav} to="saved" className="press focus-ring flex min-h-11 items-center gap-3 rounded-lg font-medium">
                        <Heart className="size-5" />
                        {t('Saved')}
                        {savedIds.length > 0 && <span className="text-sm text-muted tabular-nums">{savedIds.length}</span>}
                    </Link>
                    {channels.map((channel) => (
                        <a key={channel} href={catalog.contacts[channel]!.url} target="_blank" rel="noopener" className="press focus-ring flex min-h-11 items-center gap-3 rounded-lg text-muted hover:text-ink">
                            <ChannelIcon channel={channel} />
                            <span className="truncate">{catalog.contacts[channel]!.name}</span>
                        </a>
                    ))}
                    <div className="flex gap-1" role="group" aria-label={t('Language')}>
                        {(['ka', 'en'] as Lang[]).map((option) => (
                            <button
                                key={option}
                                type="button"
                                onClick={() => onLang(option)}
                                aria-pressed={lang === option}
                                className={`press focus-ring rounded-button h-10 px-4 text-sm font-medium ${lang === option ? 'bg-ink text-bg' : 'text-muted hover:bg-tint hover:text-ink'}`}
                            >
                                {option === 'ka' ? 'ქართული' : 'English'}
                            </button>
                        ))}
                    </div>
                    <ModeChoice dark={dark} onMode={onMode} />
                </div>
            </div>
        </Sheet>
    );
}

function PanelHeading({ children }: { children: ReactNode }) {
    return <p className="mb-3 text-sm text-muted">{children}</p>;
}

function IconButton({ label, onClick, children, className = '' }: { label: string; onClick: () => void; children: ReactNode; className?: string }) {
    return (
        <button type="button" onClick={onClick} aria-label={label} className={`press focus-ring relative flex size-10 shrink-0 items-center justify-center rounded-full text-ink hover:bg-tint ${className}`}>
            {children}
        </button>
    );
}

function newestWithPhoto(products: Product[]): Product | undefined {
    return [...products].filter((product) => product.image && product.available).sort((a, b) => b.addedAt.localeCompare(a.addedAt))[0];
}

/** Whether the page is scrolled at all (the header then shows its edge over the content under it). */
function useScrolled(): boolean {
    const [scrolled, setScrolled] = useState(false);

    useEffect(() => {
        let frame = 0;
        const onScroll = () => {
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(() => setScrolled(window.scrollY > 4));
        };

        onScroll();
        window.addEventListener('scroll', onScroll, { passive: true });

        return () => {
            cancelAnimationFrame(frame);
            window.removeEventListener('scroll', onScroll);
        };
    }, []);

    return scrolled;
}
