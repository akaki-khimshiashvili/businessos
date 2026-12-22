import { useMemo, useState, type PointerEvent } from 'react';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { currencySymbol, formatMoney, symbolFirst } from '@/lib/money';

export interface RevenuePoint {
    key: string;
    label: string;
    revenue: number;
    grossProfit: number;
    isFuture: boolean;
}

interface Props {
    points: RevenuePoint[];
    /** Shown in the readout when nothing is hovered, e.g. "November 2026". */
    periodLabel: string;
    /** Only one figure per bar (a booking business's income): no profit and cost split. */
    single?: boolean;
}

const CHART_HEIGHT = 168;

/**
 * Revenue per day (or month) as one bar split into profit (bottom) and product cost (top): the bar height is revenue.
 * Part-to-whole, one axis. Tap or hover a bar to read it in the readout above; the table view is one tap away.
 */
export function RevenueChart({ points, periodLabel, single = false }: Props) {
    const t = useT();
    const locale = useLocale();
    const [active, setActive] = useState<number | null>(null);
    const [asTable, setAsTable] = useState(false);

    const max = useMemo(() => niceCeiling(Math.max(...points.map((point) => point.revenue), 1)), [points]);
    const totals = useMemo(
        () => points.reduce((sum, point) => ({ revenue: sum.revenue + point.revenue, profit: sum.profit + Math.max(0, point.grossProfit) }), { revenue: 0, profit: 0 }),
        [points],
    );

    const shown = active !== null ? points[active] : null;
    const revenue = shown ? shown.revenue : totals.revenue;
    const profit = shown ? Math.max(0, shown.grossProfit) : totals.profit;
    const labelEvery = points.length > 16 ? 5 : 1;

    const pick = (event: PointerEvent<HTMLDivElement>) => {
        const rect = event.currentTarget.getBoundingClientRect();
        const index = Math.floor(((event.clientX - rect.left) / rect.width) * points.length);
        setActive(Math.min(points.length - 1, Math.max(0, index)));
    };

    return (
        <div className="flex flex-col gap-4">
            {/* Readout: totals for the period, or the bar under the finger. */}
            <div className="flex flex-wrap items-end justify-between gap-x-6 gap-y-2" aria-live="polite">
                <div>
                    <p className="text-footnote text-fg-3">{shown ? shown.label : periodLabel}</p>
                    <p className="text-title text-fg tabular-nums">{formatMoney(revenue, locale)}</p>
                </div>
                {!single && <dl className="flex gap-5 text-footnote">
                    <LegendValue swatch="bg-chart-profit" label={t('Profit')} value={formatMoney(profit, locale)} />
                    <LegendValue swatch="bg-chart-revenue" label={t('Product cost')} value={formatMoney(revenue - profit, locale)} />
                </dl>}
            </div>

            {asTable ? (
                <div className="scroll-area max-h-72 overflow-auto rounded-lg border border-separator">
                    <table className="w-full text-left text-footnote">
                        <thead className="table-head sticky top-0">
                            <tr>
                                <th scope="col" className="px-3 py-2 font-semibold">{t('Date')}</th>
                                <th scope="col" className="px-3 py-2 text-right font-semibold">{single ? t('Income') : t('Revenue')}</th>
                                {!single && <th scope="col" className="px-3 py-2 text-right font-semibold">{t('Profit')}</th>}
                            </tr>
                        </thead>
                        <tbody className="[&>tr+tr]:border-t [&>tr+tr]:border-separator">
                            {points
                                .filter((point) => !point.isFuture)
                                .map((point) => (
                                    <tr key={point.key}>
                                        <td className="px-3 py-2 text-fg-2">{point.label}</td>
                                        <td className="px-3 py-2 text-right text-fg tabular-nums">{formatMoney(point.revenue, locale)}</td>
                                        {!single && <td className="px-3 py-2 text-right text-fg tabular-nums">{formatMoney(Math.max(0, point.grossProfit), locale)}</td>}
                                    </tr>
                                ))}
                        </tbody>
                    </table>
                </div>
            ) : (
                <div className="relative">
                    {/* Recessive grid: three lines, values in muted ink. */}
                    <div className="pointer-events-none absolute inset-x-0 top-0" style={{ height: CHART_HEIGHT }} aria-hidden="true">
                        {[1, 0.5, 0].map((fraction) => (
                            <div key={fraction} className="absolute inset-x-0 flex items-center gap-2" style={{ top: (1 - fraction) * CHART_HEIGHT }}>
                                <span className="flex-1 border-t border-dashed border-chart-grid" />
                                <span className="w-12 -translate-y-px text-right text-caption text-fg-3 tabular-nums">{compactMoney(max * fraction)}</span>
                            </div>
                        ))}
                    </div>

                    <div
                        className="relative mr-14 flex touch-pan-y items-end gap-0.5"
                        style={{ height: CHART_HEIGHT }}
                        onPointerMove={pick}
                        onPointerDown={pick}
                        onPointerLeave={() => setActive(null)}
                        role="img"
                        aria-label={single ? t('Income chart. Switch to the table for exact values.') : t('Revenue and profit chart. Switch to the table for exact values.')}
                    >
                        {points.map((point, index) => {
                            const total = (point.revenue / max) * CHART_HEIGHT;
                            const profitHeight = (Math.max(0, point.grossProfit) / max) * CHART_HEIGHT;
                            const dim = active !== null && active !== index;

                            return (
                                <div key={point.key} className="flex h-full min-w-0 flex-1 flex-col justify-end">
                                    {point.revenue > 0 ? (
                                        <div className={cn('flex flex-col justify-end gap-0.5 transition-opacity duration-100', dim && 'opacity-40')} style={{ height: Math.max(total, 4) }}>
                                            {total - profitHeight >= 2 && <div className="w-full rounded-t-sm bg-chart-revenue" style={{ flexGrow: Math.max(0, total - profitHeight) }} />}
                                            <div
                                                className={cn('w-full bg-chart-profit', total - profitHeight < 2 && 'rounded-t-sm')}
                                                style={{ flexGrow: Math.max(profitHeight, 2) }}
                                            />
                                        </div>
                                    ) : (
                                        <div className={cn('h-0.5 w-full rounded-full', point.isFuture ? 'bg-transparent' : 'bg-chart-grid')} />
                                    )}
                                </div>
                            );
                        })}
                    </div>

                    <div className="mt-2 mr-14 flex gap-0.5" aria-hidden="true">
                        {points.map((point, index) => (
                            <span key={point.key} className={cn('min-w-0 flex-1 text-center text-caption whitespace-nowrap tabular-nums', active === index ? 'text-fg' : 'text-fg-3')}>
                                {index % labelEvery === 0 || active === index ? point.label : ''}
                            </span>
                        ))}
                    </div>
                </div>
            )}

            <button type="button" onClick={() => setAsTable((value) => !value)} className="hit-area self-start text-footnote font-medium text-accent hover:underline">
                {asTable ? t('Show chart') : t('Show as table')}
            </button>
        </div>
    );
}

