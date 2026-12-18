import { Link } from '@inertiajs/react';
import { ArrowRight, Ban, Check, ChevronDown, CircleDashed, ClipboardCheck, PackageCheck, Phone, RotateCcw, Truck, TriangleAlert, type LucideIcon } from 'lucide-react';
import type { CSSProperties } from 'react';
import { BrandIcon } from '@/Components/icons/BrandIcon';
import { GLOSS, type GlossTone } from '@/Components/ui/Glass';
import { Spinner } from '@/Components/ui/Spinner';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { formatMoney } from '@/lib/money';

export type OrderStatus = 'new' | 'confirmed' | 'packed' | 'sent' | 'delivered' | 'returned' | 'cancelled';
export type PaymentType = 'cod' | 'prepaid_link' | 'bank_transfer' | 'cash';
export type PaymentStatus = 'unpaid' | 'paid' | 'cod_collected_by_courier' | 'cod_received';
export type Courier = 'trackings' | 'onway' | 'manual' | 'other';
export type OrderChannel = 'instagram' | 'facebook' | 'whatsapp' | 'viber' | 'phone' | 'shopify' | 'other';

/** A row in the list or a card on the board. */
export interface OrderCardData {
    id: number;
    number: number;
    /** Shopify's name of the order ("#1001"), for orders placed in Shopify. */
    shopifyName: string | null;
    status: OrderStatus;
    next: OrderStatus | null;
    /** Where the order can go from here. */
    transitions: OrderStatus[];
    deliveredAt: string | null;
    channel: OrderChannel;
    customerName: string;
    phone: string | null;
    city: string | null;
    isRisky: boolean;
    summary: string;
    moreItems: number;
    itemsCount: number;
    total: number;
    paymentType: PaymentType;
    paymentStatus: PaymentStatus;
    awaitingPayment: boolean;
    courier: Courier | null;
    trackingNumber: string | null;
    courierStatus?: string | null;
    createdAt: string;
    date: string;
}

/**
 * Each status has a color and an icon, used the same way on badges, board columns and the timeline.
 * `action` is the wording of the button that moves an order into this status.
 */
export const STATUSES: Record<OrderStatus, { label: string; action: string; tone: GlossTone; icon: LucideIcon }> = {
    new: { label: 'New', action: 'Reopen', tone: 'blue', icon: CircleDashed },
    confirmed: { label: 'Confirmed', action: 'Confirm', tone: 'steel', icon: ClipboardCheck },
    packed: { label: 'Packed', action: 'Mark packed', tone: 'amber', icon: PackageCheck },
    sent: { label: 'With courier', action: 'Hand to courier', tone: 'teal', icon: Truck },
    delivered: { label: 'Delivered', action: 'Mark delivered', tone: 'green', icon: Check },
    returned: { label: 'Returned', action: 'Mark returned', tone: 'rose', icon: RotateCcw },
    cancelled: { label: 'Cancelled', action: 'Cancel order', tone: 'slate', icon: Ban },
};

/** The happy path, drawn as steps on the order page. */
export const FLOW: OrderStatus[] = ['new', 'confirmed', 'packed', 'sent', 'delivered'];

export const PAYMENT_TYPES: Record<PaymentType, string> = {
    cod: 'Cash on delivery',
    bank_transfer: 'Bank transfer',
    prepaid_link: 'Payment link',
    cash: 'Cash',
};

/** The same, short enough for a table column. */
export const PAYMENT_TYPES_SHORT: Record<PaymentType, string> = {
    cod: 'On delivery',
    bank_transfer: 'Transfer',
    prepaid_link: 'By link',
    cash: 'Cash',
};

export const PAYMENT_STATUSES: Record<PaymentStatus, { label: string; tone: 'neutral' | 'success' | 'warning' | 'accent' }> = {
    unpaid: { label: 'Not paid', tone: 'warning' },
    paid: { label: 'Paid', tone: 'success' },
    cod_collected_by_courier: { label: 'Cash with the courier', tone: 'accent' },
    cod_received: { label: 'Cash received', tone: 'success' },
};

