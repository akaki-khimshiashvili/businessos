import { MessageCircle, Plus, RotateCcw, Truck, Wallet, type LucideIcon } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Bag } from './Bag';
import { CategoriesSheet } from './Categories';
import { ShopTypeContext } from './fit';
import { loadFonts } from './fonts';
import { Header } from './Header';
import { readFilters, writeFilters, type Filters } from './filters';
import { Home } from './Home';
import { LangContext, setStoreCurrency, translate, usePaymentName, useT, type Lang } from './i18n';
import { Listing } from './Listing';
import { holdScroll, startSmoothScroll } from './motion';
import { ProductPage } from './ProductPage';
import { deliveryText } from './order';
import { withBundledPhotos } from './photos';
import { Link, useRouter, type Router } from './router';
import { Saved } from './Saved';
import { Search } from './Search';
import { toast } from './store';
import { applyTemplate, isDark, resolveTemplate, TemplateContext, TEMPLATES } from './themes';
import type { Catalog, Channel, PreviewPatch, StoreConfig } from './types';
import { ChannelIcon, EmptyState, ModeChoice, ShopMark, Toaster, type Mode } from './ui';

const CHANNELS: Channel[] = ['instagram', 'messenger', 'whatsapp'];

/** Kept per site (the app's own /s/{name} pages share one address); the page's first script reads the same key. */
const modeKey = (base: string) => `sf-theme:${base}`;

function readMode(base: string): Mode | null {
    try {
        const saved = localStorage.getItem(modeKey(base));

        return saved === 'light' || saved === 'dark' ? saved : null;
    } catch {
        return null;
    }
}

