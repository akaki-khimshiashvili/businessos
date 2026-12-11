import { InfiniteScroll, router } from '@inertiajs/react';
import { ArrowDownUp, Banknote, ChevronDown, ClipboardList, FileDown, MessageSquareText, Plus, SearchX, X } from 'lucide-react';
import { useState, type CSSProperties } from 'react';
import { COURIERS, OrderRow, STATUSES, StatusDot, type Courier, type OrderCardData, type OrderStatus } from '@/Components/orders/shared';
import { OrderProgress } from '@/Components/orders/OrderProgress';
import { OrderTable, type OrderSort, type SortDirection } from '@/Components/orders/OrderTable';
import { FilterMenu, type FilterMenuOption } from '@/Components/ui/FilterMenu';
import { GLOSS } from '@/Components/ui/Glass';
import { SetupCard, type SetupProgress } from '@/Components/setup/SetupCard';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { SearchField } from '@/Components/SearchField';
import { Button, LinkButton, buttonClasses } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import { useMediaQuery } from '@/lib/media';
import { useIsGeorgian } from '@/lib/shop';

type StatusTab = 'active' | 'all' | 'history' | OrderStatus;
type Period = 'today' | 'week' | 'month';
type PaymentFilter = 'awaiting' | 'with_courier' | 'settled';

interface Filters {
    status: StatusTab;
    period: Period | null;
    courier: Courier | null;
    payment: PaymentFilter | null;
    q: string;
    sort: OrderSort;
    dir: SortDirection;
}

interface Props {
    filters: Filters;
    counts: Partial<Record<StatusTab | 'awaiting', number>>;
    hasAnyOrders: boolean;
    /** How far the shop's first steps are; null when done, hidden or not this person's job. */
    setup?: SetupProgress | null;
    list: { data: OrderCardData[] };
    total: number;
}

/** Open steps are picked with the tiles; the rest of the statuses with the "Status" menu. */
const OPEN_STEPS: OrderStatus[] = ['new', 'confirmed', 'packed', 'sent'];
const OTHER_STATUSES: { value: StatusTab; label: string }[] = [
    { value: 'active', label: 'Active' },
    { value: 'delivered', label: 'Delivered' },
    { value: 'returned', label: 'Returned' },
    { value: 'cancelled', label: 'Cancelled' },
    { value: 'history', label: 'History' },
    { value: 'all', label: 'All' },
];

const PERIODS: Record<Period, string> = { today: 'Today', week: 'Last 7 days', month: 'Last 30 days' };
const PAYMENTS: Record<PaymentFilter, string> = { awaiting: 'Waiting for transfer', with_courier: 'Cash with the courier', settled: 'Paid' };

/** Phones and tablets sort from a menu (desktop sorts from the table's column headers). */
type SortChoice = `${OrderSort}:${SortDirection}`;
const SORT_CHOICES: Partial<Record<SortChoice, string>> = {
    'date:desc': 'Newest first',
    'date:asc': 'Oldest first',
    'total:desc': 'Highest total',
    'total:asc': 'Lowest total',
    'customer:asc': 'Buyer A–Z',
    'status:asc': 'By status',
    'items:desc': 'Most items',
};

