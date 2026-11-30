import { useCallback, useEffect, useMemo, useState, type MouseEvent, type ReactNode } from 'react';
import { readFilters, writeFilters, type Filters } from './filters';
import { LangContext, money, translate, useT, type Lang } from './i18n';
import { Listing } from './Listing';
import { ProductPage } from './ProductPage';
import { applyTemplate, TEMPLATES } from './themes';
import type { Catalog, Channel, PreviewPatch, StoreConfig } from './types';
import { ChannelIcon } from './ui';

export interface Router {
    /** The path inside the site ("" for the list, "p/2-kaba" for a product) and the query. */
    path: string;
    search: string;
    href: (to: string) => string;
    go: (to: string, options?: { replace?: boolean; keepScroll?: boolean }) => void;
}

const CHANNELS: Channel[] = ['instagram', 'messenger', 'whatsapp'];

export function App({ snapshot, config }: { snapshot: Catalog; config: StoreConfig }) {
    const [catalog, setCatalog] = useState(snapshot);
    const [closed, setClosed] = useState(config.closed);
    const [patch, setPatch] = useState<PreviewPatch>({});
    const [lang, setLang] = useState<Lang>(() => (localStorage.getItem('store-lang') === 'en' ? 'en' : 'ka'));
    const [dark, setDark] = useState(() => window.matchMedia('(prefers-color-scheme: dark)').matches);
    const router = useRouter(config.base);

    // The live catalog: prices and stock as they are now (the page itself carries the one from publishing time).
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
                        setCatalog((await response.json()) as Catalog);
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
    }, [config.api, config.preview]);

    // Inside the owner's Website page: unsaved changes arrive as messages from it.
    useEffect(() => {
        if (!config.preview) {
            return;
        }

        const onMessage = (event: MessageEvent) => {
            if (event.origin === window.location.origin && event.data?.type === 'businessos:preview') {
                setPatch(event.data.patch as PreviewPatch);
            }
        };

        window.addEventListener('message', onMessage);
        window.parent?.postMessage({ type: 'businessos:ready' }, window.location.origin);

        return () => window.removeEventListener('message', onMessage);
    }, [config.preview]);

    useEffect(() => {
        const query = window.matchMedia('(prefers-color-scheme: dark)');
        const onChange = () => setDark(query.matches);
        query.addEventListener('change', onChange);

        return () => query.removeEventListener('change', onChange);
    }, []);

    const shown = useMemo(() => withPatch(catalog, patch), [catalog, patch]);

    useEffect(() => applyTemplate(shown.template, dark), [shown.template, dark]);

    useEffect(() => {
        document.documentElement.lang = lang;
        localStorage.setItem('store-lang', lang);
    }, [lang]);

    const productSlug = router.path.match(/^p\/([^/]+)/)?.[1] ?? null;
    const product = productSlug ? shown.products.find((item) => item.id === Number.parseInt(productSlug, 10)) : undefined;

    useEffect(() => {
        document.title = product ? `${product.name} · ${shown.shop.name}` : shown.shop.name;
    }, [product, shown.shop.name]);

    const filters = useMemo(() => readFilters(router.search), [router.search]);
    const setFilters = useCallback((next: Filters) => router.go(writeFilters(next), { replace: true, keepScroll: true }), [router]);

    return (
        <LangContext.Provider value={lang}>
            <div className="flex min-h-dvh flex-col">
                <Header catalog={shown} router={router} lang={lang} onLang={setLang} />
                <main className="flex-1">
                    {closed ? (
                        <Closed catalog={shown} />
                    ) : productSlug ? (
                        <ProductPage key={productSlug} catalog={shown} product={product} router={router} />
                    ) : (
                        <Listing catalog={shown} filters={filters} onFilters={setFilters} router={router} />
                    )}
                </main>
                <Footer catalog={shown} />
            </div>
        </LangContext.Provider>
    );
}

/**
 * The owner's unsaved changes on top of the catalog (preview only).
 */