export function App({ snapshot, config }: { snapshot: Catalog; config: StoreConfig }) {
    const [catalog, setCatalog] = useState(() => withBundledPhotos(snapshot, config.photos));
    const [closed, setClosed] = useState(config.closed);
    const [patch, setPatch] = useState<PreviewPatch>({});
    const [lang, setLang] = useState<Lang>(() => {
        const saved = localStorage.getItem('store-lang');

        return saved === 'en' || saved === 'ka' ? saved : snapshot.shop.isGeorgian === false ? 'en' : 'ka';
    });
    const [dark, setDark] = useState(() => window.matchMedia('(prefers-color-scheme: dark)').matches);
    // The buyer's own light or dark (null: as the shop set it). Never kept in the owner's preview.
    const [mode, setMode] = useState<Mode | null>(() => (config.preview ? null : readMode(config.base)));
    const router = useRouter(config.base);
    setStoreCurrency(catalog.shop.currency);

    // The live catalog: prices and stock as they are now (the page itself carries the one from publishing time, so it
    // draws at once; this only swaps in fresher numbers). Read again when the buyer comes back to the tab later.
    useEffect(() => {
        if (config.preview) {
            return;
        }

        let loadedAt = 0;
        const load = () => {
            loadedAt = Date.now();
            fetch(config.api, { headers: { Accept: 'application/json', 'ngrok-skip-browser-warning': '1' } })
                .then(async (response) => {
                    if (response.status === 404 || response.status === 410) {
                        setClosed(true);
                    } else if (response.ok) {
                        const fresh = withBundledPhotos((await response.json()) as Catalog, config.photos);
                        // Same catalog as on screen: keep the old object, so nothing re-draws.
                        setCatalog((current) => (current.updatedAt === fresh.updatedAt || JSON.stringify({ ...current, updatedAt: '' }) === JSON.stringify({ ...fresh, updatedAt: '' }) ? current : fresh));
                        setClosed(false);
                    }
                })
                .catch(() => {
                    // Unreachable for now: the saved catalog stays on screen.
                });
        };
        const onVisible = () => document.visibilityState === 'visible' && Date.now() - loadedAt > 60_000 && load();

        load();
        document.addEventListener('visibilitychange', onVisible);

        return () => document.removeEventListener('visibilitychange', onVisible);
    }, [config.api, config.preview, config.photos]);

    const overlayRef = useRef(router.overlay);
    overlayRef.current = router.overlay;

    // Inside the owner's Website page: unsaved changes arrive as messages from it.
    useEffect(() => {
        if (!config.preview) {
            return;
        }

        const onMessage = (event: MessageEvent) => {
            if (event.origin !== window.location.origin) {
                return;
            }

            if (event.data?.type === 'businessos:preview') {
                setPatch(event.data.patch as PreviewPatch);
            }

            // The editor opens the menu while the owner picks where it slides in from, and closes it after.
            if (event.data?.type === 'businessos:menu') {
                const open = overlayRef.current === 'menu';

                if (event.data.open && !open) {
                    router.nav.open('menu');
                } else if (!event.data.open && open) {
                    router.nav.close();
                }
            }
        };

        window.addEventListener('message', onMessage);
        window.parent?.postMessage({ type: 'businessos:ready' }, window.location.origin);

        return () => window.removeEventListener('message', onMessage);
    }, [config.preview, router.nav]);

    useEffect(() => {
        const query = window.matchMedia('(prefers-color-scheme: dark)');
        const onChange = () => setDark(query.matches);
        query.addEventListener('change', onChange);

        return () => query.removeEventListener('change', onChange);
    }, []);

    const shown = useMemo(() => inLanguage(withPatch(catalog, patch), lang), [catalog, patch, lang]);
    const template = useMemo(() => resolveTemplate(shown.template, shown.look), [shown.template, shown.look]);
    const darkPage = mode !== null ? mode === 'dark' : isDark(shown.look, dark);
    const chooseMode = useCallback(
        (next: Mode) => {
            setMode(next);

            if (!config.preview) {
                try {
                    localStorage.setItem(modeKey(config.base), next);
                } catch {
                    // Private mode or full: it still holds for this visit.
                }
            }
        },
        [config.base, config.preview],
    );
    // The owner switching the shop's setting in the preview shows it again, whatever was tapped there.
    useEffect(() => {
        if (config.preview) {
            setMode(null);
        }
    }, [config.preview, shown.look?.theme]);

    // The server already wrote the published look into the page; this follows the preview and light/dark changes.
    useEffect(() => applyTemplate(template, darkPage), [template, darkPage]);
    // A font picked in the preview: its stylesheet joins the page (the published page has the chosen ones already).
    useEffect(() => loadFonts([template.display, template.bodyFont]), [template.display, template.bodyFont]);

    useEffect(() => {
        document.documentElement.lang = lang;
        localStorage.setItem('store-lang', lang);
    }, [lang]);

    // Smooth wheel scrolling (not on touch screens, not when the buyer wants less motion).
    useEffect(() => startSmoothScroll(), []);

    // A panel is open: the page under it stays still (the reserved scrollbar space keeps the layout from shifting).
    useEffect(() => {
        const page = document.documentElement;

        // How wide the scrollbar's room is (from the body: clientWidth can leave the reserved room out): the page keeps that room while it is locked, and the dimming covers it.
        if (router.overlay !== null && !page.hasAttribute('data-locked')) {
            page.style.setProperty('--scrollbar', `${window.innerWidth - document.body.getBoundingClientRect().width}px`);
        }

        page.toggleAttribute('data-locked', router.overlay !== null);
        holdScroll(router.overlay !== null);

        // A message about the page under it would only cover the panel's buttons.
        if (router.overlay !== null) {
            toast.set(null);
        }
    }, [router.overlay]);

    const route = resolve(router);
    const product = route.name === 'product' ? shown.products.find((item) => item.id === route.id) : undefined;

    useEffect(() => {
        const t = (key: string) => translate(lang, key);
        const page = route.name === 'product' ? product?.name : route.name === 'saved' ? t('Saved') : route.name === 'shop' ? (readFilters(router.search).category ?? t('All products')) : null;
        document.title = page ? `${page} · ${shown.shop.name}` : shown.shop.name;
    }, [route.name, product, router.search, shown.shop.name, lang]);

    const filters = useMemo(() => readFilters(router.search), [router.search]);
    const setFilters = useCallback((next: Filters) => router.nav.go(`shop${writeFilters(next)}`, { replace: true, keepScroll: true }), [router.nav]);

    return (
        <TemplateContext.Provider value={template}>
        <LangContext.Provider value={lang}>
        <ShopTypeContext.Provider value={shown.shop.type}>
            <a href="#main" className="skip-link">
                {translate(lang, 'Skip to content')}
            </a>
            <div className="flex min-h-dvh flex-col">
                <Header catalog={shown} router={router} lang={lang} onLang={setLang} dark={darkPage} onMode={chooseMode} />
                <main id="main" className="flex-1">
                    {closed ? (
                        <Closed catalog={shown} />
                    ) : route.name === 'home' ? (
                        <Home catalog={shown} router={router} />
                    ) : route.name === 'shop' ? (
                        <Listing catalog={shown} filters={filters} onFilters={setFilters} router={router} />
                    ) : route.name === 'product' ? (
                        <ProductPage catalog={shown} product={product} router={router} />
                    ) : route.name === 'saved' ? (
                        <Saved catalog={shown} router={router} />
                    ) : (
                        <NotFound router={router} />
                    )}
                </main>
                <Footer catalog={shown} router={router} lang={lang} onLang={setLang} dark={darkPage} onMode={chooseMode} />
            </div>
            {!closed && (
                <>
                    <Bag catalog={shown} router={router} />
                    <Search catalog={shown} router={router} />
                    <CategoriesSheet catalog={shown} router={router} />
                </>
            )}
            <Toaster />
        </ShopTypeContext.Provider>
        </LangContext.Provider>
        </TemplateContext.Provider>
    );
}

