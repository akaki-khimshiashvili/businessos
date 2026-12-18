import { useEffect, useRef, useState } from 'react';
import { call, type Availability, type FreeSlot } from '@/lib/book';
import { cn } from '@/lib/cn';
import { addDays, weekdayOf, WEEKDAYS } from '@/lib/clinic';
import { useLocale, useT } from '@/lib/i18n';
import { Indicator, prefersReducedMotion, useIndicator } from './kit';

interface Props {
    /** Builds the availability address for a date range (the caller adds the service and doctor). */
    url: (from: string, to: string) => string;
    /** Changes when what is offered may have changed (another doctor, or a refusal): reloads. */
    version: string | number;
    today: string;
    lastDate: string;
    showDoctor: boolean;
    selected: { date: string; time: string } | null;
    /** A day to jump to (the "earliest" shortcut), when it has free times. */
    wantDate?: string | null;
    onPick: (date: string, slot: FreeSlot) => void;
    onUnavailable?: (message: string) => void;
}

const WINDOW_DAYS = 30;

/** A strip of the coming days (disabled when nothing is free) and the free times of the chosen day as chips. */
export function DayTimes({ url, version, today, lastDate, showDoctor, selected, wantDate, onPick, onUnavailable }: Props) {
    const t = useT();
    const locale = useLocale();
    const strip = useRef<HTMLDivElement>(null);
    const [data, setData] = useState<Pick<Availability, 'days' | 'slots'> | null>(null);
    const [end, setEnd] = useState(() => minDate(addDays(today, WINDOW_DAYS), lastDate));
    const [loading, setLoading] = useState(true);
    const [failed, setFailed] = useState(false);
    const [date, setDate] = useState<string | null>(selected?.date ?? null);
    const [slotsKey, setSlotsKey] = useState(0);

    useEffect(() => {
        let current = true;
        const last = minDate(addDays(today, WINDOW_DAYS), lastDate);

        setLoading(true);
        setFailed(false);
        setEnd(last);

        call<Availability>('GET', url(today, last)).then((reply) => {
            if (!current) {
                return;
            }

            setLoading(false);

            if (reply.ok && reply.data) {
                const days = reply.data.days;

                setData({ days, slots: reply.data.slots });
                setDate((chosen) => (chosen && (days[chosen] ?? 0) > 0 ? chosen : (Object.keys(days).sort().find((day) => days[day] > 0) ?? null)));
            } else {
                setData(null);
                setFailed(true);
                onUnavailable?.(reply.data?.message ?? t('We could not load the times. Try again.'));
            }
        });

        return () => {
            current = false;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [version, today, lastDate]);

    useEffect(() => {
        if (wantDate && data && (data.days[wantDate] ?? 0) > 0) {
            setDate(wantDate);
        }
    }, [wantDate, data]);

    const loadMore = async () => {
        const from = addDays(end, 1);
        const to = minDate(addDays(end, WINDOW_DAYS + 1), lastDate);

        setLoading(true);

        const reply = await call<Availability>('GET', url(from, to));

        setLoading(false);

        if (reply.ok && reply.data) {
            const more = reply.data;

            setData((current) => ({ days: { ...current?.days, ...more.days }, slots: { ...current?.slots, ...more.slots } }));
            setEnd(to);
        }
    };

    const dates: string[] = [];

    for (let day = today; day <= end; day = addDays(day, 1)) {
        dates.push(day);
    }

    const box = useIndicator(strip, date, [dates.length, locale, data === null]);
    const slots = date && data ? (data.slots[date] ?? []) : [];
    const anyFree = data ? Object.values(data.days).some((count) => count > 0) : false;
    const names = WEEKDAYS[locale === 'ka' ? 'ka' : 'en'];

    // Keep the chosen day in view when it was changed by a shortcut.
    useEffect(() => {
        const element = date ? strip.current?.querySelector<HTMLElement>(`[data-key="${date}"]`) : null;

        if (element && strip.current) {
            strip.current.scrollTo({ left: element.offsetLeft - (strip.current.clientWidth - element.offsetWidth) / 2, behavior: prefersReducedMotion() ? 'auto' : 'smooth' });
        }
    }, [date, data === null]);

    return (
        <div className="flex flex-col gap-4">
            <div ref={strip} role="group" aria-label={t('Day')} className="relative -mx-4 flex snap-x snap-proximity gap-2 overflow-x-auto px-4 pb-1 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                <Indicator box={box} animate className="!top-0 !h-[4.25rem] rounded-2xl bg-accent" />
                {dates.map((day) => {
                    const free = (data?.days[day] ?? 0) > 0;
                    const chosen = day === date;

                    return (
                        <button
                            key={day}
                            type="button"
                            data-key={day}
                            disabled={!free}
                            aria-pressed={chosen}
                            aria-label={`${names[weekdayOf(day) - 1]} ${Number(day.slice(8))}${free ? '' : ` – ${t('no free times')}`}`}
                            onClick={() => {
                                setDate(day);
                                setSlotsKey((key) => key + 1);
                            }}
                            className={cn(
                                'pressable relative flex h-[4.25rem] w-14 shrink-0 snap-start flex-col items-center justify-center gap-0.5 rounded-2xl text-center tabular-nums',
                                chosen ? 'text-accent-fg' : free ? 'bg-surface-2 text-fg [@media(hover:hover)and(pointer:fine)]:hover:bg-surface-3' : 'bg-surface-2/50 text-fg-3 opacity-45',
                                loading && !data && 'animate-pulse motion-reduce:animate-none',
                            )}
                        >
                            <span className={cn('text-[0.6875rem] font-medium', chosen ? 'text-accent-fg/80' : 'text-fg-3')}>{names[weekdayOf(day) - 1].slice(0, 3)}</span>
                            <span className="text-[1.125rem] leading-none font-semibold">{Number(day.slice(8))}</span>
                        </button>
                    );
                })}
                {end < lastDate && (
                    <button type="button" onClick={loadMore} disabled={loading} className="pressable flex h-[4.25rem] shrink-0 items-center rounded-2xl px-4 text-[0.8125rem] font-semibold text-accent">
                        {t('Later dates')}
                    </button>
                )}
            </div>

            {failed && <p className="text-[0.8125rem] text-danger" role="alert">{t('We could not load the times. Try again.')}</p>}
            {!loading && data && !anyFree && <p className="text-[0.9375rem] text-fg-2">{end < lastDate ? t('No free times in the next weeks. Try later dates.') : t('Nothing is free in the coming weeks. Please call the clinic.')}</p>}

            {date && data && (
                <div key={`${date}-${slotsKey}`} className={cn('grid grid-cols-3 gap-2 sm:grid-cols-4', showDoctor && 'sm:grid-cols-3')} role="group" aria-label={t('Times')}>
                    {slots.length === 0 && <p className="col-span-full text-[0.9375rem] text-fg-2">{t('No free times on this day.')}</p>}
                    {slots.map((slot) => {
                        const chosen = selected?.date === date && selected.time === slot.time;

                        return (
                            <button
                                key={slot.time}
                                type="button"
                                aria-pressed={chosen}
                                aria-label={showDoctor ? `${slot.time}, ${slot.doctorName}` : slot.time}
                                onClick={() => onPick(date, slot)}
                                className={cn(
                                    'pressable flex min-h-11 flex-col items-center justify-center rounded-xl px-2 py-2 tabular-nums transition-[transform,background-color,color] duration-150',
                                    chosen ? 'bg-accent text-accent-fg' : 'bg-surface-2 text-fg [@media(hover:hover)and(pointer:fine)]:hover:bg-surface-3',
                                )}
                            >
                                <span className="text-[1rem] leading-tight font-semibold">{slot.time}</span>
                                {showDoctor && <span className={cn('max-w-full truncate text-[0.6875rem]', chosen ? 'text-accent-fg/80' : 'text-fg-3')}>{slot.doctorName}</span>}
                            </button>
                        );
                    })}
                </div>
            )}
            {loading && !data && !failed && (
                <div className="grid grid-cols-3 gap-2 sm:grid-cols-4" aria-hidden="true">
                    {Array.from({ length: 6 }, (_, index) => (
                        <span key={index} className="h-11 animate-pulse rounded-xl bg-surface-2 motion-reduce:animate-none" />
                    ))}
                </div>
            )}
        </div>
    );
}

function minDate(a: string, b: string): string {
    return a < b ? a : b;
}
