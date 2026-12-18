import { Copy, Plus, X } from 'lucide-react';
import * as DropdownMenu from '@radix-ui/react-dropdown-menu';
import { Toggle } from '@/Components/ui/Toggle';
import { toMinutes, toTime, WEEKDAYS, type Range, type WeekRange } from '@/lib/clinic';
import { useLocale, useT } from '@/lib/i18n';

const timeClasses = 'h-9 w-[5.75rem] min-w-0 rounded-lg border border-transparent bg-surface-2 px-2 text-center text-callout text-fg tabular-nums outline-none focus:border-accent focus:bg-surface';

/** One day's working ranges, side by side and wrapping; a second range is after a break. */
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
        <div className="flex flex-wrap items-center gap-2">
            {ranges.map((range, index) => (
                <div key={index} className="flex items-center gap-1 rounded-lg bg-surface-2/50 p-0.5">
                    <input type="time" aria-label={`${label}: ${t('From')}`} value={range.start} onChange={(event) => set(index, { start: event.target.value })} className={timeClasses} />
                    <span className="text-fg-3" aria-hidden="true">
                        –
                    </span>
                    <input type="time" aria-label={`${label}: ${t('To')}`} value={range.end} onChange={(event) => set(index, { end: event.target.value })} className={timeClasses} />
                    <button
                        type="button"
                        onClick={() => onChange(ranges.filter((_, i) => i !== index))}
                        aria-label={`${label}: ${t('Remove')}`}
                        className="pressable flex size-8 shrink-0 items-center justify-center rounded-md text-fg-3 hover:bg-surface-3 hover:text-danger"
                    >
                        <X className="size-4" />
                    </button>
                </div>
            ))}
            <button
                type="button"
                onClick={add}
                title={ranges.length === 0 ? t('Add hours') : t('Add hours after a break')}
                aria-label={ranges.length === 0 ? t('Add hours') : t('Add hours after a break')}
                className="pressable flex h-9 items-center gap-1 rounded-lg px-2.5 text-footnote font-semibold text-accent hover:bg-accent-soft"
            >
                <Plus className="size-4" aria-hidden="true" />
                {ranges.length === 0 && t('Add hours')}
            </button>
        </div>
    );
}

/** A week of working hours, one compact row a day; a day without ranges is a day off. */
export function HoursEditor({ hours, onChange }: { hours: WeekRange[]; onChange: (hours: WeekRange[]) => void }) {
    const t = useT();
    const names = WEEKDAYS[useLocale() === 'ka' ? 'ka' : 'en'];
    const of = (weekday: number, rows: WeekRange[] = hours) => rows.filter((row) => row.weekday === weekday).map(({ start, end }) => ({ start, end }));
    const setDay = (weekday: number, ranges: Range[], base: WeekRange[] = hours) =>
        [...base.filter((row) => row.weekday !== weekday), ...ranges.map((range) => ({ weekday, ...range }))].sort((a, b) => a.weekday - b.weekday || a.start.localeCompare(b.start));
    const copy = (from: number, days: number[]) => onChange(days.reduce((all, weekday) => setDay(weekday, of(from), all), hours));

    return (
        <ul className="divide-y divide-separator rounded-xl border border-line px-3">
            {names.map((name, index) => {
                const weekday = index + 1;
                const ranges = of(weekday);

                return (
                    <li key={weekday} className="grid gap-x-3 gap-y-1.5 py-2.5 sm:grid-cols-[9rem_minmax(0,1fr)] sm:items-center">
                        <Toggle compact checked={ranges.length > 0} onChange={(open) => onChange(setDay(weekday, open ? [{ start: '10:00', end: '18:00' }] : []))} label={<span className="font-semibold">{name}</span>} />
                        {ranges.length > 0 ? (
                            <div className="flex items-start justify-between gap-2">
                                <RangeRows ranges={ranges} onChange={(next) => onChange(setDay(weekday, next))} label={name} />
                                <DropdownMenu.Root modal={false}>
                                    <DropdownMenu.Trigger aria-label={`${name}: ${t('Copy to Monday–Friday')}`} className="pressable flex size-9 shrink-0 items-center justify-center rounded-lg text-fg-3 hover:bg-surface-2 hover:text-fg">
                                        <Copy className="size-4" aria-hidden="true" />
                                    </DropdownMenu.Trigger>
                                    <DropdownMenu.Portal>
                                        <DropdownMenu.Content align="end" sideOffset={6} collisionPadding={12} className="z-50 min-w-52 rounded-xl bg-surface p-1.5 shadow-[0_0_0_1px_var(--line),0_12px_32px_-8px_rgb(0_0_0/0.28)] outline-none">
                                            <DropdownMenu.Item onSelect={() => copy(weekday, [1, 2, 3, 4, 5])} className="flex min-h-10 cursor-pointer items-center rounded-lg px-2.5 text-callout text-fg outline-none data-highlighted:bg-fg/6">
                                                {t('Copy to Monday–Friday')}
                                            </DropdownMenu.Item>
                                            <DropdownMenu.Item onSelect={() => copy(weekday, [1, 2, 3, 4, 5, 6, 7])} className="flex min-h-10 cursor-pointer items-center rounded-lg px-2.5 text-callout text-fg outline-none data-highlighted:bg-fg/6">
                                                {t('Copy to every day')}
                                            </DropdownMenu.Item>
                                        </DropdownMenu.Content>
                                    </DropdownMenu.Portal>
                                </DropdownMenu.Root>
                            </div>
                        ) : (
                            <span className="text-footnote text-fg-3 max-sm:hidden">{t('Day off')}</span>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}