type Route = { name: 'home' | 'shop' | 'saved' | 'missing' } | { name: 'product'; id: number };

function resolve(router: Router): Route {
    if (router.path === '') {
        // Links shared from the first version of the site put filters on the home address.
        return router.search.length > 1 ? { name: 'shop' } : { name: 'home' };
    }

    if (router.path === 'shop') {
        return { name: 'shop' };
    }

    if (router.path === 'saved') {
        return { name: 'saved' };
    }

    const slug = router.path.match(/^p\/(\d+)/)?.[1];

    return slug ? { name: 'product', id: Number.parseInt(slug, 10) } : { name: 'missing' };
}

/**
 * The owner's unsaved changes on top of the catalog (preview only).
 */
/**
 * The catalog in the buyer's language: on the English version, products and categories carry their English names
 * where the shop has them. Every page reads names from here, so filters and links stay consistent within a language.
 */
function inLanguage(catalog: Catalog, lang: Lang): Catalog {
    if (lang !== 'en') {
        return catalog;
    }

    return {
        ...catalog,
        categories: catalog.categories.map((category) => ({ ...category, name: category.nameEn || category.name })),
        products: catalog.products.map((product) =>
            product.nameEn || product.categoryEn
                ? { ...product, name: product.nameEn || product.name, otherName: product.name, category: product.category !== null ? product.categoryEn || product.category : null }
                : product,
        ),
    };
}

function withPatch(catalog: Catalog, patch: PreviewPatch): Catalog {
    if (Object.keys(patch).length === 0) {
        return catalog;
    }

    const showSoldOut = patch.showSoldOut ?? catalog.shop.showSoldOut;
    const products = showSoldOut ? catalog.products : catalog.products.filter((product) => product.available);
    const counts = new Map<string, number>();
    products.forEach((product) => product.category && counts.set(product.category, (counts.get(product.category) ?? 0) + 1));

    return {
        ...catalog,
        template: patch.template && TEMPLATES[patch.template] ? patch.template : catalog.template,
        look: patch.look !== undefined ? patch.look : catalog.look,
        heroPhotos: patch.heroPhotos !== undefined ? patch.heroPhotos : catalog.heroPhotos,
        shop: {
            ...catalog.shop,
            tagline: patch.tagline !== undefined ? patch.tagline.trim() || null : catalog.shop.tagline,
            logo: patch.logo !== undefined ? patch.logo : catalog.shop.logo,
            about: patch.about !== undefined ? patch.about.trim() || null : catalog.shop.about,
            showSoldOut,
        },
        contacts: {
            instagram: patch.contacts?.instagram === false ? null : catalog.contacts.instagram,
            messenger: patch.contacts?.messenger === false ? null : catalog.contacts.messenger,
            whatsapp: patch.contacts?.whatsapp === false ? null : catalog.contacts.whatsapp,
        },
        // Same shelves in the same order as the server sent them, recounted (hiding sold-out items can empty one).
        categories: catalog.categories.filter((category) => counts.has(category.name)).map((category) => ({ ...category, count: counts.get(category.name) ?? 0 })),
        products,
    };
}

