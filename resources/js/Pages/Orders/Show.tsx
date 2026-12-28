import { confirmDialog, copyDialog } from '@/Components/ui/Dialogs';
import { SegmentedControl } from '@/Components/ui/SegmentedControl';
import { Link, router, usePage } from '@inertiajs/react';
import {
    AtSign,
    Check,
    Copy,
    ExternalLink,
    MapPin,
    MessageCircle,
    MessagesSquare,
    Package,
    Pencil,
    Phone,
    StickyNote,
    Trash2,
    TriangleAlert,
    Truck,
    UserRound,
} from 'lucide-react';
import { useEffect, useState, type CSSProperties, type ReactNode } from 'react';
import {
    CHANNELS,
    ChannelIcon,
    COURIERS,
    PAYMENT_STATUSES,
    PAYMENT_TYPES,
    STATUSES,
    PaymentBadge,
    type OrderCardData,
    type OrderStatus,
    type PaymentStatus,
} from '@/Components/orders/shared';
import { OrderProgress } from '@/Components/orders/OrderProgress';
import { OnwayRestrictions, OnwayValueWarning } from '@/Components/orders/OnwayRestrictions';
import { WeightBrackets } from '@/Components/orders/WeightBrackets';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { Button, LinkButton, buttonClasses } from '@/Components/ui/Button';
import { GLOSS } from '@/Components/ui/Glass';
import { Group, Row } from '@/Components/ui/Group';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { formatMoney } from '@/lib/money';

interface BuyerMessage {
    key: 'confirmed' | 'payment' | 'sent' | 'thanks';
    label: string;
    text: string;
    suggested: boolean;
}

interface TimelineEntry {
    id: number;
    type: string;
    title: string;
    detail: string | null;
    actor: string | null;
    time: string;
    status: OrderStatus | null;
}

interface OrderDetail extends OrderCardData {
    transitions: OrderStatus[];
    isEditable: boolean;
    paymentOptions: PaymentStatus[];
    items: { id: number; name: string; variant: string | null; qty: number; unitPrice: number; lineTotal: number; fromCatalog: boolean }[];
    subtotal: number;
    discount: number;
    deliveryFee: number;
    profit: number | null;
    cost: number | null;
    customer: { id: number; name: string; phone: string | null; phoneE164: string | null; instagram: string | null; isRisky: boolean; refusedCount: number; ordersCount: number } | null;
    deliveryAddress: string | null;
    shippingMethod: string | null;
    isPickup: boolean;
    fulfilledElsewhere: boolean;
    fulfillmentService: string | null;
    note: string | null;
    createdBy: string | null;
    createdAtFull: string;
    deliveredAt: string | null;
    chatId: number | null;
    timeline: TimelineEntry[];
    messages: { ka: BuyerMessage[]; en: BuyerMessage[] };
}

interface Props {
    order: OrderDetail;
    canEdit: boolean;
    canDelete: boolean;
    hasPaymentDetails: boolean;
    canEditShop: boolean;
    onway: { connected: boolean; parcelWeight: number | null; unweightedItems: string[] };
}


