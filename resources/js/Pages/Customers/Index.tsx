import { InfiniteScroll, Link, router } from '@inertiajs/react';
import { ChevronRight, Plus, SearchX, TriangleAlert, Users } from 'lucide-react';
import { PageHeader } from '@/Components/PageHeader';
import { SearchField } from '@/Components/SearchField';
import { LinkButton } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import { SegmentedControl } from '@/Components/ui/SegmentedControl';
import { Spinner } from '@/Components/ui/Spinner';
import { useT } from '@/lib/i18n';

interface CustomerListItem {
    id: number;
    name: string;
    phone: string | null;
    instagram: string | null;
    city: string | null;
    refusedCount: number;
    isRisky: boolean;
}

interface Props {
    customers: { data: CustomerListItem[] };
    filters: { q: string; risky: boolean };
    hasAnyCustomers: boolean;
}

export default function CustomersIndex({ customers, filters, hasAnyCustomers }: Props) {
    const t = useT();

    const visit = (next: { q?: string; risky?: boolean }) => {
        const params = { q: next.q ?? filters.q, risky: next.risky ?? filters.risky };

        router.get(
            route('customers.index'),
            { ...(params.q ? { q: params.q } : {}), ...(params.risky ? { risky: 1 } : {}) },
            { preserveState: true, preserveScroll: true, replace: true, reset: ['customers'] },
        );
    };

    const addButton = (
        <LinkButton href={route('customers.create')} size="sm" icon={<Plus className="size-4" strokeWidth={2.5} />}>
            {t('Add')}
        </LinkButton>
    );

    if (!hasAnyCustomers) {
        return (
            <>
                <PageHeader title={t('Customers')} />
                <EmptyState
                    icon={<Users />}
                    title={t('No customers yet')}
                    description={t('Customers are saved automatically when you create orders. You can also add them by hand.')}
                    action={
                        <LinkButton href={route('customers.create')} icon={<Plus className="size-4.5" />}>
                            {t('Add customer')}
                        </LinkButton>
                    }
                />
            </>
        );
    }

    return (
        <>
            <PageHeader title={t('Customers')} actions={addButton} />

            <div className="mb-5 flex flex-col gap-3 sm:flex-row sm:items-center">
                <SearchField value={filters.q} onSearch={(q) => visit({ q })} placeholder={t('Search by phone, name or Instagram')} className="sm:flex-1" />
                <SegmentedControl<'all' | 'risky'>
                    label={t('Show')}
                    value={filters.risky ? 'risky' : 'all'}
                    onChange={(value) => visit({ risky: value === 'risky' })}
                    options={[
                        { value: 'all', label: t('All') },
                        { value: 'risky', label: t('Often refuse') },
                    ]}
                    className="h-11 sm:w-64"
                />
            </div>

            {customers.data.length === 0 ? (
                <EmptyState
                    icon={<SearchX />}
                    title={t('Nothing found')}
                    description={filters.risky && !filters.q ? t('No customers have refused 2 or more deliveries.') : t('No customers match “:q”.', { q: filters.q })}
                />
            ) : (
                <InfiniteScroll
                    data="customers"
                    buffer={400}
                    className="overflow-hidden rounded-2xl bg-surface shadow-card"
                    itemsElement="#customer-rows"
                    loading={() => (
                        <div className="flex justify-center border-t border-separator py-4 text-fg-3">
                            <Spinner />
                        </div>
                    )}
                >
                    <ul id="customer-rows" className="[&>*+*]:border-t [&>*+*]:border-separator">
                        {customers.data.map((customer) => (
                            <li key={customer.id}>
                                <Link
                                    href={route('customers.show', customer.id)}
                                    className="flex min-h-16 items-center gap-3 px-4 py-2.5 transition-colors duration-100 hover:bg-surface-2/60 active:bg-surface-2"
                                >
                                    <Avatar name={customer.name} />
                                    <span className="flex min-w-0 flex-1 flex-col">
                                        <span className="flex items-center gap-2">
                                            <span className="truncate text-callout font-medium text-fg">{customer.name}</span>
                                            {customer.isRisky && <RiskBadge count={customer.refusedCount} />}
                                        </span>
                                        <span className="truncate text-footnote text-fg-3 tabular-nums">
                                            {[customer.phone, customer.city, customer.instagram ? `@${customer.instagram}` : null].filter(Boolean).join('  ·  ')}
                                        </span>
                                    </span>
                                    <ChevronRight className="size-5 shrink-0 text-fg-3" aria-hidden="true" />
                                </Link>
                            </li>
                        ))}
                    </ul>
                </InfiniteScroll>
            )}
        </>
    );
}

export function RiskBadge({ count }: { count: number }) {
    const t = useT();

    return (
        <span
            className="inline-flex h-6 shrink-0 items-center gap-1 rounded-full bg-warning-soft px-2 text-caption font-semibold text-warning"
            title={t('Refused :count deliveries', { count })}
        >
            <TriangleAlert className="size-3.5" aria-hidden="true" />
            <span>{t('Refused :count×', { count })}</span>
        </span>
    );
}

export function Avatar({ name, size = 'md' }: { name: string; size?: 'md' | 'lg' }) {
    const initials = name
        .split(/\s+/)
        .map((part) => part[0])
        .slice(0, 2)
        .join('')
        .toUpperCase();

    return (
        <span
            className={
                size === 'lg'
                    ? 'flex size-16 shrink-0 items-center justify-center rounded-full bg-accent-soft text-title text-accent'
                    : 'flex size-10 shrink-0 items-center justify-center rounded-full bg-accent-soft text-footnote font-semibold text-accent'
            }
            aria-hidden="true"
        >
            {initials}
        </span>
    );
}