function Footer({ catalog, router, lang, onLang, dark, onMode }: { catalog: Catalog; router: Router; lang: Lang; onLang: (lang: Lang) => void; dark: boolean; onMode: (mode: Mode) => void }) {
    const t = useT();
    const { shop } = catalog;
    const channels = CHANNELS.filter((channel) => catalog.contacts[channel]);

    return (
        <footer className="mt-24 border-t border-line bg-surface">
            <ShopPromises catalog={catalog} />
            <ShopFaq shop={catalog.shop} />
            <div className="mx-auto grid max-w-7xl gap-10 px-4 py-14 sm:px-6 md:grid-cols-3 lg:grid-cols-[1.6fr_1fr_1fr] lg:px-8">
                <div className="flex min-w-0 flex-col gap-3">
                    <p className="display wrap-any text-2xl">
                        <ShopMark shop={shop} className="h-12 max-w-[14rem]!" />
                    </p>
                    {shop.tagline && <p className="max-w-sm text-[0.95rem] text-pretty text-muted">{shop.tagline}</p>}
                    {shop.city && <p className="text-sm text-muted">{shop.city}</p>}
                </div>

                {catalog.categories.length > 0 && (
                    <nav className="flex min-w-0 flex-col gap-2.5" aria-label={t('Categories')}>
                        <p className="font-semibold">{t('Shop')}</p>
                        <Link nav={router.nav} to="shop" className="focus-ring w-fit rounded text-[0.95rem] text-muted hover:text-ink">
                            {t('All products')}
                        </Link>
                        {catalog.categories.slice(0, 8).map((category) => (
                            <Link key={category.name} nav={router.nav} to={`shop?c=${encodeURIComponent(category.name)}`} className="focus-ring wrap-any w-fit rounded text-[0.95rem] text-muted hover:text-ink">
                                {category.name}
                            </Link>
                        ))}
                        {catalog.categories.length > 8 && (
                            <button type="button" onClick={() => router.nav.open('categories')} className="press focus-ring w-fit rounded text-left text-[0.95rem] font-semibold underline-offset-4 hover:underline">
                                {t('All categories (:count)', { count: catalog.categories.length })}
                            </button>
                        )}
                    </nav>
                )}

                <div className="flex min-w-0 flex-col gap-3">
                    {channels.length > 0 && (
                        <>
                            <p className="font-semibold">{t('Write to us')}</p>
                            {channels.map((channel) => (
                                <a key={channel} href={catalog.contacts[channel]!.url} target="_blank" rel="noopener" className="press focus-ring flex w-fit max-w-full items-center gap-3 rounded text-muted hover:text-ink">
                                    <ChannelIcon channel={channel} />
                                    <span className="truncate">{catalog.contacts[channel]!.name}</span>
                                </a>
                            ))}
                        </>
                    )}
                    <div className="mt-3 flex gap-1" role="group" aria-label={t('Language')}>
                        {(['ka', 'en'] as Lang[]).map((option) => (
                            <button
                                key={option}
                                type="button"
                                onClick={() => onLang(option)}
                                aria-pressed={lang === option}
                                className={`press focus-ring rounded-button h-9 px-3.5 text-sm font-medium ${lang === option ? 'bg-ink text-bg' : 'text-muted hover:bg-tint hover:text-ink'}`}
                            >
                                {option === 'ka' ? 'ქართული' : 'English'}
                            </button>
                        ))}
                    </div>
                    <ModeChoice dark={dark} onMode={onMode} />
                </div>
            </div>
            <div className="border-t border-line">
                <p className="mx-auto flex max-w-7xl flex-wrap justify-between gap-x-6 gap-y-1 px-4 py-6 text-sm text-muted sm:px-6 lg:px-8">
                    <span>
                        © {new Date().getFullYear()} {shop.name}
                    </span>
                    <span>{translate('en', 'Made with BusinessOS')}</span>
                </p>
            </div>
        </footer>
    );
}

