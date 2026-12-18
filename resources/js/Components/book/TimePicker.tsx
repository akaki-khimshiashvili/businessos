import { ChevronLeft, ChevronRight, LoaderCircle } from 'lucide-react';
import { useEffect, useMemo, useState, type KeyboardEvent } from 'react';
import { Button } from '@/Components/ui/Button';
import { addDays, longDate, WEEKDAYS } from '@/lib/clinic';
import { cn } from '@/lib/cn';
import { call, monthCells, shiftMonth, type Availability, type FreeSlot } from '@/lib/book';
import { useLocale, useT } from '@/lib/i18n';

interface Props {
    /** Builds the availability address for a date range (the caller adds the service and doctor). */
    url: (from: string, to: string) => string;
    /** Changes when what is offered may have changed (another service or doctor, or a refusal): reloads. */
    version: string | number;
    today: string;
    lastDate: string;
    showDoctor: boolean;
    selected: { date: string; time: string } | null;
    onPick: (date: string, slot: FreeSlot) => void;
    timezone: string;
    /** A message from the server the picker shows above the times (a refusal). */
    onUnavailable?: (message: string) => void;
}

const MONTHS_KA = ['იანვარი', 'თებერვალი', 'მარტი', 'აპრილი', 'მაისი', 'ივნისი', 'ივლისი', 'აგვისტო', 'სექტემბერი', 'ოქტომბერი', 'ნოემბერი', 'დეკემბერი'];
const MONTHS_EN = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

/**
 * A month with the days that have free times marked and the others disabled, and the times of the chosen day by part
 * of the day. With no free day in the month it offers a jump to the next one that has.
 */
