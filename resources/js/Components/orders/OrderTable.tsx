import { Link, router } from '@inertiajs/react';
import { ArrowDown, ArrowRight, ArrowUp, ArrowUpDown, ChevronDown, TriangleAlert } from 'lucide-react';
import { Fragment, type CSSProperties, type MouseEvent, type ReactNode } from 'react';
import { OrderProgress } from '@/Components/orders/OrderProgress';
import { ChannelIcon, PAYMENT_TYPES, PAYMENT_TYPES_SHORT, PaymentBadge, STATUSES, StatusBadge, type OrderCardData } from '@/Components/orders/shared';
import { GLOSS } from '@/Components/ui/Glass';
import { Spinner } from '@/Components/ui/Spinner';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { formatMoney } from '@/lib/money';

export type OrderSort = 'date' | 'number' | 'customer' | 'items' | 'total' | 'status';
export type SortDirection = 'asc' | 'desc';

/** The direction a column starts in when first picked: biggest and newest first, names and steps from the top. */
export const FIRST_DIRECTION: Record<OrderSort, SortDirection> = {
    date: 'desc',
    number: 'desc',
    customer: 'asc',
    items: 'desc',
    total: 'desc',
    status: 'asc',
};

interface OrderTableProps {
    orders: OrderCardData[];
    sort: OrderSort;
    direction: SortDirection;
    onSort: (sort: OrderSort, direction: SortDirection) => void;
    onAdvance: (order: OrderCardData) => void;
    advancing: number | null;
    expanded: number | null;
    onToggle: (id: number) => void;
    /** Id of the body, for the list's "Load more" to append rows to. */
    bodyId: string;
}

/** All the columns, so the progress window under a row can span them. */
const COLUMN_COUNT = 7;

/**
 * The order list as a table on desktop: one line per order, each column sortable from its header,
 * so a long day of orders can be scanned and reordered at a glance. The next-step button spells out its action once the table is wide enough, so text is never cut.
 */