/** What every buyer wants to know before ordering, in one row: delivery, payment, returns, how to order. */
function ShopPromises({ catalog }: { catalog: Catalog }) {
    const t = useT();
    const payment = usePaymentName(catalog.shop.paymentLabels);
    const { shop } = catalog;
    const items: { icon: LucideIcon; title: string; text: string }[] = [
        { icon: Truck, title: t('Delivery'), text: deliveryText(shop, t) },
        ...(shop.paymentMethods.length > 0 ? [{ icon: Wallet, title: t('Payment'), text: shop.paymentMethods.map(payment).join(', ') }] : []),
        { icon: RotateCcw, title: t('Returns'), text: shop.acceptsReturns ? (shop.returnPolicy ?? t('Returns accepted')) : t('No returns') },
        { icon: MessageCircle, title: t('Easy ordering'), text: t('Add to bag and send the order in a chat') },
    ];

    return (
        <div className="border-b border-line">
            <ul className={`mx-auto grid max-w-7xl gap-x-8 gap-y-6 px-4 py-10 sm:grid-cols-2 sm:px-6 lg:px-8 ${items.length === 4 ? 'lg:grid-cols-4' : 'lg:grid-cols-3'}`} aria-label={t('How ordering works')}>
                {items.map(({ icon: Icon, title, text }) => (
                    <li key={title} className="flex min-w-0 items-start gap-3">
                        <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-tint text-accent">
                            <Icon className="size-5" strokeWidth={1.8} aria-hidden="true" />
                        </span>
                        <span className="flex min-w-0 flex-col gap-0.5">
                            <span className="text-sm font-semibold">{title}</span>
                            <span className="text-sm text-pretty whitespace-pre-line text-muted wrap-any">{text}</span>
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/**
 * The owner's answers to common questions, opening one by one. An answer written without a question shows as it is,
 * and so does the single text of a page saved before the questions were listed one by one.
 */
function ShopFaq({ shop }: { shop: Catalog['shop'] }) {
    const t = useT();
    const items = shop.faqItems ?? (shop.faq ? [{ question: '', answer: shop.faq }] : []);

    if (items.length === 0) {
        return null;
    }

    return (
        <section className="border-b border-line" aria-labelledby="shop-faq">
            <div className="mx-auto grid max-w-7xl gap-5 px-4 py-12 sm:px-6 md:grid-cols-[1fr_2fr] md:gap-12 lg:px-8">
                <h2 id="shop-faq" className="display text-2xl">
                    {t('Questions and answers')}
                </h2>
                <div className="divide-y divide-line border-y border-line">
                    {items.map(({ question, answer }, index) =>
                        question ? (
                            <details key={index} className="faq group">
                                <summary className="focus-ring flex min-h-12 cursor-pointer list-none items-center justify-between gap-4 py-3 text-[0.95rem] font-medium">
                                    <span className="min-w-0 text-pretty wrap-any">{question}</span>
                                    <Plus className="size-4.5 shrink-0 text-muted transition-transform duration-200 group-open:rotate-45" aria-hidden="true" />
                                </summary>
                                <p className="pb-4 text-[0.95rem] text-pretty whitespace-pre-line text-muted wrap-any">{answer}</p>
                            </details>
                        ) : (
                            <p key={index} className="py-4 text-[0.95rem] leading-relaxed text-pretty whitespace-pre-line text-muted wrap-any">
                                {answer}
                            </p>
                        ),
                    )}
                </div>
            </div>
        </section>
    );
}

function NotFound({ router }: { router: Router }) {
    const t = useT();

    return (
        <EmptyState
            title={t('Page not found')}
            text={t('The link may be old. Everything the shop has is one tap away.')}
            action={
                <Link nav={router.nav} to="shop" className="press focus-ring rounded-button flex h-12 items-center bg-accent px-6 font-semibold text-accent-ink">
                    {t('All products')}
                </Link>
            }
        />
    );
}

function Closed({ catalog }: { catalog: Catalog }) {
    const t = useT();
    const channels = CHANNELS.filter((channel) => catalog.contacts[channel]);

    return (
        <section className="mx-auto flex max-w-xl flex-col items-center gap-5 px-6 py-28 text-center">
            <h1 className="display text-4xl text-balance">{t('Closed for now')}</h1>
            <p className="text-pretty text-muted">{t('The shop is not taking orders on this website right now. Write to us directly.')}</p>
            <div className="flex flex-wrap justify-center gap-3">
                {channels.map((channel) => (
                    <a key={channel} href={catalog.contacts[channel]!.url} target="_blank" rel="noopener" className="press focus-ring rounded-button flex h-12 max-w-full items-center gap-2 border border-line px-5 font-medium">
                        <ChannelIcon channel={channel} />
                        <span className="truncate">{catalog.contacts[channel]!.name}</span>
                    </a>
                ))}
            </div>
        </section>
    );
}
