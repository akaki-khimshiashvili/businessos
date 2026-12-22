import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import type { Day } from '@/lib/clinic';

export type StripDay = Day & { count: number; load: number; closed: boolean };

/**
 * Monday to Sunday of the shown week as one slim row: weekday, date and a thin bar for how full the day is.
 * Scrolls sideways on a narrow phone instead of squeezing the days.
 */
export function WeekStrip({ days, date, today, onPick }: { days: StripDay[]; date: string; today: string; onPick: (date: string) => void }) {
    const t = useT();

    return (
        <ul className="scroll-area -mx-4 flex gap-1 overflow-x-auto px-4 sm:mx-0 sm:grid sm:grid-cols-7 sm:overflow-visible sm:px-0">
            {days.map((day) => {
                const selected = day.date === date;
                const isToday = day.date === today;

                return (
                    <li key={day.date} className="flex min-w-14 flex-1 max-sm:flex-none">
                        <button
                            type="button"
                            aria-current={selected ? 'date' : undefined}
                            aria-label={`${day.weekday} ${day.label}: ${day.closed ? t('Day off') : t(':count visits', { count: day.count })}`}
                            onClick={() => onPick(day.date)}
                            className={cn(
                                'pressable flex min-h-14 w-full flex-col items-center justify-center gap-0.5 rounded-lg px-2 py-1.5 transition-colors duration-150',
                                selected ? 'bg-fg text-canvas' : 'bg-surface text-fg shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-2',
                                day.closed && !selected && 'opacity-60',
                            )}
                        >
                            <span className={cn('text-caption', selected ? 'opacity-75' : isToday ? 'font-semibold text-accent' : 'text-fg-3')}>{day.weekday}</span>
                            <span className={cn('text-callout leading-tight font-semibold tabular-nums', isToday && !selected && 'text-accent')}>{day.day}</span>
                            <span className={cn('mt-0.5 h-1 w-8 overflow-hidden rounded-full', selected ? 'bg-canvas/25' : 'bg-fg/10')} aria-hidden="true">
                                <span className={cn('block h-full rounded-full', selected ? 'bg-canvas' : 'bg-fg-2')} style={{ width: `${Math.round(day.load * 100)}%` }} />
                            </span>
                        </button>
                    </li>
                );
            })}
        </ul>
    );
}