function withPatch(catalog: Catalog, patch: PreviewPatch): Catalog {
    const showSoldOut = patch.showSoldOut ?? catalog.shop.showSoldOut;
    const products = showSoldOut ? catalog.products : catalog.products.filter((product) => product.available);
    const counts = new Map<string, number>();
    products.forEach((product) => product.category && counts.set(product.category, (counts.get(product.category) ?? 0) + 1));

    return {
        ...catalog,
        template: patch.template && TEMPLATES[patch.template] ? patch.template : catalog.template,
        shop: {
            ...catalog.shop,
            tagline: patch.tagline !== undefined ? patch.tagline.trim() || null : catalog.shop.tagline,
            about: patch.about !== undefined ? patch.about.trim() || null : catalog.shop.about,
            showSoldOut,
        },
        contacts: {
            instagram: patch.contacts?.instagram === false ? null : catalog.contacts.instagram,
            messenger: patch.contacts?.messenger === false ? null : catalog.contacts.messenger,
            whatsapp: patch.contacts?.whatsapp === false ? null : catalog.contacts.whatsapp,
        },
        // Same shelves in the same order as the server sent them, recounted (hiding sold-out items can empty one).
        categories: catalog.categories.filter((category) => counts.has(category.name)).map((category) => ({ name: category.name, count: counts.get(category.name) ?? 0 })),
        products,
    };
}