export default function OrderShow({ order, canEdit, canDelete, hasPaymentDetails, canEditShop, onway }: Props) {
    const { features } = usePage().props;
    const t = useT();

    const destroy = async () => {
        if (await confirmDialog({ message: t('Delete order #:number? This cannot be undone.', { number: order.number }), confirmLabel: t('Delete') })) {
            router.delete(route('orders.destroy', order.id));
        }
    };

    return (
        // A comfortable reading width instead of stretching across a wide monitor.
        <Page>
            <PageHeader
                back={{ href: route('orders.index'), label: t('Orders') }}
                title={t('Order #:number', { number: order.number })}
                subtitle={
                    <span className="inline-flex flex-wrap items-center gap-x-2">
                        <span>{order.createdAtFull}</span>
                        <span aria-hidden="true">·</span>
                        <span className="inline-flex items-center gap-1.5">
                            <ChannelIcon channel={order.channel} className="size-4" />
                            {t(CHANNELS[order.channel])}
                        </span>
                        {order.shopifyName && (
                            <>
                                <span aria-hidden="true">·</span>
                                <span>Shopify {order.shopifyName}</span>
                            </>
                        )}
                    </span>
                }
                actions={
                    canEdit && (
                        <LinkButton href={route('orders.edit', order.id)} variant="secondary" size="sm" icon={<Pencil className="size-4" />}>
                            {t('Edit')}
                        </LinkButton>
                    )
                }
            />

            {/* Desktop: what happens next on the left, the buyer and the money on the right.
                The side column is display:contents on phones so the most used cards come first. */}
            <div className="flex flex-col gap-6 lg:grid lg:grid-cols-[minmax(0,1fr)_23rem] lg:items-start lg:gap-8 xl:grid-cols-[minmax(0,1fr)_25rem]">
                <div className="contents lg:flex lg:flex-col lg:gap-5">
                    <OrderProgress order={order} className="order-first lg:order-0" />

                    {order.customer?.isRisky && (
                        <div role="note" className="order-1 flex items-start gap-3 rounded-xl bg-warning-soft p-4 text-warning lg:order-0">
                            <TriangleAlert className="mt-0.5 size-5 shrink-0" aria-hidden="true" />
                            <div>
                                <p className="text-callout font-semibold">{t('This buyer sent back :count orders', { count: order.customer.refusedCount })}</p>
                                <p className="mt-0.5 text-footnote text-fg-2">{t('They did not accept the parcel or returned it later. Ask them to pay before you send the next order, so you do not lose the delivery cost again.')}</p>
                            </div>
                        </div>
                    )}

                    <ItemsCard order={order} />
                    <TimelineCard entries={order.timeline} />
                </div>

                <div className="contents lg:sticky lg:top-6 lg:flex lg:flex-col lg:gap-5">
                    <MessageCard order={order} hasPaymentDetails={hasPaymentDetails} canEditShop={canEditShop} />
                    <BuyerCard order={order} />
                    <PaymentCard order={order} />
                    <DeliveryCard order={order} />
                    {/* Delivery services are switched off for now (config/features.php). */}
                    {features.deliveryServices && <OnwayCard order={order} onway={onway} />}

                    <div className="order-last flex flex-wrap gap-2 lg:order-0">
                        {order.chatId && (
                            <LinkButton href={route('inbox.show', order.chatId)} variant="secondary" icon={<MessagesSquare className="size-4.5" />}>
                                {t('Open the chat')}
                            </LinkButton>
                        )}
                        {canDelete && (
                            <Button variant="danger-soft" onClick={destroy} icon={<Trash2 className="size-4.5" />}>
                                {t('Delete order')}
                            </Button>
                        )}
                    </div>
                </div>
            </div>
        </Page>
    );
}

function Card({ title, aside, children, className }: { title?: ReactNode; aside?: ReactNode; children: ReactNode; className?: string }) {
    return (
        <section className={cn('flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card', className)}>
            {(title || aside) && (
                <div className="flex items-center justify-between gap-3">
                    {title && <h2 className="text-headline text-fg">{title}</h2>}
                    {aside}
                </div>
            )}
            {children}
        </section>
    );
}

/**
 * A ready message for the buyer: pick one (the one that fits the order's step is preselected), check it, copy or open the chat.
 */