export default function OrdersIndex({ filters, counts, hasAnyOrders, setup = null, list, total }: Props) {
    const t = useT();
    const isGeorgian = useIsGeorgian();
    const [advancing, setAdvancing] = useState<number | null>(null);
    // One row's progress window open at a time.
    const [expanded, setExpanded] = useState<number | null>(null);
    // Desktop: a sortable table. Phones and tablets: the stacked rows, sorted from a menu.
    const isDesktop = useMediaQuery('(min-width: 80rem)');

    const visit = (next: Partial<Filters>) => {
        const merged = { ...filters, ...next };

        router.get(
            route('orders.index'),
            {
                ...(merged.status !== 'active' ? { status: merged.status } : {}),
                ...(merged.period ? { period: merged.period } : {}),
                ...(merged.courier ? { courier: merged.courier } : {}),
                ...(merged.payment ? { payment: merged.payment } : {}),
                ...(merged.q ? { q: merged.q } : {}),
                ...(merged.sort !== 'date' || merged.dir !== 'desc' ? { sort: merged.sort, dir: merged.dir } : {}),
            },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                // `reset` alone would reload only the list and leave the filters and tile counts stale.
                only: ['list', 'filters', 'counts', 'total', 'hasAnyOrders'],
                reset: ['list'],
            },
        );
    };

    const advance = (order: OrderCardData) => {
        if (!order.next) {
            return;
        }

        setAdvancing(order.id);
        router.patch(
            route('orders.status', order.id),
            { status: order.next },
            { preserveScroll: true, preserveState: true, only: ['list', 'counts', 'total'], reset: ['list'], onFinish: () => setAdvancing(null) },
        );
    };

    const activeFilters = [filters.period, filters.courier, filters.payment].filter(Boolean).length;
    // Delivered, returned, cancelled or all: chosen in the "Status" menu (the open steps are the tiles).
    const finishedStatus = !OPEN_STEPS.includes(filters.status as OrderStatus) && filters.status !== 'active' ? filters.status : null;

    // The export downloads the same orders the list shows.
    const exportQuery = {
        status: filters.status,
        ...(filters.period ? { period: filters.period } : {}),
        ...(filters.courier ? { courier: filters.courier } : {}),
        ...(filters.payment ? { payment: filters.payment } : {}),
        ...(filters.q ? { q: filters.q } : {}),
    };

    const header = (
        <PageHeader
            title={t('Orders')}
            actions={
                hasAnyOrders && (
                    <>
                        {/* A plain link: the browser downloads the file instead of Inertia visiting it. */}
                        <a href={route('orders.export', exportQuery)} className={buttonClasses('secondary', 'sm')} title={t('Download the list as Excel')}>
                            <FileDown className="size-4" aria-hidden="true" />
                            <span className="max-sm:sr-only">{t('Excel')}</span>
                        </a>
                        <LinkButton href={route('orders.create')} size="sm" icon={<Plus className="size-4" strokeWidth={2.5} />}>
                            {t('New order')}
                        </LinkButton>
                    </>
                )
            }
        />
    );

    if (!hasAnyOrders) {
        return (
            <>
                {header}
                {setup && <SetupCard setup={setup} />}
                <EmptyState
                    icon={<ClipboardList />}
                    title={t('No orders yet')}
                    description={t('When a buyer says "I will take it", add the order here, or pick their Instagram or Facebook chat and we fill in the rest.')}
                    action={
                        <div className="flex flex-col gap-2 sm:flex-row">
                            <LinkButton href={route('orders.create', { import: 1 })} icon={<MessageSquareText className="size-5" />}>
                                {t('From a chat')}
                            </LinkButton>
                            <LinkButton href={route('orders.create')} variant="secondary" icon={<Plus className="size-5" />}>
                                {t('Fill in manually')}
                            </LinkButton>
                        </div>
                    }
                />
            </>
        );
    }

    return (
        <Page>
            {header}

            {setup && <SetupCard setup={setup} />}

            <Pipeline counts={counts} filters={filters} onPick={(next) => visit(next)} />

            {/* Search on top; the filters sit two by two on phones and beside the search on desktop. */}
            <div className="mb-4 flex flex-col gap-3 lg:flex-row lg:items-center lg:gap-4">
                <SearchField value={filters.q} onSearch={(q) => visit({ q })} placeholder={t('Search by number, phone or name')} className="lg:max-w-sm lg:flex-1" />
                <div role="group" aria-label={t('Filters')} className="grid grid-cols-2 gap-2.5 sm:flex sm:flex-wrap sm:items-center">
                    <FilterMenu<StatusTab>
                        label={t('Status')}
                        value={finishedStatus}
                        options={OTHER_STATUSES.map((entry) => ({
                            value: entry.value,
                            label: t(entry.label),
                            mark: entry.value !== 'active' && entry.value !== 'all' && entry.value !== 'history' ? <StatusDot status={entry.value} /> : undefined,
                            trailing: <span className="text-footnote text-fg-3 tabular-nums">{counts[entry.value] ?? 0}</span>,
                        }))}
                        onChange={(status) => visit({ status: status ?? 'active' })}
                    />
                    <FilterMenu label={t('Period')} value={filters.period} options={menuOptions(PERIODS, t)} anyLabel={t('Any time')} onChange={(period) => visit({ period })} />
                    <FilterMenu label={t('Payment')} value={filters.payment} options={menuOptions(PAYMENTS, t)} anyLabel={t('Any payment')} onChange={(payment) => visit({ payment })} />
                    <FilterMenu label={t('Courier')} value={filters.courier} options={menuOptions(COURIERS, t).filter((option) => option.value !== 'trackings' || isGeorgian || filters.courier === 'trackings')} anyLabel={t('Any courier')} align="end" onChange={(courier) => visit({ courier })} />
                    {activeFilters > 0 && (
                        <button
                            type="button"
                            onClick={() => visit({ period: null, courier: null, payment: null })}
                            className="pressable enter-fade col-span-2 inline-flex h-10 items-center justify-center gap-1 rounded-full px-3 text-footnote font-semibold text-fg-2 hover:text-fg sm:col-span-1"
                        >
                            <X className="size-4" aria-hidden="true" />
                            {t('Clear filters')}
                        </button>
                    )}
                </div>
            </div>

            {/* How many orders match; below desktop also how they are sorted (the table sorts from its headers). */}
            <div className="mb-3 flex min-h-10 items-center justify-between gap-3">
                <p className="text-footnote font-semibold text-fg-2 tabular-nums" aria-live="polite">
                    {t(':count orders', { count: total ?? 0 })}
                </p>
                {!isDesktop && (
                    <FilterMenu<SortChoice>
                        label={t('Sort')}
                        value={`${filters.sort}:${filters.dir}`}
                        options={menuOptions(SORT_CHOICES as Record<SortChoice, string>, t)}
                        display={
                            <span className="flex items-center gap-1.5">
                                <ArrowDownUp className="size-4" aria-hidden="true" />
                                {t(SORT_CHOICES[`${filters.sort}:${filters.dir}`] ?? 'Sort')}
                            </span>
                        }
                        align="end"
                        quiet
                        onChange={(choice) => {
                            const [sort, dir] = (choice ?? 'date:desc').split(':') as [OrderSort, SortDirection];
                            visit({ sort, dir });
                        }}
                    />
                )}
            </div>

                    {list.data.length === 0 ? (
                        <EmptyState
                            icon={<SearchX />}
                            title={t('Nothing found')}
                            description={filters.q ? t('No orders match “:q”.', { q: filters.q }) : t('No orders here with these filters.')}
                        />
                    ) : (
                        <InfiniteScroll
                            data="list"
                            manual
                            onlyNext
                            className="flex flex-col gap-5"
                            itemsElement="#order-cards"
                            next={({ fetch, hasMore, loadingNext }) =>
                                hasMore ? (
                                    <div className="flex flex-col items-center gap-3 pt-3">
                                        <Button variant="secondary" onClick={fetch} loading={loadingNext} icon={<ChevronDown className="size-4.5" />} className="w-full sm:w-auto sm:min-w-56">
                                            {t('Load more')}
                                        </Button>
                                        <p className="text-footnote text-fg-3 tabular-nums" aria-live="polite">
                                            {t('Showing :shown of :total', { shown: list.data.length, total: total ?? 0 })}
                                        </p>
                                    </div>
                                ) : null
                            }
                        >
                            {isDesktop ? (
                                <OrderTable
                                    bodyId="order-cards"
                                    orders={list.data}
                                    sort={filters.sort}
                                    direction={filters.dir}
                                    onSort={(sort, dir) => visit({ sort, dir })}
                                    onAdvance={advance}
                                    advancing={advancing}
                                    expanded={expanded}
                                    onToggle={(id) => setExpanded((open) => (open === id ? null : id))}
                                />
                            ) : (
                            <ul id="order-cards" className="overflow-hidden rounded-xl bg-surface shadow-card [&>*+*]:border-t [&>*+*]:border-separator">
                                {list.data.map((order) => (
                                    <li key={order.id} className="enter-fade">
                                        <OrderRow
                                            order={order}
                                            onAdvance={advance}
                                            advancing={advancing === order.id}
                                            expanded={expanded === order.id}
                                            onToggle={() => setExpanded((open) => (open === order.id ? null : order.id))}
                                        />
                                        {expanded === order.id && (
                                            <div className="enter-fade bg-surface-2/40 px-3 pb-3 sm:px-4 sm:pb-4">
                                                <OrderProgress order={order} reload={{ only: ['list', 'counts', 'total'], reset: ['list'] }} className="rounded-xl" />
                                            </div>
                                        )}
                                    </li>
                                ))}
                            </ul>
                            )}
                        </InfiniteScroll>
                    )}
        </Page>
    );
}