export const COURIERS: Record<Courier, string> = {
    trackings: 'Trackings.ge',
    onway: 'Onway.ge',
    manual: 'Own delivery',
    other: 'Other courier',
};

export const CHANNELS: Record<OrderChannel, string> = {
    instagram: 'Instagram',
    facebook: 'Facebook',
    whatsapp: 'WhatsApp',
    viber: 'Viber',
    phone: 'Phone call',
    shopify: 'Shopify',
    other: 'Other',
};

/** Where the order came from: the network's own logo, a phone for a call, nothing for "other". */
export function ChannelIcon({ channel, className }: { channel: OrderChannel; className?: string }) {
    const t = useT();

    if (channel === 'other') {
        return null;
    }

    if (channel === 'phone') {
        return <Phone className={cn('text-fg-3', className)} strokeWidth={2.2} aria-label={t(CHANNELS.phone)} />;
    }

    return <BrandIcon brand={channel} className={className} />;
}

function toneStyle(status: OrderStatus): CSSProperties {
    return { '--tone': GLOSS[STATUSES[status].tone] } as CSSProperties;
}

/** A tinted pill with the status' icon. */
export function StatusBadge({ status, className }: { status: OrderStatus; className?: string }) {
    const t = useT();
    const meta = STATUSES[status];

    return (
        <span
            style={toneStyle(status)}
            className={cn(
                'inline-flex h-6 shrink-0 items-center gap-1 rounded-full bg-[color-mix(in_oklab,var(--tone)_14%,transparent)] px-2 text-caption font-semibold text-(--tone)',
                className,
            )}
        >
            <meta.icon className="size-3.5" strokeWidth={2.4} aria-hidden="true" />
            {t(meta.label)}
        </span>
    );
}

/** A small colored dot for a status, used in tabs and column headers. */
export function StatusDot({ status, className }: { status: OrderStatus; className?: string }) {
    return <span style={toneStyle(status)} className={cn('size-2 shrink-0 rounded-full bg-(--tone)', className)} aria-hidden="true" />;
}

const PAYMENT_TONES = {
    neutral: 'bg-surface-2 text-fg-2',
    success: 'bg-success-soft text-success',
    warning: 'bg-warning-soft text-warning',
    accent: 'bg-accent-soft text-accent',
};

export function PaymentBadge({ status, className }: { status: PaymentStatus; className?: string }) {
    const t = useT();
    const meta = PAYMENT_STATUSES[status];

    return <span className={cn('inline-flex h-6 shrink-0 items-center rounded-full px-2 text-caption font-semibold', PAYMENT_TONES[meta.tone], className)}>{t(meta.label)}</span>;
}

/**
 * New → Confirmed → Packed → Sent → Delivered, with the steps done so far filled in.
 * Returned and cancelled orders show where they stopped.
 */
