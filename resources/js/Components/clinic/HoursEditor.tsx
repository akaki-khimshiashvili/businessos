import { Copy, Plus, X } from 'lucide-react';
import { Toggle } from '@/Components/ui/Toggle';
import { toMinutes, toTime, WEEKDAYS, type Range, type WeekRange } from '@/lib/clinic';
import { useLocale, useT } from '@/lib/i18n';

const timeClasses =
    'h-10 min-w-0 flex-1 rounded-lg border border-transparent bg-surface-2 px-2 text-body text-fg tabular-nums outline-none focus:border-accent focus:bg-surface sm:w-32 sm:flex-none';

/** One day's working ranges: a second range is after a break. */
export function RangeRows({ ranges, onChange, label }: { ranges: Range[]; onChange: (ranges: Range[]) => void; label: string }) {
    const t = useT();
    const set = (index: number, part: Partial<Range>) => onChange(ranges.map((range, i) => (i === index ? { ...range, ...part } : range)));

    const add = () => {
        const last = ranges[ranges.length - 1];
        // An hour's break, then the rest of a usual evening.
        const start = last?.end ? Math.min(toMinutes(last.end) + 60, 23 * 60) : 10 * 60;
        const end = last ? Math.min(start + 4 * 60, 23 * 60 + 59) : 18 * 60;
        onChange([...ranges, { start: toTime(start), end: toTime(end) }]);
    };

    return (
        <div className="flex flex-col gap-2">
            {ranges.map((range, index) => (
                <div key={index} className="flex items-center gap-2">
                    <input type="time" aria-label={`${label}: ${t('From')}`} value={range.start} onChange={(event) => set(index, { start: event.target.value })} className={timeClasses} />
                    <span className="text-fg-3" aria-hidden="true">
                        –
                    </span>
                    <input type="time" aria-label={`${label}: ${t('To')}`} value={range.end} onChange={(event) => set(index, { end: event.target.value })} className={timeClasses} />
                    <button
                        type="button"
                        onClick={() => onChange(ranges.filter((_, i) => i !== index))}
                        aria-label={`${label}: ${t('Remove')}`}
                        className="pressable flex size-9 shrink-0 items-center justify-center rounded-lg text-fg-3 hover:bg-surface-2 hover:text-danger"
                    >
                        <X className="size-4" />
                    </button>
                </div>
            ))}
            <button type="button" onClick={add} className="pressable hit-area inline-flex items-center gap-1 self-start text-footnote font-semibold text-accent">
                <Plus className="size-4" aria-hidden="true" />
                {ranges.length === 0 ? t('Add hours') : t('Add hours after a break')}
            </button>
        </div>
    );
}

/** A week of working hours; a day without ranges is a day off. */
export function HoursEditor({ hours, onChange }: { hours: WeekRange[]; onChange: (hours: WeekRange[]) => void }) {
    const t = useT();
    const names = WEEKDAYS[useLocale() === 'ka' ? 'ka' : 'en'];
    const of = (weekday: number, rows: WeekRange[] = hours) => rows.filter((row) => row.weekday === weekday).map(({ start, end }) => ({ start, end }));
    const setDay = (weekday: number, ranges: Range[], base: WeekRange[] = hours) =>
        [...base.filter((row) => row.weekday !== weekday), ...ranges.map((range) => ({ weekday, ...range }))].sort((a, b) => a.weekday - b.weekday || a.start.localeCompare(b.start));
    const copy = (from: number, days: number[]) => onChange(days.reduce((all, weekday) => setDay(weekday, of(from), all), hours));

    return (
        <ul className="divide-y divide-separator">
            {names.map((name, index) => {
                const weekday = index + 1;
                const ranges = of(weekday);

                return (
                    <li key={weekday} className="flex flex-col gap-2 py-3">
                        <Toggle
                            checked={ranges.length > 0}
                            onChange={(open) => onChange(setDay(weekday, open ? [{ start: '10:00', end: '18:00' }] : []))}
                            label={<span className="font-semibold">{name}</span>}
                            description={ranges.length === 0 ? t('Day off') : undefined}
                        />
                        {ranges.length > 0 && (
                            <>
                                <RangeRows ranges={ranges} onChange={(next) => onChange(setDay(weekday, next))} label={name} />
                                <p className="flex flex-wrap items-center gap-x-4 gap-y-2 text-footnote text-fg-3">
                                    <Copy className="size-3.5" aria-hidden="true" />
                                    <button type="button" className="hit-area font-semibold text-fg-2 hover:text-fg" onClick={() => copy(weekday, [1, 2, 3, 4, 5])}>
                                        {t('Copy to Monday–Friday')}
                                    </button>
                                    <button type="button" className="hit-area font-semibold text-fg-2 hover:text-fg" onClick={() => copy(weekday, [1, 2, 3, 4, 5, 6, 7])}>
                                        {t('Copy to every day')}
                                    </button>
                                </p>
                            </>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}