/**
 * Bento tiles: how many orders wait at each step, plus transfers still to arrive. Tapping one shows those orders.
 * Phones get one compact row of pills that scrolls sideways; wider screens get the tiles, five across on wide screens.
 */
function Pipeline({ counts, filters, onPick }: { counts: Props['counts']; filters: Filters; onPick: (next: Partial<Filters>) => void }) {
    const t = useT();
    const steps = OPEN_STEPS;
    const awaiting = counts.awaiting ?? 0;
    const awaitingSelected = filters.payment === 'awaiting';
    const pickAwaiting = () => onPick({ status: 'active', payment: awaitingSelected ? null : 'awaiting' });

    return (
        <>
            <div className="no-scrollbar -mx-4 mb-6 flex snap-x scroll-px-4 gap-2 overflow-x-auto px-4 py-0.5 sm:hidden">
                {steps.map((status) => {
                    const meta = STATUSES[status];
                    const count = counts[status] ?? 0;
                    const selected = filters.status === status && !filters.payment;

                    return (
                        <button
                            key={status}
                            type="button"
                            onClick={() => onPick({ status: selected ? 'active' : status, payment: null })}
                            aria-pressed={selected}
                            style={{ '--tone': GLOSS[meta.tone] } as CSSProperties}
                            className={cn(
                                'flex h-11 shrink-0 snap-start items-center gap-2 rounded-lg bg-surface px-3 whitespace-nowrap shadow-card ring-inset',
                                selected ? 'ring-2 ring-(--tone)' : 'ring-1 ring-separator',
                            )}
                        >
                            <meta.icon className="size-4 shrink-0 text-(--tone)" strokeWidth={2.2} aria-hidden="true" />
                            <span className="text-footnote font-semibold text-fg-2">{t(meta.label)}</span>
                            <span className={cn('text-callout font-semibold tabular-nums', count > 0 ? 'text-fg' : 'text-fg-3')}>{count}</span>
                        </button>
                    );
                })}
                <button
                    type="button"
                    onClick={pickAwaiting}
                    aria-pressed={awaitingSelected}
                    className={cn(
                        'flex h-11 shrink-0 snap-start items-center gap-2 rounded-lg px-3 whitespace-nowrap shadow-card ring-inset',
                        awaiting > 0 ? 'bg-warning-soft' : 'bg-surface',
                        awaitingSelected ? 'ring-2 ring-warning' : 'ring-1 ring-separator',
                    )}
                >
                    <Banknote className="size-4 shrink-0 text-warning" strokeWidth={2.2} aria-hidden="true" />
                    <span className="text-footnote font-semibold text-fg-2">{t('Waiting for transfer')}</span>
                    <span className={cn('text-callout font-semibold tabular-nums', awaiting > 0 ? 'text-warning' : 'text-fg-3')}>{awaiting}</span>
                </button>
            </div>

            <div className="mb-8 hidden gap-3 sm:grid sm:grid-cols-3 sm:gap-4 lg:grid-cols-5">
                {steps.map((status) => {
                    const meta = STATUSES[status];
                    const count = counts[status] ?? 0;
                    const selected = filters.status === status && !filters.payment;

                    return (
                        <button
                            key={status}
                            type="button"
                            onClick={() => onPick({ status: selected ? 'active' : status, payment: null })}
                            aria-pressed={selected}
                            style={{ '--tone': GLOSS[meta.tone] } as CSSProperties}
                            className={cn(
                                'lift flex flex-col items-start gap-4 rounded-xl bg-surface p-4 text-left shadow-card ring-inset sm:p-5',
                                selected ? 'ring-2 ring-(--tone) hover:shadow-raised' : 'hover:shadow-raised hover:ring-1 hover:ring-separator',
                            )}
                        >
                            <span className="flex w-full items-center justify-between">
                                <span className="flex size-9 items-center justify-center rounded-lg bg-[color-mix(in_oklab,var(--tone)_14%,transparent)] text-(--tone)">
                                    <meta.icon className="size-4.5" strokeWidth={2.2} aria-hidden="true" />
                                </span>
                                <span className={cn('text-title tabular-nums', count > 0 ? 'text-fg' : 'text-fg-3')}>{count}</span>
                            </span>
                            <span className="text-footnote font-semibold text-fg-2">{t(meta.label)}</span>
                        </button>
                    );
                })}
                <button
                    type="button"
                    onClick={pickAwaiting}
                    aria-pressed={awaitingSelected}
                    className={cn(
                        'lift col-span-2 flex items-center justify-between gap-4 rounded-xl p-4 text-left shadow-card sm:col-span-2 sm:p-5 lg:col-span-1 lg:flex-col lg:items-start',
                        awaiting > 0 ? 'bg-warning-soft' : 'bg-surface',
                        'hover:shadow-raised', awaitingSelected && 'ring-2 ring-warning ring-inset',
                    )}
                >
                    <span className="flex items-center gap-3 lg:w-full lg:justify-between">
                        <span className="flex size-9 items-center justify-center rounded-lg bg-warning/15 text-warning">
                            <Banknote className="size-4.5" strokeWidth={2.2} aria-hidden="true" />
                        </span>
                        <span className="text-footnote font-semibold text-fg-2 lg:hidden">{t('Waiting for transfer')}</span>
                        <span className={cn('hidden text-title tabular-nums lg:block', awaiting > 0 ? 'text-warning' : 'text-fg-3')}>{awaiting}</span>
                    </span>
                    <span className={cn('text-title tabular-nums lg:hidden', awaiting > 0 ? 'text-warning' : 'text-fg-3')}>{awaiting}</span>
                    <span className="hidden text-footnote font-semibold text-fg-2 lg:block">{t('Waiting for transfer')}</span>
                </button>
            </div>
        </>
    );
}

/** A label map ({ today: 'Today' }) as translated menu options. */
function menuOptions<T extends string>(labels: Record<T, string>, t: (key: string) => string): FilterMenuOption<T>[] {
    return (Object.keys(labels) as T[]).map((value) => ({ value, label: t(labels[value]) }));
}
