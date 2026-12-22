import { Check, Expand, Link2, Ruler, Share2, ShoppingBag } from 'lucide-react';
import { trackView } from './track';
import { useContext, useEffect, useMemo, useRef, useState, type RefObject } from 'react';
import { sortSizes } from './colors';
import { useMyAdvice } from './fit';
import { LangContext, money, usePaymentName, useT } from './i18n';
import { copy, deliveryText, openChat, orderMessage, productLink } from './order';
import { Link, type Router } from './router';
import { SizeAdvisor, type AdvisorTab } from './SizeAdvisor';
import { productSizing } from './sizing';
import { addToBag, notify, recent, rememberViewed, useStore } from './store';
import type { Catalog, Channel, Product } from './types';
import { Lightbox } from './Lightbox';
import { Badges, Breadcrumbs, ChannelIcon, Chip, ColorDot, EmptyState, KeepHyphens, Price, ProductGrid, ProductPhoto, QuantityStepper, SaveButton, SectionHeader } from './ui';

const CHANNELS: Channel[] = ['instagram', 'messenger', 'whatsapp'];

/** The line above says what they do ("Or order this item right away in a chat:"), so the buttons only name the app. */
const CHANNEL_NAMES: Record<Channel, string> = { instagram: 'Instagram', messenger: 'Messenger', whatsapp: 'WhatsApp' };

export function ProductPage({ catalog, product, router }: { catalog: Catalog; product: Product | undefined; router: Router }) {
    const t = useT();

    useEffect(() => {
        if (product) {
            rememberViewed(product.id);
            trackView(product.id);
        }
    }, [product]);

    if (!product) {
        return (
            <EmptyState
                title={t('Item not found')}
                text={t('It may have sold out or been removed.')}
                action={
                    <Link nav={router.nav} to="shop" className="press focus-ring rounded-button flex h-12 items-center bg-accent px-6 font-semibold text-accent-ink">
                        {t('All products')}
                    </Link>
                }
            />
        );
    }

    return <Details key={product.id} catalog={catalog} product={product} router={router} />;
}