function LegendValue({ swatch, label, value }: { swatch: string; label: string; value: string }) {
    return (
        <div className="flex flex-col">
            <dt className="flex items-center gap-1.5 text-fg-3">
                <span className={cn('size-2.5 rounded-[3px]', swatch)} aria-hidden="true" />
                {label}
            </dt>
            <dd className="font-semibold text-fg tabular-nums">{value}</dd>
        </div>
    );
}

/** Rounds the axis maximum up to a friendly number (1, 2 or 5 × 10ⁿ units). */
function niceCeiling(tetri: number): number {
    const units = tetri / 100;
    const magnitude = 10 ** Math.floor(Math.log10(Math.max(units, 1)));
    const step = [1, 2, 2.5, 5, 10].find((candidate) => candidate * magnitude >= units) ?? 10;

    return step * magnitude * 100;
}

function compactMoney(tetri: number): string {
    const units = tetri / 100;

    if (units >= 1000) {
        const thousands = `${(units / 1000).toFixed(units % 1000 === 0 ? 0 : 1)}k`;

        return symbolFirst() ? `${currencySymbol()}${thousands}` : `${thousands} ${currencySymbol()}`;
    }

    return symbolFirst() ? `${currencySymbol()}${Math.round(units)}` : `${Math.round(units)} ${currencySymbol()}`;
}