export function TimePicker({ url, version, today, lastDate, showDoctor, selected, onPick, timezone, onUnavailable }: Props) {
    const t = useT();
    const locale = useLocale();
    const [month, setMonth] = useState((selected?.date ?? today).slice(0, 7));
    const [data, setData] = useState<Availability | null>(null);
    const [loading, setLoading] = useState(true);
    const [failed, setFailed] = useState(false);
    const [date, setDate] = useState<string | null>(selected?.date ?? null);

    const from = month === today.slice(0, 7) ? today : `${month}-01`;
    const to = useMemo(() => {
        let last = from;

        for (let next = from; next.startsWith(month); next = addDays(next, 1)) {
            last = next;
        }

        return last;
    }, [from, month]);

    useEffect(() => {
        let current = true;
        setLoading(true);
        setFailed(false);

        call<Availability>('GET', url(from, to)).then((reply) => {
            if (!current) {
                return;
            }

            setLoading(false);

            if (reply.ok && reply.data) {
                const days = reply.data.days;

                setData(reply.data);
                setDate((current) => (current && (days[current] ?? 0) > 0 ? current : (Object.keys(days).find((day) => days[day] > 0) ?? null)));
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
    }, [version, from, to]);

    const monthName = `${(locale === 'ka' ? MONTHS_KA : MONTHS_EN)[Number(month.slice(5)) - 1]} ${month.slice(0, 4)}`;
    const slots = date && data ? (data.slots[date] ?? []) : [];
    const parts = [
        { key: 'morning', label: t('Morning'), slots: slots.filter((slot) => slot.time < '12:00') },
        { key: 'afternoon', label: t('Afternoon'), slots: slots.filter((slot) => slot.time >= '12:00' && slot.time < '17:00') },
        { key: 'evening', label: t('Evening'), slots: slots.filter((slot) => slot.time >= '17:00') },
    ].filter((part) => part.slots.length > 0);
    const freeInMonth = data ? Object.values(data.days).some((count) => count > 0) : false;

    /** Arrow keys move between the times of one part of the day, like a radio group. */
    const moveFocus = (event: KeyboardEvent<HTMLDivElement>) => {
        const keys: Record<string, number> = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 };

        if (!(event.key in keys)) {
            return;
        }

        const buttons = Array.from(event.currentTarget.querySelectorAll<HTMLButtonElement>('[role="radio"]'));
        const next = buttons[(buttons.indexOf(document.activeElement as HTMLButtonElement) + keys[event.key] + buttons.length) % buttons.length];

        event.preventDefault();
        next?.focus();
    };

    const jump = (target: string) => {
        setMonth(target.slice(0, 7));
        setDate(target);
    };

    return (
        <div className="flex flex-col gap-5">
            <div className="flex flex-col gap-3 rounded-xl bg-surface p-4 shadow-card">
                <div className="flex items-center justify-between">
                    <button type="button" onClick={() => setMonth(shiftMonth(month, -1))} disabled={month <= today.slice(0, 7)} aria-label={t('Previous month')} className="pressable flex size-11 items-center justify-center rounded-lg text-fg-2 hover:bg-surface-2 disabled:opacity-30">
                        <ChevronLeft className="size-5" />
                    </button>
                    <h3 className="text-headline text-fg" aria-live="polite">{monthName}</h3>
                    <button type="button" onClick={() => setMonth(shiftMonth(month, 1))} disabled={`${shiftMonth(month, 1)}-01` > lastDate} aria-label={t('Next month')} className="pressable flex size-11 items-center justify-center rounded-lg text-fg-2 hover:bg-surface-2 disabled:opacity-30">
                        <ChevronRight className="size-5" />
                    </button>
                </div>
                <div className="grid grid-cols-7 gap-1 text-center text-caption font-semibold text-fg-3" aria-hidden="true">
                    {WEEKDAYS[locale === 'ka' ? 'ka' : 'en'].map((name) => (
                        <span key={name}>{name.slice(0, locale === 'ka' ? 2 : 2)}</span>
                    ))}
                </div>
                <div className={cn('grid grid-cols-7 gap-1 transition-opacity', loading && 'opacity-50')} role="group" aria-label={monthName}>
                    {monthCells(month).map((cell, index) => {
                        if (cell === null) {
                            return <span key={`blank-${index}`} />;
                        }

                        const free = (data?.days[cell] ?? 0) > 0;
                        const chosen = cell === date;

                        return (
                            <button
                                key={cell}
                                type="button"
                                disabled={!free}
                                aria-pressed={chosen}
                                aria-label={`${longDate(cell, locale)}${free ? '' : ` – ${t('no free times')}`}`}
                                onClick={() => setDate(cell)}
                                className={cn(
                                    'pressable relative flex h-11 items-center justify-center rounded-lg text-callout tabular-nums',
                                    chosen ? 'bg-accent font-semibold text-accent-fg' : free ? 'bg-accent-soft font-semibold text-fg hover:bg-accent-soft/70' : 'text-fg-3 opacity-40',
                                )}
                            >
                                {Number(cell.slice(8))}
                                {free && !chosen && <span className="absolute bottom-1.5 size-1 rounded-full bg-accent" aria-hidden="true" />}
                            </button>
                        );
                    })}
                </div>
                {loading && <p className="flex items-center justify-center gap-2 text-footnote text-fg-3" role="status"><LoaderCircle className="size-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />{t('Loading times…')}</p>}
                {!loading && data && !freeInMonth && (
                    <div className="flex flex-col items-center gap-2 text-center">
                        <p className="text-callout text-fg-2">{t('No free times this month.')}</p>
                        {data.next ? (
                            <Button variant="secondary" size="sm" onClick={() => jump(data.next as string)}>
                                {t('Next free day: :date', { date: longDate(data.next, locale) })}
                            </Button>
                        ) : (
                            <p className="text-footnote text-fg-3">{t('Nothing is free in the coming weeks. Please call the clinic.')}</p>
                        )}
                    </div>
                )}
                {failed && <p className="text-center text-footnote text-danger" role="alert">{t('We could not load the times. Try again.')}</p>}
            </div>

            {date && !data && loading && (
                <div className="flex flex-wrap gap-2" aria-hidden="true">
                    {Array.from({ length: 8 }, (_, index) => (
                        <span key={index} className="h-11 w-20 animate-pulse rounded-full bg-surface-2 motion-reduce:animate-none" />
                    ))}
                </div>
            )}

            {date && data && (
                <section aria-label={longDate(date, locale)} className="flex flex-col gap-4">
                    <h3 className="text-headline text-fg">{longDate(date, locale)}</h3>
                    {parts.length === 0 && <p className="text-callout text-fg-2">{t('No free times on this day.')}</p>}
                    {parts.map((part) => (
                        <div key={part.key} className="flex flex-col gap-2">
                            <span className="px-1 text-footnote font-medium text-fg-2">{part.label}</span>
                            <div role="radiogroup" aria-label={part.label} onKeyDown={moveFocus} className="flex flex-wrap gap-2">
                                {part.slots.map((slot, index) => {
                                    const chosen = selected?.date === date && selected.time === slot.time;

                                    return (
                                        <button
                                            key={slot.time}
                                            type="button"
                                            role="radio"
                                            aria-checked={chosen}
                                            tabIndex={chosen || (selected === null && index === 0) || (selected?.date !== date && index === 0) ? 0 : -1}
                                            title={showDoctor ? slot.doctorName : undefined}
                                            aria-label={showDoctor ? `${slot.time}, ${slot.doctorName}` : slot.time}
                                            onClick={() => onPick(date, slot)}
                                            className={cn(
                                                'pressable flex min-h-11 min-w-20 flex-col items-center justify-center rounded-full px-4 py-1.5 tabular-nums',
                                                chosen ? 'bg-accent text-accent-fg' : 'bg-surface-2 text-fg hover:bg-surface-3',
                                            )}
                                        >
                                            <span className="text-callout font-semibold">{slot.time}</span>
                                            {showDoctor && <span className={cn('max-w-full truncate text-caption', chosen ? 'text-accent-fg/80' : 'text-fg-3')}>{slot.doctorName}</span>}
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    ))}
                    <p className="text-footnote text-fg-3">{t('Times are in :zone time.', { zone: timezone.split('/').pop()?.replaceAll('_', ' ') ?? timezone })}</p>
                </section>
            )}
        </div>
    );
}
