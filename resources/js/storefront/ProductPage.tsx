import { ArrowLeft, Link2, Share2 } from 'lucide-react';
import { useContext, useMemo, useState } from 'react';
import { Link, type Router } from './App';
import { sortSizes } from './colors';
import { LangContext, money, useT } from './i18n';
import { ProductCard } from './Listing';
import { copy, openChat, orderMessage } from './order';
import { TEMPLATES } from './themes';
import type { Catalog, Channel, Product } from './types';
import { Badges, ChannelIcon, Chip, ColorDot, Price, ProductPhoto, useToast } from './ui';

const ORDER_LABELS: Record<Channel, string> = {
    instagram: 'Order on Instagram',
    messenger: 'Order on Messenger',
    whatsapp: 'Order on WhatsApp',
};

export function ProductPage({ catalog, product, router }: { catalog: Catalog; product: Product | undefined; router: Router }) {
    const t = useT();
    const lang = useContext(LangContext);
    const [toast, notify] = useToast();
    const sizes = useMemo(() => sortSizes(product?.sizes ?? []), [product]);
    // One size or one color: chosen already, nothing to pick.
    const [size, setSize] = useState<string | null>(sizes.length === 1 ? sizes[0] : null);
    const [color, setColor] = useState<string | null>(product?.colors.length === 1 ? product.colors[0] : null);

    if (!product) {
        return (
            <section className="mx-auto flex max-w-xl flex-col items-center gap-4 px-6 py-28 text-center">
                <h1 className="display text-3xl">{t('Item not found')}</h1>
                <p className="text-muted">{t('It may have sold out or been removed.')}</p>
                <Link router={router} to="" className="press focus-ring rounded-button mt-2 flex h-12 items-center bg-accent px-6 font-semibold text-accent-ink">
                    {t('All products')}
                </Link>
            </section>
        );
    }

    const [firstLabel, secondLabel] = catalog.shop.options;
    const available = (candidateSize: string | null, candidateColor: string | null) =>
        product.variants.some((variant) => variant.available && (candidateSize === null || variant.size === candidateSize) && (candidateColor === null || variant.color === candidateColor));
    const channels = (['instagram', 'messenger', 'whatsapp'] as Channel[]).filter((channel) => catalog.contacts[channel]);
    const link = `${window.location.origin}${router.href(`p/${product.slug}`)}`;
    const message = orderMessage(catalog, product, { size, color }, link, lang);
    const related = catalog.products.filter((item) => item.id !== product.id && item.category === product.category && item.available).slice(0, 4);
    const template = TEMPLATES[catalog.template];
    const backTo = product.category ? `?c=${encodeURIComponent(product.category)}` : '';

    const order = (channel: Channel) => {
        openChat(catalog, channel, message, product.id);
        notify(t('Link copied. Paste it in the chat, so we know which item you want.'));
    };

    const share = async () => {
        if (navigator.share) {
            await navigator.share({ title: product.name, url: link }).catch(() => undefined);
        } else if (await copy(link)) {
            notify(t('Link copied'));
        }
    };

    return (
        <article className="mx-auto max-w-7xl px-4 pt-5 sm:px-6 lg:px-8">
            <Link router={router} to={backTo} className="press focus-ring -ml-2 inline-flex h-10 items-center gap-1.5 rounded-full px-2 text-sm text-muted hover:text-ink">
                <ArrowLeft className="size-4" />
                {product.category ?? t('All products')}
            </Link>

            <div className="mt-4 grid gap-8 md:grid-cols-2 md:gap-12 lg:gap-16">
                <div className="md:sticky md:top-24 md:self-start">
                    <div className={`photo relative overflow-hidden ${product.available ? '' : 'opacity-70 grayscale-[0.5]'}`}>
                        <ProductPhoto product={product} eager />
                        <span className="absolute top-3 left-3">
                            <Badges product={product} />
                        </span>
                    </div>
                </div>

                <div className="flex flex-col gap-7">
                    <header className="flex flex-col gap-3">
                        {product.category && <p className="text-sm text-muted">{product.category}</p>}
                        <h1 className="display text-[clamp(2rem,5vw,3.25rem)]">{product.name}</h1>
                        <Price product={product} large />
                    </header>

                    {sizes.length > 0 && (
                        <fieldset>
                            <legend className="mb-3 text-sm font-semibold">
                                {firstLabel}
                                {size && <span className="font-normal text-muted"> · {size}</span>}
                            </legend>
                            <div className="flex flex-wrap gap-2">
                                {sizes.map((item) => (
                                    <Chip key={item} selected={size === item} disabled={!available(item, color)} onClick={() => setSize(size === item ? null : item)} label={!available(item, color) ? `${item}: ${t('Sold out')}` : undefined}>
                                        {item}
                                    </Chip>
                                ))}
                            </div>
                        </fieldset>
                    )}

                    {product.colors.length > 0 && (
                        <fieldset>
                            <legend className="mb-3 text-sm font-semibold">
                                {secondLabel}
                                {color && <span className="font-normal text-muted"> · {color}</span>}
                            </legend>
                            <div className="flex flex-wrap gap-2">
                                {product.colors.map((item) => (
                                    <Chip key={item} selected={color === item} disabled={!available(size, item)} onClick={() => setColor(color === item ? null : item)}>
                                        <ColorDot name={item} />
                                        {item}
                                    </Chip>
                                ))}
                            </div>
                        </fieldset>
                    )}

                    <div className="flex flex-col gap-3">
                        {channels.map((channel, index) => (
                            <button
                                key={channel}
                                type="button"
                                onClick={() => order(channel)}
                                className={`press focus-ring rounded-button flex h-14 items-center justify-center gap-2.5 px-5 text-[0.95rem] font-semibold ${
                                    index === 0 ? 'bg-accent text-accent-ink' : 'border border-line bg-surface text-ink hover:border-ink/40'
                                }`}
                            >
                                <ChannelIcon channel={channel} />
                                {t(ORDER_LABELS[channel])}
                            </button>
                        ))}
                        {channels.length > 0 && <p className="text-sm text-pretty text-muted">{t("Pressing a button copies this item's link and opens a chat with us. Paste it there.")}</p>}
                        <div className="flex gap-2">
                            <button
                                type="button"
                                onClick={async () => (await copy(link)) && notify(t('Link copied'))}
                                className="press focus-ring rounded-button flex h-11 items-center gap-2 px-3 text-sm font-medium text-muted hover:bg-tint hover:text-ink"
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

                    <dl className="flex flex-col divide-y divide-line border-y border-line text-[0.95rem]">
                        <div className="flex justify-between gap-6 py-4">
                            <dt className="font-medium">{t('Delivery')}</dt>
                            <dd className="text-right text-muted">{catalog.shop.deliveryFee !== null ? money(catalog.shop.deliveryFee) : t('Delivery across Georgia')}</dd>
                        </div>
                        {catalog.shop.paymentMethods.length > 0 && (
                            <div className="flex justify-between gap-6 py-4">
                                <dt className="font-medium">{t('Payment')}</dt>
                                <dd className="text-right text-pretty text-muted">{catalog.shop.paymentMethods.map((method) => t(method)).join(' · ')}</dd>
                            </div>
                        )}
                        <div className="flex justify-between gap-6 py-4">
                            <dt className="font-medium">{t('Returns')}</dt>
                            <dd className="text-right text-pretty text-muted">{catalog.shop.acceptsReturns ? t('Returns accepted') : t('No returns')}</dd>
                        </div>
                    </dl>
                </div>
            </div>

            {related.length > 0 && (
                <section className="mt-20">
                    <h2 className="display text-2xl sm:text-3xl">{product.category ? t('More in :category', { category: product.category }) : t('You may also like')}</h2>
                    <ul className={`mt-6 grid grid-cols-2 gap-x-3 gap-y-8 sm:gap-x-5 md:grid-cols-4`}>
                        {related.map((item) => (
                            <li key={item.id}>
                                <ProductCard product={item} router={router} raised={template.card === 'raised'} />
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            {toast}
        </article>
    );
}