export function StatusSteps({
    status,
    className,
    allowed = [],
    onPick,
    busy = null,
}: {
    status: OrderStatus;
    className?: string;
    /** Steps the order may move to; with onPick they become buttons (tap "Confirmed" to put it back there). */
    allowed?: OrderStatus[];
    onPick?: (status: OrderStatus) => void;
    /** The step being saved right now. */
    busy?: OrderStatus | null;
}) {
    const t = useT();
    const reached = status === 'returned' ? FLOW.indexOf('sent') : status === 'cancelled' ? -1 : FLOW.indexOf(status);
    // The whole track takes the current status' color (rose once returned).
    const tone = toneStyle(status);

    return (
        <ol className={cn('flex items-start', className)} aria-label={t('Progress')} style={tone}>
            {FLOW.map((step, index) => {
                const done = index <= reached;
                const current = index === reached && status !== 'returned';
                const meta = STATUSES[step];
                const pickable = onPick !== undefined && step !== status && allowed.includes(step);

                const content = (
                    <>
                        <div className="flex w-full items-center">
                            <span className={cn('h-0.5 flex-1 rounded-full', index === 0 ? 'opacity-0' : done ? 'bg-(--tone)' : 'bg-surface-3')} />
                            <span
                                className={cn(
                                    'flex size-7 shrink-0 items-center justify-center rounded-full transition-[background-color,color,transform,box-shadow] duration-200',
                                    done ? 'bg-(--tone) text-white' : 'bg-surface-2 text-fg-3',
                                    current && 'shadow-[0_0_0_4px_color-mix(in_oklab,var(--tone)_22%,transparent)]',
                                    pickable && 'group-hover/step:scale-110 group-hover/step:shadow-[0_0_0_4px_color-mix(in_oklab,var(--tone)_18%,transparent)]',
                                    pickable && !done && 'group-hover/step:text-fg',
                                )}
                            >
                                {busy === step ? <Spinner /> : <meta.icon className="size-3.5" strokeWidth={2.6} aria-hidden="true" />}
                            </span>
                            <span className={cn('h-0.5 flex-1 rounded-full', index === FLOW.length - 1 ? 'opacity-0' : index < reached ? 'bg-(--tone)' : 'bg-surface-3')} />
                        </div>
                        {/* Phones: five labels cannot fit, so only the current step is spelled out (whole, not cut); the rest stay for screen readers. */}
                        <span
                            className={cn(
                                'max-w-full truncate px-0.5 text-caption',
                                done ? 'font-semibold text-fg' : 'text-fg-3',
                                pickable && 'group-hover/step:text-fg',
                                current ? 'max-sm:max-w-none max-sm:overflow-visible' : 'max-sm:sr-only',
                                current && index === 0 && 'max-sm:self-start',
                                current && index === FLOW.length - 1 && 'max-sm:self-end',
                            )}
                        >
                            {t(meta.label)}
                        </span>
                    </>
                );

                return (
                    <li key={step} className="flex min-w-0 flex-1" aria-current={current ? 'step' : undefined}>
                        {pickable ? (
                            <button
                                type="button"
                                onClick={() => onPick(step)}
                                disabled={busy !== null}
                                title={t('Move to “:status”', { status: t(meta.label) })}
                                className="group/step pressable flex min-w-0 flex-1 cursor-pointer flex-col items-center gap-1.5 rounded-lg py-1 outline-none focus-visible:ring-2 focus-visible:ring-accent disabled:cursor-wait"
                            >
                                {content}
                            </button>
                        ) : (
                            <div className="flex min-w-0 flex-1 flex-col items-center gap-1.5 py-1">{content}</div>
                        )}
                    </li>
                );
            })}
        </ol>
    );
}

/** The payment state worth showing on a row: only what needs attention or confirms money arrived. */
function PaymentHint({ order }: { order: OrderCardData }) {
    if (order.awaitingPayment) {
        return <PaymentBadge status="unpaid" />;
    }

    if (order.paymentStatus === 'cod_collected_by_courier' || (order.paymentType !== 'cod' && order.paymentStatus === 'paid')) {
        return <PaymentBadge status={order.paymentStatus} />;
    }

    return null;
}

/**
 * One order as a row of the list. Phones: name and total on top, what was bought below, status and the next-step
 * button at the bottom. Wide screens: one line per order, columns aligned like a table, so a day's orders scan fast.
 */
