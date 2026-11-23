import { router, usePage } from '@inertiajs/react';
import { ArrowRight, Truck, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/Components/ui/Button';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { formatGel } from '@/lib/money';
import { COURIERS, STATUSES, StatusBadge, StatusSteps, type Courier, type OrderStatus } from './shared';

/** What the progress window needs from an order (the list rows and the order page both carry it). */
export interface ProgressOrder {
    id: number;
    status: OrderStatus;
    next: OrderStatus | null;
    transitions: OrderStatus[];
    total: number;
    itemsCount: number;
    courier: Courier | null;
    deliveredAt: string | null;
}

/** Steps backwards (undoing a mis-tap) are offered quietly, after the real choices. */
const BACKWARD: Partial<Record<OrderStatus, OrderStatus[]>> = {
    confirmed: ['new'],
    packed: ['confirmed'],
    sent: ['packed'],
    delivered: ['sent'],
    returned: ['delivered'],
    cancelled: ['new'],
};

/**
 * Where an order is and the one button that moves it on. Cancel, return and "one step back" sit beside it as quiet
 * text buttons, so the main step stands out and a mis-tap is easy to undo.
 *
 * `reload` limits what is fetched after a move (the list only refreshes its rows); the order page reloads everything.
 */
export function OrderProgress({ order, reload, className }: { order: ProgressOrder; reload?: { only: string[]; reset?: string[] }; className?: string }) {
    const t = useT();
    const locale = useLocale();
    const { errors } = usePage().props;
    const [moving, setMoving] = useState<OrderStatus | null>(null);
    const [failedHere, setFailedHere] = useState(false);
    const pageErrors = errors as Record<string, string | undefined>;
    // In the list many windows share the page's errors: only the one that was used shows them.
    const problem = !reload || failedHere ? (pageErrors.stock ?? pageErrors.status) : undefined;

    const next = order.next;
    // Any step can also be picked on the progress bar; the buttons only offer the next step, cancel/return and one step back.
    const backward = (BACKWARD[order.status] ?? []).filter((status) => order.transitions.includes(status));
    const others = order.transitions.filter((status) => status === 'cancelled' || status === 'returned');

    const go = (status: OrderStatus) => {
        setMoving(status);
        setFailedHere(false);
        router.patch(
            route('orders.status', order.id),
            { status },
            {
                preserveScroll: true,
                ...(reload ? { preserveState: true, only: reload.only, ...(reload.reset ? { reset: reload.reset } : {}) } : {}),
                onError: () => setFailedHere(true),
                onFinish: () => setMoving(null),
            },
        );
    };

    const where =
        order.status === 'delivered' && order.deliveredAt
            ? t('Delivered :date', { date: order.deliveredAt })
            : order.status === 'sent'
              ? order.courier === 'manual'
                  ? t('You are delivering it yourself')
                  : order.courier
                    ? t('Courier: :courier', { courier: t(COURIERS[order.courier]) })
                    : t('The courier has it')
              : t(':count items', { count: order.itemsCount });

    return (
        <section className={cn('glass flex flex-col gap-6 rounded-[28px] p-5 sm:p-6', className)}>
            <div className="flex items-start justify-between gap-3">
                <div className="flex flex-col gap-1.5">
                    <StatusBadge status={order.status} className="self-start" />
                    <p className="text-footnote text-fg-3">{where}</p>
                </div>
                <span className="text-title text-fg tabular-nums">{formatGel(order.total, locale)}</span>
            </div>

            <StatusSteps status={order.status} allowed={order.transitions} onPick={go} busy={moving} />

            {problem && (
                <p role="alert" className="flex items-start gap-2 rounded-2xl bg-danger-soft p-3.5 text-footnote font-medium text-danger">
                    <TriangleAlert className="mt-px size-4 shrink-0" aria-hidden="true" />
                    {problem}
                </p>
            )}

            {(next || others.length > 0 || backward.length > 0) && (
                <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
                    {next && (
                        <Button
                            onClick={() => go(next)}
                            loading={moving === next}
                            icon={next === 'sent' ? <Truck className="size-5" /> : <ArrowRight className="size-5" />}
                            className="max-sm:w-full sm:min-w-52"
                        >
                            {t(STATUSES[next].action)}
                        </Button>
                    )}
                    <div className="flex flex-wrap items-center justify-center gap-1 sm:justify-start">
                        {others.map((status) => (
                            <Button
                                key={status}
                                variant="ghost"
                                size="sm"
                                onClick={() => go(status)}
                                loading={moving === status}
                                className={status === 'cancelled' || status === 'returned' ? 'text-danger hover:bg-danger-soft' : undefined}
                            >
                                {t(STATUSES[status].action)}
                            </Button>
                        ))}
                        {backward.map((status) => (
                            <Button key={status} variant="ghost" size="sm" onClick={() => go(status)} loading={moving === status} className="text-fg-2 hover:bg-surface-2">
                                {t('Back to “:status”', { status: t(STATUSES[status].label) })}
                            </Button>
                        ))}
                    </div>
                </div>
            )}
        </section>
    );
}