function useRouter(base: string): Router {
    const normalizedBase = base.endsWith('/') ? base : `${base}/`;
    const read = () => ({
        path: decodeURI(window.location.pathname.startsWith(normalizedBase) ? window.location.pathname.slice(normalizedBase.length) : '').replace(/\/+$/, ''),
        search: window.location.search,
    });
    const [location, setLocation] = useState(read);

    useEffect(() => {
        const onPop = () => {
            setLocation(read());
            const scroll = (window.history.state as { scroll?: number } | null)?.scroll;
            requestAnimationFrame(() => window.scrollTo({ top: scroll ?? 0 }));
        };
        window.addEventListener('popstate', onPop);

        return () => window.removeEventListener('popstate', onPop);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    return useMemo<Router>(() => {
        const href = (to: string) => (to.startsWith('?') ? `${normalizedBase}${location.path}${to}` : `${normalizedBase}${to}`);

        return {
            ...location,
            href,
            go: (to, options = {}) => {
                // Remember where the list was scrolled, so Back returns to the same spot.
                window.history.replaceState({ ...(window.history.state ?? {}), scroll: window.scrollY }, '');
                window.history[options.replace ? 'replaceState' : 'pushState']({ scroll: 0 }, '', href(to) || normalizedBase);
                setLocation(read());

                if (!options.keepScroll) {
                    window.scrollTo({ top: 0 });
                }
            },
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [location, normalizedBase]);
}

/** A link inside the site: a real address (opens in a new tab with a modifier), navigated without reloading. */
export function Link({ router, to, className, children, label }: { router: Router; to: string; className?: string; children: ReactNode; label?: string }) {
    const onClick = (event: MouseEvent<HTMLAnchorElement>) => {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) {
            return;
        }

        event.preventDefault();
        router.go(to);
    };

    return (
        <a href={router.href(to)} onClick={onClick} className={className} aria-label={label}>
            {children}
        </a>
    );
}

function Header({ catalog, router, lang, onLang }: { catalog: Catalog; router: Router; lang: Lang; onLang: (lang: Lang) => void }) {
    const t = useT();
    const channels = CHANNELS.filter((channel) => catalog.contacts[channel]);

    return (
        <header className="sticky top-0 z-40 border-b border-line bg-bg/85 backdrop-blur-xl backdrop-saturate-150">
            <div className="mx-auto flex h-16 max-w-7xl items-center justify-between gap-4 px-4 sm:px-6 lg:px-8">
                <Link router={router} to="" className="press focus-ring display min-w-0 truncate text-xl sm:text-2xl">
                    {catalog.shop.name}
                </Link>
                <div className="flex shrink-0 items-center gap-1">
                    {channels.map((channel) => (
                        <a
                            key={channel}
                            href={catalog.contacts[channel]!.url}
                            target="_blank"
                            rel="noopener"
                            className="press focus-ring flex size-10 items-center justify-center rounded-full text-ink hover:bg-tint"
                            aria-label={`${t('Write to us')}: ${catalog.contacts[channel]!.name}`}
                        >
                            <ChannelIcon channel={channel} />
                        </a>
                    ))}
                    <button
                        type="button"
                        onClick={() => onLang(lang === 'ka' ? 'en' : 'ka')}
                        className="press focus-ring ml-1 h-10 rounded-full px-3 text-sm font-semibold text-muted hover:bg-tint hover:text-ink"
                        aria-label={t('Language')}
                    >
                        {lang === 'ka' ? 'EN' : 'ქარ'}
                    </button>
                </div>
            </div>
        </header>
    );
}

function Footer({ catalog }: { catalog: Catalog }) {
    const t = useT();
    const { shop } = catalog;
    const channels = CHANNELS.filter((channel) => catalog.contacts[channel]);

    return (
        <footer className="mt-20 border-t border-line">
            <div className="mx-auto grid max-w-7xl gap-10 px-4 py-12 sm:px-6 md:grid-cols-[1.4fr_1fr_1fr] lg:px-8">
                <div className="flex flex-col gap-3">
                    <p className="display text-2xl">{shop.name}</p>
                    {shop.about && <p className="max-w-md text-[0.95rem] leading-relaxed text-pretty whitespace-pre-line text-muted">{shop.about}</p>}
                    {shop.city && <p className="text-sm text-muted">{shop.city}</p>}
                </div>
                <dl className="flex flex-col gap-5 text-[0.95rem]">
                    <div>
                        <dt className="font-semibold">{t('Delivery')}</dt>
                        <dd className="mt-1 text-muted">{shop.deliveryFee !== null ? t('Delivery :amount', { amount: money(shop.deliveryFee) }) : t('Delivery across Georgia')}</dd>
                    </div>
                    {shop.paymentMethods.length > 0 && (
                        <div>
                            <dt className="font-semibold">{t('Payment')}</dt>
                            <dd className="mt-1 text-muted">{shop.paymentMethods.map((method) => t(method)).join(' · ')}</dd>
                        </div>
                    )}
                    <div>
                        <dt className="font-semibold">{t('Returns')}</dt>
                        <dd className="mt-1 text-pretty whitespace-pre-line text-muted">{shop.acceptsReturns ? (shop.returnPolicy ?? t('Returns accepted')) : t('No returns')}</dd>
                    </div>
                </dl>
                {channels.length > 0 && (
                    <div className="flex flex-col gap-3">
                        <p className="font-semibold">{t('Write to us')}</p>
                        {channels.map((channel) => (
                            <a key={channel} href={catalog.contacts[channel]!.url} target="_blank" rel="noopener" className="press focus-ring flex items-center gap-3 text-muted hover:text-ink">
                                <ChannelIcon channel={channel} />
                                <span className="truncate">{catalog.contacts[channel]!.name}</span>
                            </a>
                        ))}
                    </div>
                )}
            </div>
            <p className="pb-8 text-center text-xs text-muted/80">{translate('en', 'Made with BusinessOS')}</p>
        </footer>
    );
}

function Closed({ catalog }: { catalog: Catalog }) {
    const t = useT();
    const channels = CHANNELS.filter((channel) => catalog.contacts[channel]);

    return (
        <section className="mx-auto flex max-w-xl flex-col items-center gap-5 px-6 py-28 text-center">
            <h1 className="display text-4xl">{t('Closed for now')}</h1>
            <p className="text-pretty text-muted">{t('The shop is not taking orders on this website right now. Write to us directly.')}</p>
            <div className="flex flex-wrap justify-center gap-3">
                {channels.map((channel) => (
                    <a key={channel} href={catalog.contacts[channel]!.url} target="_blank" rel="noopener" className="press focus-ring rounded-button flex h-12 items-center gap-2 border border-line px-5 font-medium">
                        <ChannelIcon channel={channel} />
                        {catalog.contacts[channel]!.name}
                    </a>
                ))}
            </div>
        </section>
    );
}