function MessageCard({ order, hasPaymentDetails, canEditShop }: { order: OrderDetail; hasPaymentDetails: boolean; canEditShop: boolean }) {
    const t = useT();
    const [language, setLanguage] = useState<'ka' | 'en'>('ka');
    const messages = order.messages[language];
    const [key, setKey] = useState<BuyerMessage['key']>(() => messages.find((message) => message.suggested)?.key ?? messages[0].key);
    const current = messages.find((message) => message.key === key) ?? messages[0];
    const [text, setText] = useState(current.text);
    const [copied, setCopied] = useState(false);

    // The order changed (status, tracking) or another message/language was picked: start from the new text.
    useEffect(() => setText(current.text), [current.text]);

    // Moving the order on preselects the message that fits the new step.
    useEffect(() => {
        const suggested = order.messages.ka.find((message) => message.suggested)?.key;

        if (suggested) {
            setKey(suggested);
        }
    }, [order.status, order.messages.ka]);

    useEffect(() => {
        if (!copied) {
            return;
        }

        const timer = window.setTimeout(() => setCopied(false), 2000);

        return () => window.clearTimeout(timer);
    }, [copied]);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(text);
            setCopied(true);
        } catch {
            void copyDialog({ title: t('Copy the message'), text });
        }
    };

    const phone = order.customer?.phoneE164;
    const whatsapp = phone ? `https://wa.me/${phone.replace('+', '')}?text=${encodeURIComponent(text)}` : null;
    const instagram = order.customer?.instagram ? `https://ig.me/m/${order.customer.instagram}` : null;

    return (
        <Card
            title={t('Message to the buyer')}
            aside={
                <SegmentedControl<'ka' | 'en'> label={t('Language')} value={language} onChange={setLanguage} options={[{ value: 'ka', label: 'ქარ' }, { value: 'en', label: 'EN' }]} className="min-w-28" />
            }
            className="order-2 lg:order-0"
        >
            <div role="radiogroup" aria-label={t('Message')} className="flex flex-wrap gap-1.5">
                {messages.map((message) => (
                    <button
                        key={message.key}
                        type="button"
                        role="radio"
                        aria-checked={message.key === key}
                        onClick={() => setKey(message.key)}
                        className={cn(
                            'pressable inline-flex h-8 shrink-0 items-center gap-1.5 rounded-full px-3 text-footnote font-semibold ring-1 ring-inset transition-colors duration-150',
                            message.key === key ? 'bg-fg text-canvas ring-transparent' : 'text-fg-2 ring-separator hover:bg-fg/4.5 hover:text-fg',
                        )}
                    >
                        {message.label}
                        {message.suggested && message.key !== key && <span className="size-1.5 rounded-full bg-success" aria-label={t('Fits now')} />}
                    </button>
                ))}
            </div>

            {key === 'payment' && !hasPaymentDetails && (
                <p className="rounded-xl bg-warning-soft p-3.5 text-footnote text-warning">
                    {t('Your bank details are not saved yet.')}{' '}
                    {canEditShop && (
                        <Link prefetch href={`${route('settings.shop')}#payments`} className="font-semibold underline underline-offset-2">
                            {t('Add them in Shop details')}
                        </Link>
                    )}
                </p>
            )}

            <label className="sr-only" htmlFor="buyer-message">
                {t('Message to the buyer')}
            </label>
            <textarea
                id="buyer-message"
                rows={Math.min(12, Math.max(5, text.split('\n').length + 1))}
                value={text}
                onChange={(event) => setText(event.target.value)}
                className="resize-y rounded-lg border border-transparent bg-surface-2 px-4 py-3 text-callout text-fg outline-none transition-[border-color,background-color,box-shadow] duration-150 focus:border-accent focus:bg-surface focus:shadow-[0_0_0_4px_var(--accent-soft)]"
            />

            <div className="flex flex-wrap gap-2">
                <Button onClick={copy} icon={copied ? <Check className="size-4.5" /> : <Copy className="size-4.5" />} className="flex-1">
                    {copied ? t('Copied') : t('Copy')}
                </Button>
                {whatsapp && (
                    <a
                        href={whatsapp}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="pressable inline-flex h-12 flex-1 items-center justify-center gap-2 rounded-lg bg-[#25d366]/15 px-5 text-callout font-semibold text-[#128c4a] hover:bg-[#25d366]/25 dark:text-[#4ade80]"
                    >
                        WhatsApp
                        <ExternalLink className="size-4" aria-hidden="true" />
                    </a>
                )}
                {instagram && (
                    <a href={instagram} target="_blank" rel="noopener noreferrer" className="pressable inline-flex h-12 flex-1 items-center justify-center gap-2 rounded-lg bg-surface-2 px-5 text-callout font-semibold text-fg hover:bg-surface-3">
                        Instagram
                        <ExternalLink className="size-4" aria-hidden="true" />
                    </a>
                )}
            </div>
        </Card>
    );
}

