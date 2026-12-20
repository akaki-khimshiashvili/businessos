import { router } from '@inertiajs/react';
import { CalendarOff, ChevronLeft, ChevronRight } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { chipClasses, FieldTitle, Notice } from '@/Components/clinic/shared';
import { Button } from '@/Components/ui/Button';
import { confirmDialog } from '@/Components/ui/Dialogs';
import { Sheet } from '@/Components/ui/Sheet';
import { Spinner } from '@/Components/ui/Spinner';
import { TextField } from '@/Components/ui/TextField';
import { longDate, monthDay, monthName, REASONS, useJson, weekdayOf, type TimeOffReason } from '@/lib/clinic';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';

interface ClosedDay {
    date: string;
    id: number;
    reason: TimeOffReason;
    note: string | null;
    from: string;
    to: string;
}

interface Year {
    year: number;
    today: string;
    days: ClosedDay[];
    visits: Record<string, number>;
}

const WEEKDAYS = {
    ka: ['ორშ', 'სამ', 'ოთხ', 'ხუთ', 'პარ', 'შაბ', 'კვი'],
    en: ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'],
};

const pad = (n: number) => String(n).padStart(2, '0');

/**
 * The year as twelve months: tap a day to close the whole clinic that day (a holiday, a rest day), tap a closed day to open
 * it again. Closed days cannot be booked, on the website or by the assistant, and the assistant tells patients.
 */
export function ClosedDaysSheet({ open, onClose }: { open: boolean; onClose: () => void }) {
    const t = useT();

    return (
        <Sheet open={open} onOpenChange={(next) => !next && onClose()} title={t('Closed days')} description={t('Days the whole clinic rests this year. Nobody can book them and the assistant tells patients.')}>
            {open && <ClosedDays />}
        </Sheet>
    );
}