export function OrderTable({ orders, sort, direction, onSort, onAdvance, advancing, expanded, onToggle, bodyId }: OrderTableProps) {
    const t = useT();

    const header = (column: OrderSort, label: string, className?: string, alignEnd = false) => (
        <SortHeader column={column} label={label} sort={sort} direction={direction} onSort={onSort} className={className} alignEnd={alignEnd} />
    );

    return (
        // Columns size to their content: numbers, dates, badges and buttons stay on one line, names and items wrap.
        // Nothing is cut short; the scroll is only a last resort for a window too narrow for the shortest layout.
        <div className="@container scroll-area overflow-x-auto rounded-xl bg-surface shadow-card">
            <table className="w-full table-auto border-collapse text-left">
                <thead className="border-b border-separator bg-surface-2/40">
                    <tr>
                        {header('number', t('Order'), 'w-px pl-5')}
                        {header('customer', t('Buyer'), 'min-w-48')}
                        {header('status', t('Status'), 'w-px')}
                        <PlainHeader className="w-px">{t('Payment')}</PlainHeader>
                        {header('date', t('Date'), 'w-px')}
                        {header('total', t('Total'), 'w-px', true)}
                        <th scope="col" className="w-px pr-3">
                            <span className="sr-only">{t('Next step')}</span>
                        </th>
                    </tr>
                </thead>
                <tbody id={bodyId}>
                    {orders.map((order) => (
                        <Fragment key={order.id}>
                            <Row
                                order={order}
                                onAdvance={onAdvance}
                                advancing={advancing === order.id}
                                expanded={expanded === order.id}
                                onToggle={() => onToggle(order.id)}
                            />
                            {expanded === order.id && (
                                <tr className="bg-surface-2/40">
                                    <td colSpan={COLUMN_COUNT} className="px-4 pb-4">
                                        <OrderProgress order={order} reload={{ only: ['list', 'counts', 'total'], reset: ['list'] }} className="enter-fade rounded-xl" />
                                    </td>
                                </tr>
                            )}
                        </Fragment>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function PlainHeader({ children, className }: { children: ReactNode; className?: string }) {
    return (
        <th scope="col" className={cn('px-3 py-3 text-caption font-semibold whitespace-nowrap text-fg-3', className)}>
            {children}
        </th>
    );
}

/** A column title that sorts by it: first tap in the column's natural direction, the next tap flips it. */
function SortHeader({
    column,
    label,
    sort,
    direction,
    onSort,
    className,
    alignEnd = false,
}: {
    column: OrderSort;
    label: string;
    sort: OrderSort;
    direction: SortDirection;
    onSort: (sort: OrderSort, direction: SortDirection) => void;
    className?: string;
    alignEnd?: boolean;
}) {
    const t = useT();
    const active = sort === column;
    const Icon = !active ? ArrowUpDown : direction === 'asc' ? ArrowUp : ArrowDown;
    const nextDirection: SortDirection = active ? (direction === 'asc' ? 'desc' : 'asc') : FIRST_DIRECTION[column];

    return (
        <th scope="col" aria-sort={active ? (direction === 'asc' ? 'ascending' : 'descending') : 'none'} className={cn('px-3 py-1.5', alignEnd && 'text-right', className)}>
            <button
                type="button"
                onClick={() => onSort(column, nextDirection)}
                title={t('Sort by :column', { column: label })}
                className={cn(
                    'group/sort pressable -mx-2 inline-flex h-9 items-center gap-1 rounded-lg px-2 text-caption font-semibold whitespace-nowrap outline-none hover:bg-surface-3/60 focus-visible:ring-2 focus-visible:ring-accent',
                    active ? 'text-fg' : 'text-fg-3 hover:text-fg-2',
                    alignEnd && 'flex-row-reverse',
                )}
            >
                {label}
                <Icon
                    className={cn('size-3.5 shrink-0 transition-opacity duration-150', active ? 'opacity-100' : 'opacity-0 group-hover/sort:opacity-70 group-focus-visible/sort:opacity-70')}
                    strokeWidth={2.4}
                    aria-hidden="true"
                />
            </button>
        </th>
    );
}

/** Clicks on the row open the order, except on its own buttons and links. */
function openOrder(event: MouseEvent<HTMLTableRowElement>, id: number) {
    if ((event.target as HTMLElement).closest('a, button')) {
        return;
    }

    if (event.metaKey || event.ctrlKey) {
        window.open(route('orders.show', id), '_blank');

        return;
    }

    router.visit(route('orders.show', id));
}

function Row({
    order,
    onAdvance,
    advancing,
    expanded,
    onToggle,
}: {
    order: OrderCardData;
    onAdvance: (order: OrderCardData) => void;
    advancing: boolean;
    expanded: boolean;
    onToggle: () => void;
}) {
    const t = useT();
    const locale = useLocale();
    const meta = STATUSES[order.status];

    return (
        <tr
            onClick={(event) => openOrder(event, order.id)}
            className={cn(
                'enter-fade group/row cursor-pointer border-t border-separator transition-colors duration-100 first:border-t-0 hover:bg-surface-2/50',
                expanded && 'bg-surface-2/40',
            )}
        >
            <td className="py-3 pr-3 pl-5 align-middle whitespace-nowrap">
                <Link
                    prefetch="hover"
                    href={route('orders.show', order.id)}
                    className="flex items-center gap-2.5 rounded-md outline-none focus-visible:ring-2 focus-visible:ring-accent"
                    aria-label={t('Order #:number, :name', { number: order.number, name: order.customerName })}
                >
                    <span
                        style={{ '--tone': GLOSS[meta.tone] } as CSSProperties}
                        className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-[color-mix(in_oklab,var(--tone)_14%,transparent)] text-(--tone)"
                        aria-hidden="true"
                    >
                        <meta.icon className="size-4" strokeWidth={2.2} />
                    </span>
                    <span className="flex flex-col">
                        <span className="text-callout font-semibold text-fg tabular-nums">#{order.number}</span>
                        {order.shopifyName && <span className="text-caption text-fg-3 tabular-nums">{order.shopifyName}</span>}
                    </span>
                </Link>
            </td>

            <td className="px-3 py-3 align-middle">
                <p className="flex items-start gap-1.5 text-callout font-semibold text-pretty text-fg">
                    <ChannelIcon channel={order.channel} className="mt-0.5 size-4 shrink-0" />
                    <span className="min-w-0 break-words">{order.customerName}</span>
                    {order.isRisky && <TriangleAlert className="mt-0.5 size-4 shrink-0 text-warning" aria-label={t('Often refuses deliveries')} />}
                </p>
                {/* Phone and city each keep their own line rather than being cut. */}
                <p className="flex flex-wrap gap-x-2 text-footnote text-fg-3">
                    {order.phone && <span className="whitespace-nowrap tabular-nums">{order.phone}</span>}
                    {order.city && <span>{order.city}</span>}
                </p>
                {/* The items column joins on wide screens; until then what was bought sits under the buyer. */}
                <p className="line-clamp-2 text-footnote text-pretty text-fg-2" title={order.summary}>
                    {order.summary}
                    {order.moreItems > 0 && <span className="text-fg-3"> {t('+:count more', { count: order.moreItems })}</span>}
                </p>
            </td>


            <td className="px-3 py-3 align-middle whitespace-nowrap">
                <StatusBadge status={order.status} />
            </td>

            <td className="px-3 py-3 align-middle">
                <div className="flex flex-col items-start gap-1">
                    <PaymentBadge status={order.paymentStatus} className="whitespace-nowrap" />
                    {/* The short name keeps rows one line tall; the full one is on hover. */}
                    <span className="text-caption whitespace-nowrap text-fg-3" title={t(PAYMENT_TYPES[order.paymentType])}>
                        {t(PAYMENT_TYPES_SHORT[order.paymentType])}
                    </span>
                </div>
            </td>


            <td className="px-3 py-3 align-middle whitespace-nowrap">
                <p className="text-footnote text-fg tabular-nums">{order.date}</p>
                <p className="text-caption text-fg-3">{order.createdAt}</p>
            </td>

            <td className="px-3 py-3 text-right align-middle text-callout font-semibold whitespace-nowrap text-fg tabular-nums">{formatMoney(order.total, locale)}</td>

            <td className="py-3 pr-3 pl-1 align-middle">
                <div className="flex items-center justify-end gap-1">
                    {order.next && (
                        <button
                            type="button"
                            onClick={() => onAdvance(order)}
                            disabled={advancing}
                            title={t(STATUSES[order.next].action)}
                            style={{ '--tone': GLOSS[STATUSES[order.next].tone] } as CSSProperties}
                            className="pressable inline-flex h-9 min-w-9 items-center justify-center gap-1.5 rounded-full bg-[color-mix(in_oklab,var(--tone)_14%,transparent)] px-2.5 text-footnote font-semibold whitespace-nowrap text-(--tone) hover:bg-[color-mix(in_oklab,var(--tone)_22%,transparent)] disabled:opacity-60 @6xl:px-3.5"
                        >
                            {advancing ? <Spinner /> : <ArrowRight className="size-4 shrink-0" aria-hidden="true" />}
                            {/* Icon only (named on hover) until the table is wide enough to spell it out in full. */}
                            <span className="@max-6xl:sr-only">{t(STATUSES[order.next].action)}</span>
                        </button>
                    )}
                    <button
                        type="button"
                        onClick={onToggle}
                        aria-expanded={expanded}
                        aria-label={expanded ? t('Hide progress') : t('Show progress')}
                        className={cn('pressable flex size-9 items-center justify-center rounded-full text-fg-2 hover:bg-surface-3 hover:text-fg', expanded && 'bg-surface-3 text-fg')}
                    >
                        <ChevronDown className={cn('size-4.5 transition-transform duration-200', expanded && 'rotate-180')} aria-hidden="true" />
                    </button>
                </div>
            </td>
        </tr>
    );
}