function ItemsCard({ order }: { order: OrderDetail }) {
    const t = useT();
    const locale = useLocale();

    return (
        <Card title={t('Items')} className="order-3 lg:order-0">
            <ul className="flex flex-col gap-3">
                {order.items.map((item) => (
                    <li key={item.id} className="flex items-start gap-3">
                        <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-surface-2 text-footnote font-semibold text-fg-2 tabular-nums">{item.qty}×</span>
                        <div className="flex min-w-0 flex-1 flex-col">
                            <span className="text-callout font-medium text-fg">{item.name}</span>
                            <span className="text-footnote text-fg-3 tabular-nums">
                                {[item.variant, item.qty > 1 ? t(':price each', { price: formatMoney(item.unitPrice, locale) }) : null, item.fromCatalog ? null : t('not from the catalog')].filter(Boolean).join(' · ')}
                            </span>
                        </div>
                        <span className="shrink-0 text-callout font-semibold text-fg tabular-nums">{formatMoney(item.lineTotal, locale)}</span>
                    </li>
                ))}
            </ul>

            <dl className="flex flex-col gap-1.5 border-t border-separator pt-3 text-callout">
                <SumRow label={t('Items')} value={formatMoney(order.subtotal, locale)} />
                {order.discount > 0 && <SumRow label={t('Discount')} value={`−${formatMoney(order.discount, locale)}`} />}
                <SumRow label={t('Delivery')} value={order.deliveryFee > 0 ? formatMoney(order.deliveryFee, locale) : t('Free')} />
                <SumRow label={t('Total')} value={formatMoney(order.total, locale)} strong />
                {order.profit !== null && (
                    <SumRow
                        label={t('Profit')}
                        value={formatMoney(order.profit, locale)}
                        hint={order.cost !== null ? t('items cost :cost', { cost: formatMoney(order.cost, locale) }) : undefined}
                        tone={order.profit >= 0 ? 'text-success' : 'text-danger'}
                    />
                )}
            </dl>
        </Card>
    );
}

function SumRow({ label, value, strong = false, hint, tone }: { label: string; value: string; strong?: boolean; hint?: string; tone?: string }) {
    return (
        <div className={cn('flex items-baseline justify-between gap-3', strong && 'pt-1')}>
            <dt className={cn(strong ? 'font-semibold text-fg' : 'text-fg-2')}>
                {label}
                {hint && <span className="ml-1.5 text-footnote text-fg-3">{hint}</span>}
            </dt>
            <dd className={cn('tabular-nums', strong ? 'text-headline text-fg' : 'text-fg', tone)}>{value}</dd>
        </div>
    );
}

function BuyerCard({ order }: { order: OrderDetail }) {
    const t = useT();
    const customer = order.customer;

    if (!customer) {
        return null;
    }

    return (
        <Group
            title={t('Buyer')}
            footer={customer.ordersCount > 1 ? t(':count orders from this buyer', { count: customer.ordersCount }) : t('First order from this buyer')}
            className="order-4 lg:order-0"
        >
            <Row icon={<UserRound />} iconTint="bg-success" label={customer.name} href={route('customers.show', customer.id)} />
            {customer.phoneE164 && (
                <Row
                    icon={<Phone />}
                    iconTint="bg-[#34c759]"
                    label={customer.phone}
                    trailing={
                        <span className="-mr-1.5 flex shrink-0 items-center gap-1">
                            <a href={`tel:${customer.phoneE164}`} className="pressable flex size-10 items-center justify-center rounded-full text-accent hover:bg-surface-2" aria-label={t('Call')}>
                                <Phone className="size-5" />
                            </a>
                            <a
                                href={`https://wa.me/${customer.phoneE164.replace('+', '')}`}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="pressable flex size-10 items-center justify-center rounded-full text-accent hover:bg-surface-2"
                                aria-label="WhatsApp"
                            >
                                <MessageCircle className="size-5" />
                            </a>
                        </span>
                    }
                />
            )}
            {customer.instagram && <Row icon={<AtSign />} iconTint="bg-[#d62976]" label={`@${customer.instagram}`} />}
        </Group>
    );
}