function ClosedDays() {
    const t = useT();
    const locale = useLocale();
    const language = locale === 'ka' ? 'ka' : 'en';
    const { data, failed, reload } = useJson<Year>(route('closed-days.index'));
    const [month, setMonth] = useState<number | null>(null);
    const [selected, setSelected] = useState<string | null>(null);
    const [reason, setReason] = useState<TimeOffReason>('holiday');
    const [note, setNote] = useState('');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (data && month === null) {
            setMonth(Number(data.today.slice(5, 7)));
        }
    }, [data, month]);

    const closed = useMemo(() => new Map((data?.days ?? []).map((day) => [day.date, day])), [data]);

    if (failed) {
        return <Notice tone="danger">{t('Could not load the calendar. Close this window and try again.')}</Notice>;
    }

    if (!data || month === null) {
        return (
            <div className="flex justify-center py-10" role="status" aria-label={t('Loading')}>
                <Spinner />
            </div>
        );
    }

    const first = `${data.year}-${pad(month)}-01`;
    const count = new Date(Date.UTC(data.year, month, 0)).getUTCDate();
    const blanks = weekdayOf(first) - 1;
    const day = selected ? (closed.get(selected) ?? null) : null;
    const visits = selected ? (data.visits[selected] ?? 0) : 0;
    const upcoming = data.days.filter((one) => one.date >= data.today);

    const choose = (date: string) => {
        setSelected(date);
        setError(null);
    };

    const close = () => {
        if (!selected) {
            return;
        }

        setSaving(true);
        router.post(
            route('closed-days.store'),
            { date: selected, reason, note: note.trim() || null },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setNote('');
                    reload();
                },
                onError: (errors) => setError(errors.date ?? t('Could not save. Try again.')),
                onFinish: () => setSaving(false),
            },
        );
    };

    const reopen = async (one: ClosedDay) => {
        const range = one.from !== one.to;

        if (range && !(await confirmDialog({ message: t('This day is part of a closure from :from to :to. Opening it opens all of those days.', { from: monthDay(one.from, locale), to: monthDay(one.to, locale) }), confirmLabel: t('Open them'), destructive: false }))) {
            return;
        }

        setSaving(true);
        router.delete(route('time-off.destroy', one.id), { preserveScroll: true, onSuccess: () => reload(), onFinish: () => setSaving(false) });
    };

    return (
        <div className="flex flex-col gap-5">
            <div className="flex flex-col gap-3 rounded-xl bg-surface-2 p-3">
                <div className="flex items-center justify-between">
                    <button type="button" aria-label={t('Previous month')} disabled={month === 1} onClick={() => setMonth(month - 1)} className="pressable flex size-10 items-center justify-center rounded-lg text-fg-2 hover:bg-fg/6 hover:text-fg disabled:opacity-30">
                        <ChevronLeft className="size-5" aria-hidden="true" />
                    </button>
                    <p aria-live="polite" className="text-headline text-fg">
                        {monthName(month, locale)} {data.year}
                    </p>
                    <button type="button" aria-label={t('Next month')} disabled={month === 12} onClick={() => setMonth(month + 1)} className="pressable flex size-10 items-center justify-center rounded-lg text-fg-2 hover:bg-fg/6 hover:text-fg disabled:opacity-30">
                        <ChevronRight className="size-5" aria-hidden="true" />
                    </button>
                </div>

                <div className="grid grid-cols-7 text-center text-caption font-semibold text-fg-3" aria-hidden="true">
                    {WEEKDAYS[language].map((name) => (
                        <span key={name} className="py-1">
                            {name}
                        </span>
                    ))}
                </div>

                <div role="grid" aria-label={`${monthName(month, locale)} ${data.year}`} className="grid grid-cols-7 gap-y-1">
                    {Array.from({ length: blanks }, (_, index) => (
                        <span key={`blank-${index}`} aria-hidden="true" />
                    ))}
                    {Array.from({ length: count }, (_, index) => {
                        const date = `${data.year}-${pad(month)}-${pad(index + 1)}`;
                        const off = closed.get(date);
                        const past = date < data.today;
                        const busy = (data.visits[date] ?? 0) > 0;

                        return (
                            <button
                                key={date}
                                type="button"
                                role="gridcell"
                                disabled={past && !off}
                                aria-selected={selected === date}
                                aria-current={date === data.today ? 'date' : undefined}
                                aria-label={`${longDate(date, locale)}${off ? `, ${t('Closed')}` : ''}`}
                                onClick={() => choose(date)}
                                className={cn(
                                    'relative mx-auto flex size-11 items-center justify-center rounded-full text-callout tabular-nums outline-none transition-colors duration-100 focus-visible:ring-2 focus-visible:ring-accent',
                                    off ? 'bg-danger-soft font-semibold text-danger' : 'text-fg hover:bg-fg/6',
                                    date === data.today && !off && 'bg-accent-soft font-semibold text-accent',
                                    past && !off && 'cursor-not-allowed text-fg-3/50 hover:bg-transparent',
                                    selected === date && 'ring-2 ring-accent',
                                )}
                            >
                                {index + 1}
                                {busy && !off && <span className="absolute bottom-1 size-1 rounded-full bg-fg-3" aria-hidden="true" />}
                            </button>
                        );
                    })}
                </div>

                <p className="flex flex-wrap items-center gap-x-4 gap-y-1 px-1 text-caption text-fg-3">
                    <span className="flex items-center gap-1.5">
                        <span className="size-2.5 rounded-full bg-danger-soft ring-1 ring-danger/40" aria-hidden="true" />
                        {t('Closed')}
                    </span>
                    <span className="flex items-center gap-1.5">
                        <span className="size-1.5 rounded-full bg-fg-3" aria-hidden="true" />
                        {t('Has visits')}
                    </span>
                </p>
            </div>

            {selected && (
                <div className="flex flex-col gap-3 rounded-xl bg-surface-2/60 p-3.5">
                    <p className="text-headline text-fg">{longDate(selected, locale)}</p>

                    {day ? (
                        <>
                            <p className="text-callout text-fg-2">
                                {t(REASONS.find((one) => one.value === day.reason)?.label ?? 'Other')}
                                {day.note ? ` · ${day.note}` : ''}
                            </p>
                            <Button variant="secondary" loading={saving} onClick={() => reopen(day)} icon={<CalendarOff className="size-4.5" />} className="self-start">
                                {t('Open this day again')}
                            </Button>
                        </>
                    ) : (
                        <>
                            <div className="flex flex-col gap-2">
                                <FieldTitle>{t('Reason')}</FieldTitle>
                                <div role="radiogroup" aria-label={t('Reason')} className="flex flex-wrap gap-2">
                                    {REASONS.filter((one) => one.value !== 'sick').map((one) => (
                                        <button key={one.value} type="button" role="radio" aria-checked={reason === one.value} onClick={() => setReason(one.value)} className={chipClasses(reason === one.value)}>
                                            {t(one.label)}
                                        </button>
                                    ))}
                                </div>
                            </div>
                            <TextField compact label={t('Note (optional)')} value={note} maxLength={200} onChange={(event) => setNote(event.target.value)} />
                            {visits > 0 && <Notice>{t('There are :count visits on this day. They will need a new time.', { count: visits })}</Notice>}
                            {error && <Notice tone="danger">{error}</Notice>}
                            <Button loading={saving} onClick={close} icon={<CalendarOff className="size-4.5" />} className="self-start">
                                {t('Close the clinic this day')}
                            </Button>
                        </>
                    )}
                </div>
            )}

            <section className="flex flex-col gap-2">
                <h3 className="px-1 text-footnote font-semibold text-fg-2">{t('Closed days to come')}</h3>
                {upcoming.length === 0 ? (
                    <p className="px-1 text-callout text-fg-3">{t('No closed days yet. Tap a day above to add one.')}</p>
                ) : (
                    <ul className="flex flex-col divide-y divide-separator overflow-hidden rounded-xl bg-surface-2/60">
                        {upcoming.map((one) => (
                            <li key={one.date}>
                                <button
                                    type="button"
                                    onClick={() => {
                                        setMonth(Number(one.date.slice(5, 7)));
                                        choose(one.date);
                                    }}
                                    className="pressable flex min-h-12 w-full items-center gap-3 px-3.5 py-2 text-left hover:bg-fg/4"
                                >
                                    <span className="w-28 shrink-0 text-callout font-semibold text-fg tabular-nums">{monthDay(one.date, locale)}</span>
                                    <span className="min-w-0 flex-1 truncate text-callout text-fg-2">
                                        {t(REASONS.find((reasonOption) => reasonOption.value === one.reason)?.label ?? 'Other')}
                                        {one.note ? ` · ${one.note}` : ''}
                                    </span>
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </section>
        </div>
    );
}