function Details({ catalog, product, router }: { catalog: Catalog; product: Product; router: Router }) {
    const t = useT();
    const lang = useContext(LangContext);
    const payment = usePaymentName(catalog.shop.paymentLabels);
    const { nav } = router;
    const sizes = useMemo(() => sortSizes(product.sizes), [product.sizes]);
    // One size or one color: chosen already, nothing to pick.
    const [size, setSize] = useState<string | null>(sizes.length === 1 ? sizes[0] : null);
    const [color, setColor] = useState<string | null>(product.colors.length === 1 ? product.colors[0] : null);
    const [qty, setQty] = useState(1);
    const [missing, setMissing] = useState<'size' | 'color' | null>(null);
    const [added, setAdded] = useState(false);
    const addButton = useRef<HTMLDivElement>(null);
    const photo = useRef<HTMLButtonElement>(null);
    // Which photo is big: 0 is the main one, then the gallery's in order.
    const [shownPhoto, setShownPhoto] = useState(0);
    const photos = useMemo(() => (product.image ? [{ image: product.image, srcset: product.srcset }, ...(product.gallery ?? [])] : []), [product]);
    const shown = shownPhoto > 0 && photos[shownPhoto] ? { ...product, image: photos[shownPhoto].image, srcset: photos[shownPhoto].srcset } : product;
    const sizePicker = useRef<HTMLFieldSetElement>(null);
    const colorPicker = useRef<HTMLFieldSetElement>(null);
    const showBar = useStickyBar(addButton);
    // Clothes in sizes the advisor knows: it helps pick one (null: shoes, rings, one size…).
    const sizing = useMemo(() => productSizing(product, catalog.shop.type), [product, catalog.shop.type]);
    const [advisorTab, setAdvisorTab] = useState<AdvisorTab>('find');
    const advice = useMyAdvice(product);
    const mySize = advice?.size ?? advice?.chartSize ?? null;

    const [firstLabel, secondLabel] = catalog.shop.options;
    const available = (candidateSize: string | null, candidateColor: string | null) =>
        product.variants.some((variant) => variant.available && (candidateSize === null || variant.size === candidateSize) && (candidateColor === null || variant.color === candidateColor));
    const channels = CHANNELS.filter((channel) => catalog.contacts[channel]);
    const link = productLink(nav.href, product);
    const choiceAvailable = available(size, color);
    const viewedIds = useStore(recent);
    const related = useMemo(
        () => catalog.products.filter((item) => item.id !== product.id && item.category !== null && item.category === product.category && item.available),
        [catalog.products, product],
    );
    const viewed = useMemo(
        () => viewedIds.filter((id) => id !== product.id).map((id) => catalog.products.find((item) => item.id === id)).filter((item): item is Product => item !== undefined),
        [viewedIds, catalog.products, product.id],
    );

    /** Both options picked (when the product has them): otherwise point at the one still missing. */
    const ready = () => {
        const need = sizes.length > 0 && size === null ? 'size' : product.colors.length > 0 && color === null ? 'color' : null;
        setMissing(need);

        if (need) {
            (need === 'size' ? sizePicker : colorPicker).current?.scrollIntoView({ block: 'center', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        }

        return need === null;
    };

    const add = () => {
        if (!ready()) {
            return;
        }

        addToBag({ id: product.id, size, color, qty });
        setAdded(true);
        window.setTimeout(() => setAdded(false), 1600);
        notify(t('Added to bag'), { label: t('View bag'), run: () => nav.open('bag') });
    };

    const order = (channel: Channel) => {
        if (product.available && !ready()) {
            return;
        }

        openChat(catalog, channel, orderMessage(catalog, product, { size, color }, link, lang), `product-${product.id}`);
        notify(t('Message copied. Paste it in the chat, so we know which item you want.'));
    };

    const share = async () => {
        if (navigator.share) {
            await navigator.share({ title: product.name, url: link }).catch(() => undefined);
        } else if (await copy(link)) {
            notify(t('Link copied'));
        }
    };

    const pick = (kind: 'size' | 'color', value: string | null) => {
        if (kind === 'size') {
            setSize(value);
        } else {
            setColor(value);
        }

        if (missing === kind) {
            setMissing(null);
        }
    };

    return (
        <article className="mx-auto max-w-7xl px-4 pt-6 pb-28 sm:px-6 md:pb-0 lg:px-8">
            <Breadcrumbs
                nav={nav}
                items={[
                    { label: t('Home'), to: '' },
                    ...(product.category ? [{ label: product.category, to: `shop?c=${encodeURIComponent(product.category)}` }] : [{ label: t('Shop'), to: 'shop' }]),
                    { label: product.name },
                ]}
            />

            <div className="mt-5 grid gap-8 md:grid-cols-2 md:gap-12 lg:gap-16">
                <div className="min-w-0 md:sticky md:top-24 md:self-start">
                    <button
                        ref={photo}
                        type="button"
                        onClick={() => product.image && nav.open('photo')}
                        disabled={!product.image}
                        className={`photo group relative block w-full overflow-hidden bg-tint ${product.image ? 'cursor-zoom-in' : 'cursor-default'} ${product.available ? '' : 'sold-out'}`}
                        aria-label={product.image ? t('Open photo') : undefined}
                    >
                        <ProductPhoto key={shown.image} product={shown} eager sizes="(min-width: 1280px) 600px, (min-width: 768px) 48vw, 100vw" />
                        <span className="pointer-events-none absolute top-3 left-3 right-3">
                            <Badges product={product} />
                        </span>
                        {product.image && (
                            <span className="pointer-events-none absolute right-3 bottom-3 flex size-10 items-center justify-center rounded-full bg-surface/85 text-ink opacity-0 shadow-sm backdrop-blur transition-opacity duration-200 group-hover:opacity-100 group-focus-visible:opacity-100 max-md:opacity-100">
                                <Expand className="size-4" />
                            </span>
                        )}
                    </button>
                    {photos.length > 1 && (
                        <div className="no-scrollbar -mx-1 mt-2 flex gap-2.5 overflow-x-auto overscroll-x-contain p-1" role="group" aria-label={t('Photos')}>
                            {photos.map((item, index) => (
                                <button
                                    key={item.image}
                                    type="button"
                                    onClick={() => setShownPhoto(index)}
                                    aria-label={t('Photo :number', { number: String(index + 1) })}
                                    aria-pressed={shownPhoto === index}
                                    className={`press focus-ring rounded-inner relative size-16 shrink-0 overflow-hidden bg-tint sm:size-20 ${shownPhoto === index ? 'opacity-100 outline-2 outline-offset-2 outline-ink' : 'opacity-60 hover:opacity-100'}`}
                                >
                                    <img src={item.image} srcSet={item.srcset ?? undefined} sizes="80px" alt="" loading="lazy" decoding="async" draggable={false} className="size-full object-cover" />
                                </button>
                            ))}
                        </div>
                    )}
                </div>

                <div className="flex min-w-0 flex-col gap-7">
                    <header className="flex flex-col gap-3">
                        {product.category && <p className="text-sm text-muted">{product.category}</p>}
                        <h1 className="display wrap-any text-[clamp(1.9rem,4.2vw,3.25rem)]">
                            <KeepHyphens text={product.name} />
                        </h1>
                        <Price product={product} large />
                        {product.sale && product.regularPrice !== null && <p className="text-sm font-medium text-sale">{product.sale}</p>}
                        <Availability product={product} />
                    </header>

                    {sizes.length > 0 && (
                        <fieldset ref={sizePicker} aria-describedby={missing === 'size' ? 'pick-size' : undefined}>
                            <legend className="mb-3 text-sm font-semibold">
                                {firstLabel}
                                {size && <span className="font-normal text-muted">: {size}</span>}
                            </legend>
                            <div className="flex flex-wrap gap-2">
                                {sizes.map((item) => (
                                    <Chip
                                        key={item}
                                        selected={size === item}
                                        disabled={!available(item, color)}
                                        onClick={() => pick('size', size === item ? null : item)}
                                        label={!available(item, color) ? `${item}: ${t('Sold out')}` : undefined}
                                    >
                                        {item}
                                    </Chip>
                                ))}
                            </div>
                            {missing === 'size' && (
                                <p id="pick-size" className="mt-2.5 text-sm font-medium text-sale" role="alert">
                                    {t('Pick :option', { option: firstLabel.toLocaleLowerCase() })}
                                </p>
                            )}
                            {sizing && (
                                <div className="mt-2 flex flex-wrap gap-x-5">
                                    {(['find', 'chart'] as const).map((tab) => (
                                        <button
                                            key={tab}
                                            type="button"
                                            aria-haspopup="dialog"
                                            onClick={() => {
                                                setAdvisorTab(tab);
                                                nav.open('size');
                                            }}
                                            className="press focus-ring flex min-h-11 items-center gap-2 rounded text-sm font-medium underline decoration-ink/30 underline-offset-4 hover:decoration-ink"
                                        >
                                            {tab === 'find' && <Ruler className="size-4 shrink-0" aria-hidden="true" />}
                                            {tab === 'chart' ? t('Size chart') : mySize ? t(advice?.size ? 'Your size is :size' : 'Your size is :size, not in this item', { size: mySize }) : t('Find my size')}
                                        </button>
                                    ))}
                                </div>
                            )}
                        </fieldset>
                    )}

                    {product.colors.length > 0 && (
                        <fieldset ref={colorPicker} aria-describedby={missing === 'color' ? 'pick-color' : undefined}>
                            <legend className="mb-3 text-sm font-semibold">
                                {secondLabel}
                                {color && <span className="font-normal text-muted">: {color}</span>}
                            </legend>
                            <div className="flex flex-wrap gap-2">
                                {product.colors.map((item) => (
                                    <Chip key={item} selected={color === item} disabled={!available(size, item)} onClick={() => pick('color', color === item ? null : item)}>
                                        <ColorDot name={item} />
                                        {item}
                                    </Chip>
                                ))}
                            </div>
                            {missing === 'color' && (
                                <p id="pick-color" className="mt-2.5 text-sm font-medium text-sale" role="alert">
                                    {t('Pick :option', { option: secondLabel.toLocaleLowerCase() })}
                                </p>
                            )}
                        </fieldset>
                    )}

                    <div className="flex flex-col gap-3">
                        {product.available ? (
                            <div ref={addButton} className="flex gap-2">
                                <QuantityStepper value={qty} onChange={setQty} label={t('Quantity')} />
                                <button
                                    type="button"
                                    onClick={add}
                                    disabled={!choiceAvailable}
                                    className="press focus-ring rounded-button flex h-14 min-w-0 flex-1 items-center justify-center gap-2.5 bg-accent px-5 text-[0.95rem] font-semibold text-accent-ink disabled:opacity-50"
                                >
                                    <span className="swap relative flex items-center justify-center" data-on={added || undefined}>
                                        <span className="swap-a flex items-center gap-2.5">
                                            <ShoppingBag className="size-5 shrink-0" />
                                            <span className="truncate">{choiceAvailable ? t('Add to bag') : t('Not available in this combination')}</span>
                                        </span>
                                        <span className="swap-b absolute flex items-center gap-2" aria-hidden={!added}>
                                            <Check className="size-5" />
                                            {t('Added')}
                                        </span>
                                    </span>
                                </button>
                                <SaveButton productId={product.id} />
                            </div>
                        ) : (
                            <div ref={addButton} className="flex gap-2">
                                <p className="rounded-button flex h-14 flex-1 items-center justify-center border border-line px-5 text-[0.95rem] font-semibold text-muted">{t('Sold out')}</p>
                                <SaveButton productId={product.id} />
                            </div>
                        )}

                        {channels.length > 0 && (
                            <div className="mt-2 flex flex-col gap-2.5">
                                <p className="text-sm text-muted">{product.available ? t('Or order this item right away in a chat:') : t('Ask us when it is back:')}</p>
                                <div className="flex flex-wrap gap-2">
                                    {channels.map((channel) => (
                                        <button
                                            key={channel}
                                            type="button"
                                            onClick={() => order(channel)}
                                            aria-label={t(product.available ? 'Order on :app' : 'Ask on :app', { app: CHANNEL_NAMES[channel] })}
                                            className="press focus-ring rounded-button flex h-11 min-w-0 flex-1 basis-32 items-center justify-center gap-2 border border-line bg-surface px-4 text-sm font-semibold hover:border-ink/40"
                                        >
                                            <ChannelIcon channel={channel} className="size-4.5" />
                                            <span className="truncate">{CHANNEL_NAMES[channel]}</span>
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )}

                        <div className="flex flex-wrap gap-1">
                            <button
                                type="button"
                                onClick={async () => (await copy(link)) && notify(t('Link copied'))}
                                className="press focus-ring rounded-button -ml-3 flex h-11 items-center gap-2 px-3 text-sm font-medium text-muted hover:bg-tint hover:text-ink"
                            >
                                <Link2 className="size-4" />
                                {t('Copy link')}
                            </button>
                            <button type="button" onClick={share} className="press focus-ring rounded-button flex h-11 items-center gap-2 px-3 text-sm font-medium text-muted hover:bg-tint hover:text-ink">
                                <Share2 className="size-4" />
                                {t('Share')}
                            </button>
                        </div>
                    </div>

                    {product.description && (
                        <section className="flex flex-col gap-2">
                            <h2 className="text-sm font-semibold">{t('About this item')}</h2>
                            <p className="text-[0.95rem] leading-relaxed text-pretty whitespace-pre-line text-muted wrap-any">{product.description}</p>
                        </section>
                    )}

                    <dl className="flex flex-col divide-y divide-line border-y border-line text-[0.95rem]">
                        <Fact label={t('Delivery')}>{deliveryText(catalog.shop, t)}</Fact>
                        {catalog.shop.paymentMethods.length > 0 && <Fact label={t('Payment')}>{catalog.shop.paymentMethods.map(payment).join(', ')}</Fact>}
                        <Fact label={t('Returns')}>{catalog.shop.acceptsReturns ? (catalog.shop.returnPolicy ?? t('Returns accepted')) : t('No returns')}</Fact>
                    </dl>
                </div>
            </div>

            {related.length > 0 && (
                <section className="mt-20">
                    <SectionHeader title={t('More in :category', { category: product.category ?? '' })} nav={nav} to={`shop?c=${encodeURIComponent(product.category ?? '')}`} linkLabel={t('See all')} />
                    <ProductGrid products={related} nav={nav} historyKey={router.key} list="related" limit={4} />
                </section>
            )}

            {viewed.length > 0 && (
                <section className="mt-20">
                    <SectionHeader title={t('Recently viewed')} nav={nav} />
                    <ProductGrid products={viewed} nav={nav} historyKey={router.key} list="viewed" limit={4} />
                </section>
            )}

            {/* Phones: once the button scrolls away, it waits at the bottom of the screen. */}
            {product.available && (
                <div className="buy-bar fixed inset-x-0 bottom-0 z-30 border-t border-line bg-bg/90 px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] backdrop-blur-xl md:hidden" data-show={showBar} inert={!showBar}>
                    <div className="flex items-center gap-3">
                        <div className="flex min-w-0 flex-1 flex-col">
                            <span className="truncate text-sm">{product.name}</span>
                            <span className="text-sm font-semibold tabular-nums">{money(product.price * qty)}</span>
                        </div>
                        <button type="button" onClick={add} disabled={!choiceAvailable} className="press focus-ring rounded-button flex h-12 shrink-0 items-center gap-2 bg-accent px-5 text-sm font-semibold text-accent-ink disabled:opacity-50">
                            <ShoppingBag className="size-4.5" />
                            {t('Add to bag')}
                        </button>
                    </div>
                </div>
            )}

            {sizing && (
                <SizeAdvisor
                    product={product}
                    sizing={sizing}
                    open={router.overlay === 'size'}
                    tab={advisorTab}
                    onTab={setAdvisorTab}
                    onClose={nav.close}
                    isAvailable={(candidate) => available(candidate, color)}
                    onChoose={(chosen) => {
                        pick('size', chosen);
                        nav.close();
                    }}
                />
            )}

            {product.image && <Lightbox key={shown.image} product={shown} open={router.overlay === 'photo'} onClose={nav.close} origin={photo} />}
        </article>
    );
}

function Availability({ product }: { product: Product }) {
    const t = useT();

    if (!product.available) {
        return <p className="text-sm font-medium text-muted">{t('Sold out')}</p>;
    }

    return (
        <p className="flex items-center gap-2 text-sm font-medium">
            <span className={`size-2 rounded-full ${product.fewLeft ? 'bg-sale' : 'bg-[#2f9e5b]'}`} aria-hidden="true" />
            {product.fewLeft ? t('Few left') : t('In stock')}
        </p>
    );
}

function Fact({ label, children }: { label: string; children: string }) {
    return (
        <div className="flex flex-col gap-1 py-4 sm:flex-row sm:justify-between sm:gap-6">
            <dt className="shrink-0 font-medium">{label}</dt>
            <dd className="min-w-0 text-pretty whitespace-pre-line text-muted wrap-any sm:text-right">{children}</dd>
        </div>
    );
}

/** Whether the main "Add to bag" button is out of sight above (then the bottom bar shows on phones). */
function useStickyBar(target: RefObject<HTMLElement | null>): boolean {
    const [show, setShow] = useState(false);

    useEffect(() => {
        if (!target.current) {
            return;
        }

        const observer = new IntersectionObserver(([entry]) => setShow(!entry.isIntersecting && entry.boundingClientRect.top < 0));
        observer.observe(target.current);

        return () => observer.disconnect();
    }, [target]);

    // The message at the bottom moves up above the bar while it shows.
    useEffect(() => {
        document.documentElement.style.setProperty('--toast-offset', show ? '5.5rem' : '1.25rem');

        return () => {
            document.documentElement.style.removeProperty('--toast-offset');
        };
    }, [show]);

    return show;
}