function PaymentCard({ order }: { order: OrderDetail }) {
    const t = useT();
    const locale = useLocale();
    const [saving, setSaving] = useState<PaymentStatus | null>(null);

    const set = (status: PaymentStatus) => {
        setSaving(status);
        router.patch(route('orders.payment', order.id), { payment_status: status }, { preserveScroll: true, onFinish: () => setSaving(null) });
    };

    // The buttons say what happened: "Payment arrived", "Courier paid us".
    const actions: Partial<Record<PaymentStatus, string>> =
        order.paymentType === 'cod'
            ? { cod_collected_by_courier: 'Courier took the cash', cod_received: 'Courier paid us' }
            : { paid: 'Payment arrived' };

    const choices = order.paymentOptions.filter((status) => status !== order.paymentStatus && actions[status]);

    return (
        <Card title={t('Payment')} aside={<PaymentBadge status={order.paymentStatus} />} className="order-5 lg:order-0">
            <p className="-mt-2 text-callout text-fg-2">
                {t(PAYMENT_TYPES[order.paymentType])} · <span className="font-semibold text-fg tabular-nums">{formatMoney(order.total, locale)}</span>
            </p>
            {(choices.length > 0 || order.paymentStatus !== 'unpaid') && (
                <div className="flex flex-wrap gap-2">
                    {choices.map((status) => (
                        <Button key={status} variant="secondary" size="sm" onClick={() => set(status)} loading={saving === status} icon={<Check className="size-4" />} className="flex-1">
                            {t(actions[status] ?? PAYMENT_STATUSES[status].label)}
                        </Button>
                    ))}
                    {order.paymentStatus !== 'unpaid' && (
                        <Button variant="ghost" size="sm" onClick={() => set('unpaid')} loading={saving === 'unpaid'} className="text-fg-2">
                            {t('Not paid yet')}
                        </Button>
                    )}
                </div>
            )}
        </Card>
    );
}

function DeliveryCard({ order }: { order: OrderDetail }) {
    const t = useT();

    return (
        <Group title={t('Delivery')} className="order-6 lg:order-0">
            {order.isPickup ? (
                <Row icon={<MapPin />} iconTint="bg-[#ff9f0a]" label={t('Collects it in person')} detail={order.shippingMethod ?? undefined} />
            ) : (
                <Row icon={<MapPin />} iconTint="bg-[#ff9f0a]" label={order.deliveryAddress ?? t('No address yet')} detail={order.city ?? undefined} />
            )}
            {!order.isPickup && order.shippingMethod && (
                <Row icon={<Package />} iconTint="bg-[#5e5ce6]" label={order.shippingMethod} detail={t('Shipping chosen at checkout')} />
            )}
            {order.fulfilledElsewhere ? (
                <Row
                    icon={<Truck />}
                    iconTint="bg-[#0ea5a4]"
                    label={order.fulfillmentService ? t('Shipped by :service', { service: order.fulfillmentService }) : t('Shipped by an outside fulfillment service')}
                    detail={t('Its updates come in from Shopify by themselves')}
                />
            ) : (
                !order.isPickup && (
                    <Row
                        icon={<Truck />}
                        iconTint="bg-[#0ea5a4]"
                        label={order.courier ? t(COURIERS[order.courier]) : t('Courier not chosen')}
                        // Older orders may carry a tracking number; new ones are simply marked as handed to the courier.
                        detail={order.trackingNumber ? t('Tracking number :number', { number: order.trackingNumber }) : undefined}
                    />
                )
            )}
            {order.note && <Row icon={<StickyNote />} iconTint="bg-fg-3" label={<span className="whitespace-pre-line">{order.note}</span>} />}
        </Group>
    );
}