export function OrderRow({
    order,
    onAdvance,
    advancing = false,
    expanded,
    onToggle,
}: {
    order: OrderCardData;
    onAdvance?: (order: OrderCardData) => void;
    advancing?: boolean;
    /** With onToggle: an arrow that opens the order's progress window under the row. */
    expanded?: boolean;
    onToggle?: () => void;
}) {
    const t = useT();
    const locale = useLocale();
    const meta = STATUSES[order.status];

    return (
        <div className="group relative flex flex-col gap-2 px-4 py-3.5 transition-colors duration-100 hover:bg-surface-2/50 md:grid md:grid-cols-[3rem_minmax(0,1fr)_10.5rem_6rem_13.5rem] md:items-center md:gap-4 md:py-3">
            <Link prefetch href={route('orders.show', order.id)} className="absolute inset-0" aria-label={t('Order #:number, :name', { number: order.number, name: order.customerName })} />

            {/* Status icon (wide screens): the order's step at a glance, in its color. */}
            <span
                style={toneStyle(order.status)}
                className="hidden size-10 items-center justify-center rounded-lg bg-[color-mix(in_oklab,var(--tone)_14%,transparent)] text-(--tone) md:flex"
                aria-hidden="true"
            >
                <meta.icon className="size-5" strokeWidth={2.2} />
            </span>

            <div className="flex min-w-0 flex-col gap-0.5">
                <div className="flex items-center justify-between gap-3 md:justify-start">
                    <p className="flex min-w-0 items-center gap-1.5 text-callout font-semibold text-fg">
                        <ChannelIcon channel={order.channel} className="size-4 shrink-0" />
                        <span className="truncate">{order.customerName}</span>
                        {order.isRisky && <TriangleAlert className="size-4 shrink-0 text-warning" aria-label={t('Often refuses deliveries')} />}
                    </p>
                    <span className="shrink-0 text-callout font-semibold text-fg tabular-nums md:hidden">{formatMoney(order.total, locale)}</span>
                </div>
                <p className="line-clamp-2 text-footnote text-pretty text-fg-2 sm:line-clamp-1">
                    <span className="text-fg-3 tabular-nums">#{order.number} · {order.shopifyName && `Shopify ${order.shopifyName} · `}</span>
                    {order.summary}
                    {order.moreItems > 0 && <span className="text-fg-3"> {t('+:count more', { count: order.moreItems })}</span>}
                </p>
                <p className="truncate text-caption text-fg-3">{[order.createdAt, order.city].filter(Boolean).join(' · ')}</p>
            </div>

            {/* Phones: badges and the next-step button share a line. Wide screens: each is its own column. */}
            {/* When the badges and the button do not fit side by side, the button drops to its own line instead of overlapping. */}
            <div className="flex flex-wrap items-center justify-between gap-2 md:contents">
            <div className="flex max-w-full flex-wrap items-center gap-1.5 md:min-w-0">
                <StatusBadge status={order.status} />
                <PaymentHint order={order} />
            </div>

            <span className="hidden text-right text-callout font-semibold text-fg tabular-nums md:block">{formatMoney(order.total, locale)}</span>

            <div className="ml-auto flex max-w-full shrink-0 items-center justify-end gap-1">
                {onAdvance && order.next ? (
                    <button
                        type="button"
                        onClick={() => onAdvance(order)}
                        disabled={advancing}
                        style={toneStyle(order.next)}
                        className="pressable relative z-10 inline-flex h-9 items-center gap-1.5 rounded-full bg-[color-mix(in_oklab,var(--tone)_14%,transparent)] px-3.5 text-footnote font-semibold text-(--tone) hover:bg-[color-mix(in_oklab,var(--tone)_22%,transparent)] disabled:opacity-60"
                    >
                        {advancing ? <Spinner /> : <ArrowRight className="size-4" aria-hidden="true" />}
                        <span className="max-w-[min(16rem,60vw)] truncate md:max-w-36">{t(STATUSES[order.next].action)}</span>
                    </button>
                ) : null}
                {onToggle && (
                    <button
                        type="button"
                        onClick={onToggle}
                        aria-expanded={expanded}
                        aria-label={expanded ? t('Hide progress') : t('Show progress')}
                        className={cn(
                            'pressable relative z-10 flex size-9 items-center justify-center rounded-full text-fg-2 hover:bg-surface-3 hover:text-fg',
                            expanded && 'bg-surface-3 text-fg',
                        )}
                    >
                        <ChevronDown className={cn('size-4.5 transition-transform duration-200', expanded && 'rotate-180')} aria-hidden="true" />
                    </button>
                )}
            </div>
            </div>
        </div>
    );
}
