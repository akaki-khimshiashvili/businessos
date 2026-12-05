import { ArrowLeft, Check, Copy, Trash2 } from 'lucide-react';
import { useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { LangContext, money, usePaymentName, useT, type Lang } from './i18n';
import { bagMessage, copy, deliveryFeeFor, openChat, productLink, type OrderLine } from './order';
import { Link, type Router } from './router';
import { bag, buyer as buyerStore, notify, removeFromBag, setQty, useStore, type BagLine, type Buyer } from './store';
import type { Catalog, Channel, Product } from './types';
import { ChannelIcon, Chip, ProductPhoto, QuantityStepper, Sheet } from './ui';

const CHANNELS: Channel[] = ['instagram', 'messenger', 'whatsapp'];
const SEND_LABELS: Record<Channel, string> = { instagram: 'Send on Instagram', messenger: 'Send on Messenger', whatsapp: 'Send on WhatsApp' };

type Step = 'bag' | 'details' | 'sent';

interface Resolved {
    line: BagLine;
    product: Product | undefined;
    /** Still in the shop and in stock in this size and color. */
    orderable: boolean;
}

/**
 * The bag, and ordering from it without payment: the buyer leaves where to deliver, picks a chat, and the whole order
 * goes there as one message (copied too, for Instagram, which cannot be pre-filled). The shop confirms in the chat.
 */
export function Bag({ catalog, router }: { catalog: Catalog; router: Router }) {
    const t = useT();
    const lang = useContext(LangContext);
    const open = router.overlay === 'bag';
    const lines = useStore(bag);
    const details = useStore(buyerStore);
    const [step, setStep] = useState<Step>('bag');
    const [checked, setChecked] = useState(false);
    const [sentWith, setSentWith] = useState<{ channel: Channel | null; message: string } | null>(null);
    const firstField = useRef<HTMLInputElement>(null);
    const channels = CHANNELS.filter((channel) => catalog.contacts[channel]);

    // Each time it opens, it starts at the bag (an order sent before stays sent).
    useEffect(() => {
        if (open && step !== 'sent') {
            setStep('bag');
            setChecked(false);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const resolved = useMemo<Resolved[]>(
        () =>
            lines.map((line) => {
                const product = catalog.products.find((item) => item.id === line.id);
                const orderable =
                    product !== undefined &&
                    product.variants.some((variant) => variant.available && (line.size === null || variant.size === line.size) && (line.color === null || variant.color === line.color));

                return { line, product, orderable };
            }),
        [lines, catalog.products],
    );

    const orderLines: OrderLine[] = resolved
        .filter((item): item is Resolved & { product: Product } => item.orderable && item.product !== undefined)
        .map(({ line, product }) => ({ product, size: line.size, color: line.color, qty: line.qty, link: productLink(router.nav.href, product) }));
    const subtotal = orderLines.reduce((sum, line) => sum + line.product.price * line.qty, 0);
    const delivery = deliveryFeeFor(catalog.shop, details.city);
    // With prices by city and no city yet, the bag says the price depends on it.
    const deliveryPending = (catalog.shop.deliveryZones ?? []).length > 0 && details.city.trim() === '';
    // The delivery day and time window, when the shop lets buyers choose them (only for this order, never kept).
    const slots = catalog.shop.deliverySlots ?? [];
    const days = useMemo(() => deliveryDays(catalog.shop.sameDayUntil ?? null), [catalog.shop.sameDayUntil]);
    const [day, setDay] = useState<string | null>(null);
    const [slot, setSlot] = useState<string | null>(null);
    const dayLabel = (iso: string) => dayName(iso, days, lang, t);
    const when = slots.length > 0 && day && slot ? `${dayLabel(day)}, ${slot}` : null;
    const count = orderLines.reduce((sum, line) => sum + line.qty, 0);
    // The shop's payment methods as the owner set them; with only one there is nothing to pick.
    const methods = catalog.shop.paymentMethods;
    const payment = methods.length === 1 ? methods[0] : methods.includes(details.payment) ? details.payment : '';
    const paymentLabel = usePaymentName(catalog.shop.paymentLabels);
    const errors = validate(details, methods.length > 0 ? payment : 'none', slots.length > 0 ? when : 'none');
    const valid = Object.keys(errors).length === 0;

    const send = async (channel: Channel | null) => {
        setChecked(true);

        if (!valid) {
            firstField.current?.form?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus();

            return;
        }

        const message = bagMessage(catalog, orderLines, { ...details, payment }, lang, when);

        if (channel) {
            openChat(catalog, channel, message, `bag-${orderLines.map((line) => line.product.id).join('-')}`.slice(0, 120));
        } else {
            await copy(message);
        }

        setSentWith({ channel, message });
        setStep('sent');
    };

    const finish = () => {
        bag.set([]);
        setSentWith(null);
        setStep('bag');
        router.nav.close();
    };

    const title = step === 'details' ? t('Delivery details') : step === 'sent' ? t('Almost done') : count > 0 ? t('Bag (:count)', { count }) : t('Bag');

    const footer =
        step === 'bag' && resolved.length > 0 ? (
            <div className="flex flex-col gap-3">
                <Totals subtotal={subtotal} delivery={deliveryPending ? null : delivery} pending={deliveryPending} />
                <button
                    type="button"
                    disabled={orderLines.length === 0}
                    onClick={() => {
                        setStep('details');
                        requestAnimationFrame(() => firstField.current?.focus({ preventScroll: true }));
                    }}
                    className="press focus-ring rounded-button h-14 bg-accent text-[0.95rem] font-semibold text-accent-ink disabled:opacity-50"
                >
                    {t('Checkout')}
                </button>
                <p className="text-center text-xs text-pretty text-muted">{t('No payment on the website: you agree on it with the shop in the chat.')}</p>
            </div>
        ) : step === 'details' ? (
            <div className="flex flex-col gap-2.5">
                <div className="flex items-baseline justify-between gap-4 pb-1">
                    <span className="font-semibold">{t('Total')}</span>
                    <span className="text-lg font-semibold tabular-nums">{money(subtotal + (delivery ?? 0))}</span>
                </div>
                {channels.length > 0 ? (
                    channels.map((channel, index) => (
                        <button
                            key={channel}
                            type="button"
                            onClick={() => send(channel)}
                            className={`press focus-ring rounded-button flex h-13 items-center justify-center gap-2.5 px-5 text-[0.95rem] font-semibold ${
                                index === 0 ? 'bg-accent text-accent-ink' : 'border border-line bg-surface text-ink hover:border-ink/40'
                            }`}
                        >
                            <ChannelIcon channel={channel} />
                            {t(SEND_LABELS[channel])}
                        </button>
                    ))
                ) : (
                    <button type="button" onClick={() => send(null)} className="press focus-ring rounded-button flex h-13 items-center justify-center gap-2.5 bg-accent px-5 text-[0.95rem] font-semibold text-accent-ink">
                        <Copy className="size-4.5" />
                        {t('Copy the order')}
                    </button>
                )}
            </div>
        ) : step === 'sent' ? (
            <button type="button" onClick={finish} className="press focus-ring rounded-button h-14 w-full bg-accent text-[0.95rem] font-semibold text-accent-ink">
                {t('Done, empty the bag')}
            </button>
        ) : undefined;

    return (
        <Sheet open={open} onClose={() => router.nav.close()} title={title} footer={footer}>
            {step === 'bag' &&
                (resolved.length === 0 ? (
                    <div className="flex flex-col items-center gap-3 px-6 py-20 text-center">
                        <p className="display text-2xl">{t('Your bag is empty')}</p>
                        <p className="text-pretty text-muted">{t('Add items you like, then send the order in a chat.')}</p>
                        <Link nav={router.nav} to="shop" className="press focus-ring rounded-button mt-3 flex h-12 items-center bg-accent px-6 font-semibold text-accent-ink">
                            {t('Start shopping')}
                        </Link>
                    </div>
                ) : (
                    <ul className="divide-y divide-line px-5">
                        {resolved.map((item) => (
                            <BagItem key={`${item.line.id}|${item.line.size}|${item.line.color}`} item={item} catalog={catalog} router={router} />
                        ))}
                    </ul>
                ))}

            {step === 'details' && (
                <form className="flex flex-col gap-4 px-5 py-5" onSubmit={(event) => event.preventDefault()} noValidate>
                    <button type="button" onClick={() => setStep('bag')} className="press focus-ring -ml-2 flex h-10 w-fit items-center gap-1.5 rounded-full px-2 text-sm text-muted hover:text-ink">
                        <ArrowLeft className="size-4" />
                        {t('Back to bag')}
                    </button>
                    <Field name="name" label={t('Name')} error={checked && errors.name ? t(errors.name) : undefined}>
                        {(props) => <input ref={firstField} {...props} value={details.name} onChange={(event) => buyerStore.set({ ...details, name: event.target.value })} autoComplete="name" maxLength={80} />}
                    </Field>
                    <Field name="phone" label={t('Phone')} error={checked && errors.phone ? t(errors.phone) : undefined}>
                        {(props) => <input {...props} type="tel" inputMode="tel" value={details.phone} onChange={(event) => buyerStore.set({ ...details, phone: event.target.value })} autoComplete="tel" maxLength={30} placeholder="5XX XX XX XX" />}
                    </Field>
                    <Field name="city" label={t('City')} error={checked && errors.city ? t(errors.city) : undefined}>
                        {(props) => (
                            <>
                                <input {...props} list="buyer-cities" value={details.city} onChange={(event) => buyerStore.set({ ...details, city: event.target.value })} autoComplete="address-level2" maxLength={60} placeholder={lang === 'ka' ? 'თბილისი' : 'Tbilisi'} />
                                <datalist id="buyer-cities">
                                    {CITIES.map(([ka, en]) => (
                                        <option key={en} value={lang === 'ka' ? ka : en} />
                                    ))}
                                </datalist>
                            </>
                        )}
                    </Field>
                    <Field name="address" label={t('Address')} error={checked && errors.address ? t(errors.address) : undefined}>
                        {(props) => (
                            <textarea {...props} rows={2} value={details.address} onChange={(event) => buyerStore.set({ ...details, address: event.target.value })} autoComplete="street-address" maxLength={200} placeholder={t('Street, building, apartment')} />
                        )}
                    </Field>
                    {slots.length > 0 && (
                        <fieldset aria-describedby={checked && errors.when ? 'buyer-when-error' : undefined}>
                            <legend className="mb-2 text-sm font-semibold">{t('Delivery day and time')}</legend>
                            <div className="flex flex-wrap gap-2" role="group" aria-label={t('Day')}>
                                {days.map((iso) => (
                                    <Chip key={iso} selected={day === iso} onClick={() => setDay(iso)}>
                                        {dayLabel(iso)}
                                    </Chip>
                                ))}
                            </div>
                            <div className="mt-2 flex flex-wrap gap-2" role="group" aria-label={t('Time')}>
                                {slots.map((item) => (
                                    <Chip key={item} selected={slot === item} onClick={() => setSlot(item)}>
                                        {item}
                                    </Chip>
                                ))}
                            </div>
                            {checked && errors.when && (
                                <p id="buyer-when-error" className="mt-1.5 text-sm font-medium text-sale">
                                    {t(errors.when)}
                                </p>
                            )}
                        </fieldset>
                    )}
                    {methods.length > 0 && (
                        <fieldset aria-describedby={checked && errors.payment ? 'buyer-payment-error' : undefined}>
                            <legend className="mb-2 text-sm font-semibold">{t('Payment method')}</legend>
                            <div className="flex flex-col gap-2">
                                {methods.map((method) => {
                                    const selected = payment === method;

                                    return (
                                        <label
                                            key={method}
                                            className={`press rounded-theme flex min-h-14 cursor-pointer items-start gap-3 border px-4 py-3 ${selected ? 'border-accent bg-accent/5' : checked && errors.payment ? 'border-sale' : 'border-line bg-bg hover:border-ink/40'}`}
                                        >
                                            <input
                                                type="radio"
                                                name="buyer-payment"
                                                value={method}
                                                checked={selected}
                                                onChange={() => buyerStore.set({ ...details, payment: method })}
                                                aria-invalid={checked && errors.payment ? true : undefined}
                                                className="mt-1 size-4 shrink-0 accent-accent"
                                            />
                                            <span className="flex min-w-0 flex-col gap-0.5">
                                                <span className="text-[0.95rem] font-semibold">{paymentLabel(method)}</span>
                                                {PAYMENT_HINTS[method] && <span className="text-xs text-pretty text-muted">{t(PAYMENT_HINTS[method])}</span>}
                                            </span>
                                        </label>
                                    );
                                })}
                            </div>
                            {checked && errors.payment && (
                                <p id="buyer-payment-error" className="mt-1.5 text-sm font-medium text-sale">
                                    {t(errors.payment)}
                                </p>
                            )}
                        </fieldset>
                    )}
                    <Field name="note" label={t('Note (optional)')}>
                        {(props) => <textarea {...props} rows={2} value={details.note} onChange={(event) => buyerStore.set({ ...details, note: event.target.value })} maxLength={300} placeholder={t('e.g. a good time to deliver')} />}
                    </Field>
                    <p className="text-xs text-pretty text-muted">{t('Kept on this device only, for your next order.')}</p>
                </form>
            )}

            {step === 'sent' && sentWith && (
                <div className="flex flex-col gap-5 px-5 py-6">
                    <div className="flex items-start gap-3">
                        <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-accent text-accent-ink">
                            <Check className="size-5" />
                        </span>
                        <div className="flex min-w-0 flex-col gap-1">
                            <p className="font-semibold">{t('Your order is copied')}</p>
                            <p className="text-sm text-pretty text-muted">
                                {sentWith.channel === 'instagram'
                                    ? t('Paste it in the Instagram chat that opened and send it. The shop confirms the order and payment there.')
                                    : sentWith.channel
                                      ? t('Send the message in the chat that opened (paste it if it is empty). The shop confirms the order and payment there.')
                                      : t('Send it to the shop in any chat. The shop confirms the order and payment there.')}
                            </p>
                        </div>
                    </div>
                    <pre className="rounded-theme max-h-64 overflow-auto border border-line bg-bg p-4 font-sans text-xs leading-relaxed whitespace-pre-wrap text-muted wrap-any">{sentWith.message}</pre>
                    <div className="flex flex-wrap gap-2">
                        <button
                            type="button"
                            onClick={async () => (await copy(sentWith.message)) && notify(t('Copied'))}
                            className="press focus-ring rounded-button flex h-11 items-center gap-2 border border-line px-4 text-sm font-semibold"
                        >
                            <Copy className="size-4" />
                            {t('Copy again')}
                        </button>
                        {sentWith.channel && (
                            <button
                                type="button"
                                onClick={() => sentWith.channel && openChat(catalog, sentWith.channel, sentWith.message, 'bag')}
                                className="press focus-ring rounded-button flex h-11 items-center gap-2 border border-line px-4 text-sm font-semibold"
                            >
                                <ChannelIcon channel={sentWith.channel} className="size-4" />
                                {t('Open the chat again')}
                            </button>
                        )}
                    </div>
                </div>
            )}
        </Sheet>
    );
}

function BagItem({ item, catalog, router }: { item: Resolved; catalog: Catalog; router: Router }) {
    const t = useT();
    const { line, product, orderable } = item;
    const [first, second] = catalog.shop.options;

    if (!product) {
        return (
            <li className="flex items-center justify-between gap-3 py-4">
                <p className="text-sm text-muted">{t('An item that is no longer in the shop')}</p>
                <button type="button" onClick={() => removeFromBag(line)} className="press focus-ring flex size-10 items-center justify-center rounded-full text-muted hover:bg-tint hover:text-ink" aria-label={t('Remove')}>
                    <Trash2 className="size-4" />
                </button>
            </li>
        );
    }

    const options = [line.size ? `${first}: ${line.size}` : null, line.color ? `${second}: ${line.color}` : null].filter(Boolean).join(', ');

    return (
        <li className="flex gap-4 py-4">
            <Link nav={router.nav} to={`p/${product.slug}`} className={`photo block w-20 shrink-0 overflow-hidden bg-tint ${orderable ? '' : 'sold-out'}`}>
                <ProductPhoto product={product} sizes="80px" />
            </Link>
            <div className="flex min-w-0 flex-1 flex-col gap-1">
                <div className="flex items-start justify-between gap-2">
                    <Link nav={router.nav} to={`p/${product.slug}`} className="focus-ring wrap-any line-clamp-2 text-sm leading-snug font-medium hover:underline">
                        {product.name}
                    </Link>
                    <button type="button" onClick={() => removeFromBag(line)} className="press focus-ring -mt-2 -mr-2 flex size-9 shrink-0 items-center justify-center rounded-full text-muted hover:bg-tint hover:text-ink" aria-label={`${t('Remove')}: ${product.name}`}>
                        <Trash2 className="size-4" />
                    </button>
                </div>
                {options && <p className="truncate text-xs text-muted">{options}</p>}
                <div className="mt-auto flex items-center justify-between gap-3 pt-1">
                    {orderable ? (
                        <QuantityStepper value={line.qty} onChange={(qty) => setQty(line, qty)} label={t('Quantity')} compact />
                    ) : (
                        <span className="text-xs font-semibold text-sale">{t('Sold out in this choice')}</span>
                    )}
                    <span className={`text-sm font-semibold tabular-nums ${orderable ? '' : 'text-muted line-through'}`}>{money(product.price * line.qty)}</span>
                </div>
            </div>
        </li>
    );
}

function Totals({ subtotal, delivery, pending = false }: { subtotal: number; delivery: number | null; pending?: boolean }) {
    const t = useT();

    return (
        <dl className="flex flex-col gap-1.5 text-sm">
            <div className="flex justify-between gap-4">
                <dt className="text-muted">{t('Items')}</dt>
                <dd className="tabular-nums">{money(subtotal)}</dd>
            </div>
            <div className="flex justify-between gap-4">
                <dt className="text-muted">{t('Delivery')}</dt>
                <dd className="text-right tabular-nums">{pending ? t('Depends on the city') : delivery !== null ? money(delivery) : t('Agreed in the chat')}</dd>
            </div>
            <div className="flex justify-between gap-4 pt-1 text-base font-semibold">
                <dt>{t('Total')}</dt>
                <dd className="tabular-nums">{money(subtotal + (delivery ?? 0))}</dd>
            </div>
        </dl>
    );
}

interface FieldProps {
    id: string;
    className: string;
    'aria-invalid': boolean | undefined;
    'aria-describedby': string | undefined;
}

function Field({ name, label, error, children }: { name: string; label: string; error?: string; children: (props: FieldProps) => ReactNode }) {
    const id = `buyer-${name}`;

    return (
        <div className="flex flex-col gap-1.5">
            <label htmlFor={id} className="text-sm font-semibold">
                {label}
            </label>
            {children({
                id,
                className: `rounded-theme min-h-12 w-full resize-none border bg-bg px-4 py-3 text-base outline-none placeholder:text-muted/70 focus:border-ink/50 ${error ? 'border-sale' : 'border-line'}`,
                'aria-invalid': error ? true : undefined,
                'aria-describedby': error ? `${id}-error` : undefined,
            })}
            {error && (
                <p id={`${id}-error`} className="text-sm font-medium text-sale">
                    {error}
                </p>
            )}
        </div>
    );
}

type BuyerField = 'name' | 'phone' | 'city' | 'address' | 'payment' | 'when';

/**
 * @param payment The method picked ('' none yet; 'none' when the shop lists no methods, so there is nothing to pick)
 * @param when The delivery day and time picked (null: not both yet; 'none' when the shop does not offer a choice)
 */
function validate(details: Buyer, payment: string, when: string | null): Partial<Record<BuyerField, string>> {
    const errors: Partial<Record<BuyerField, string>> = {};
    // Translated where shown (the keys are the website's own words).
    if (details.name.trim().length < 2) errors.name = 'Write your name';
    if (details.phone.replace(/\D/g, '').length < 9) errors.phone = 'Write a phone number we can call';
    if (details.city.trim().length < 2) errors.city = 'Write your city';
    if (details.address.trim().length < 4) errors.address = 'Write where to deliver';
    if (payment === '') errors.payment = 'Choose how to pay';
    if (when === null) errors.when = 'Choose the delivery day and time';

    return errors;
}

/** The next week's days a buyer can pick (ISO dates), from today when it is still before the same-day time. */
function deliveryDays(sameDayUntil: string | null): string[] {
    const now = new Date();
    const time = `${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}`;
    const first = sameDayUntil !== null && time < sameDayUntil ? 0 : 1;

    return Array.from({ length: 7 }, (_, index) => {
        const date = new Date(now.getFullYear(), now.getMonth(), now.getDate() + first + index);

        return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
    });
}

/** "Today", "Tomorrow", or the weekday with the date ("Wed, 9 Dec"). */
function dayName(iso: string, days: string[], lang: Lang, t: (key: string) => string): string {
    const [year, month, date] = iso.split('-').map(Number);
    const day = new Date(year, month - 1, date);
    const today = new Date();
    const offset = Math.round((day.getTime() - new Date(today.getFullYear(), today.getMonth(), today.getDate()).getTime()) / 86_400_000);

    if (offset === 0) {
        return t('Today');
    }

    if (offset === 1) {
        return t('Tomorrow');
    }

    return new Intl.DateTimeFormat(lang === 'ka' ? 'ka-GE' : 'en-GB', { weekday: 'short', day: 'numeric', month: 'short' }).format(day) || days[0];
}

/** Cities for the city field's suggestions (any other can be typed): Georgian, English. */
const CITIES: [string, string][] = [
    ['თბილისი', 'Tbilisi'],
    ['ბათუმი', 'Batumi'],
    ['ქუთაისი', 'Kutaisi'],
    ['რუსთავი', 'Rustavi'],
    ['გორი', 'Gori'],
    ['ზუგდიდი', 'Zugdidi'],
    ['ფოთი', 'Poti'],
    ['ქობულეთი', 'Kobuleti'],
    ['ხაშური', 'Khashuri'],
    ['სამტრედია', 'Samtredia'],
    ['ზესტაფონი', 'Zestaponi'],
    ['მარნეული', 'Marneuli'],
    ['თელავი', 'Telavi'],
    ['ახალციხე', 'Akhaltsikhe'],
    ['ოზურგეთი', 'Ozurgeti'],
    ['მცხეთა', 'Mtskheta'],
];

/** What happens next with each way of paying (bank details and payment links are sent in the chat, never shown here). */
const PAYMENT_HINTS: Record<string, string> = {
    cod: 'Pay the courier when the order arrives',
    bank_transfer: 'The shop sends the bank details in the chat',
    prepaid_link: 'The shop sends a payment link in the chat',
    cash: 'Pay in cash',
};