/** Sending the order with Onway.ge, once the shop connected its account (Settings → Delivery), and calling it back. */
function OnwayCard({ order, onway }: { order: OrderDetail; onway: { connected: boolean; parcelWeight: number | null; unweightedItems: string[] } }) {
    const connected = onway.connected;
    const t = useT();
    const locale = useLocale();
    const [busy, setBusy] = useState(false);
    // Known from the products' weights, or picked here when a product has none (never guessed).
    const [weight, setWeight] = useState('');
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const withOnway = order.courier === 'onway' && order.trackingNumber !== null && order.courierStatus !== 'cancelled';
    const canSend =
        connected &&
        !withOnway &&
        !order.isPickup &&
        !order.fulfilledElsewhere &&
        ['new', 'confirmed', 'packed'].includes(order.status) &&
        (order.trackingNumber === null || order.courierStatus === 'cancelled');
    const collects = order.paymentType === 'cod' && order.paymentStatus !== 'paid' && order.paymentStatus !== 'cod_received' ? order.total : 0;

    if (!withOnway && !canSend) {
        return null;
    }

    const options = { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) };

    const send = async () => {
        const question =
            collects > 0
                ? t('Send order #:number with Onway.ge? The courier collects :amount from the buyer.', { number: order.number, amount: formatMoney(collects, locale) })
                : t('Send order #:number with Onway.ge? It is already paid, so the courier collects nothing.', { number: order.number });

        if (await confirmDialog({ message: question, confirmLabel: t('Send'), destructive: false })) {
            router.post(route('orders.onway.send', order.id), onway.parcelWeight === null ? { weight } : {}, options);
        }
    };

    const cancel = async () => {
        if (await confirmDialog({ message: t('Cancel the Onway.ge delivery of order #:number?', { number: order.number }), confirmLabel: t('Yes, cancel it'), cancelLabel: t('No, keep it') })) {
            router.delete(route('orders.onway.cancel', order.id), options);
        }
    };

    return (
        <Card title="Onway.ge" className="order-6 lg:order-0">
            {withOnway ? (
                <>
                    <p className="text-callout text-fg">{t('Tracking number :number', { number: order.trackingNumber ?? '' })}</p>
                    <div className="flex flex-wrap gap-2">
                        <a href="https://onway.ge" target="_blank" rel="noreferrer" className={buttonClasses('secondary', 'sm')}>
                            <ExternalLink className="size-4" aria-hidden="true" />
                            {t('Track on onway.ge')}
                        </a>
                        <Button variant="danger-soft" size="sm" loading={busy} onClick={cancel}>
                            {t('Cancel Onway delivery')}
                        </Button>
                    </div>
                </>
            ) : (
                <>
                    {onway.parcelWeight === null ? (
                        <>
                            <p role="note" className="text-footnote text-fg-2">
                                {onway.unweightedItems.length > 0
                                    ? t('Add a weight to :names, or pick the parcel weight yourself.', { names: onway.unweightedItems.join(', ') })
                                    : t('Pick the parcel weight.')}
                            </p>
                            <WeightBrackets value={weight} onChange={setWeight} allowOther error={errors.weight} />
                        </>
                    ) : (
                        <p className="text-footnote text-fg-2">{t('Parcel weight: up to :kg kg', { kg: String(onway.parcelWeight) })}</p>
                    )}
                    <OnwayValueWarning total={order.total} />
                    <p className="text-footnote text-fg-3">{t('Onway’s fee is billed to you, not to the buyer.')}</p>
                    <OnwayRestrictions />
                    <Button loading={busy} onClick={send} disabled={onway.parcelWeight === null && weight === ''} icon={<Truck className="size-4.5" />}>
                        {t('Send with Onway')}
                    </Button>
                </>
            )}
        </Card>
    );
}

/** Everything that happened to the order, newest first, with who did it. */
function TimelineCard({ entries }: { entries: TimelineEntry[] }) {
    const t = useT();

    return (
        <Card title={t('History')} className="order-last lg:order-0">
            <ol className="flex flex-col">
                {entries.map((entry, index) => (
                    <li key={entry.id} className="relative flex gap-3 pb-4 last:pb-0">
                        {index < entries.length - 1 && <span className="absolute top-6 bottom-0 left-2.75 w-px bg-separator" aria-hidden="true" />}
                        <span
                            className="relative mt-0.5 flex size-5.75 shrink-0 items-center justify-center rounded-full bg-surface-2"
                            style={entry.status ? ({ '--tone': GLOSS[STATUSES[entry.status].tone] } as CSSProperties) : undefined}
                            aria-hidden="true"
                        >
                            <span className={cn('size-2 rounded-full', entry.status ? 'bg-(--tone)' : 'bg-fg-3')} />
                        </span>
                        <div className="flex min-w-0 flex-1 flex-col">
                            <span className="text-callout text-fg">{entry.title}</span>
                            {entry.detail && <span className="text-footnote text-fg-2 tabular-nums">{entry.detail}</span>}
                            <span className="text-footnote text-fg-3">{[entry.time, entry.actor].filter(Boolean).join(' · ')}</span>
                        </div>
                    </li>
                ))}
            </ol>
        </Card>
    );
}
