import { router } from '@inertiajs/react';
import { ArrowRight, CalendarCheck, CalendarSearch, Check, ChevronUp, Phone, Stethoscope } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { send } from '@/Components/posts/request';
import { TimePicker } from '@/Components/book/TimePicker';
import { Notice, PatientContact } from '@/Components/clinic/shared';
import { Badge } from '@/Components/ui/Badge';
import { Button } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import { Sheet } from '@/Components/ui/Sheet';
import { Spinner } from '@/Components/ui/Spinner';
import type { FreeSlot } from '@/lib/book';
import { longDate, monthDay, useJson, type Appointment, type PatientMessage } from '@/lib/clinic';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';

/** One appointment, one doctor's flagged ones, or all of them. */
export type ReassignmentScope = { appointment?: number; doctor?: number };

type Item = {
    appointment: Appointment;
    action: 'move' | 'reschedule' | 'call';
    doctorId: number | null;
    doctorName: string | null;
    date: string | null;
    time: string | null;
    label: string | null;
    /** Whole days from the patient's own day to the offered one; 0 is the same day. */
    dayOffset: number | null;
    /** The doctors who do the visit's service, for choosing a time by hand. Empty when the visit has no service. */
    doctors: { id: number; name: string }[];
    /** Other good places next to the suggestion: the patient's own doctor, and another doctor. */
    alternatives: { doctorId: number; doctorName: string; date: string; time: string; label: string; dayOffset: number }[];
    message: PatientMessage;
};

type Plan = { items: Item[]; today: string; lastDate: string; timezone: string };

/** A time picked by hand from the free ones, instead of the suggestion. */
type Pick = { doctorId: number; doctorName: string; date: string; time: string };

/** The plan for appointments that can no longer happen as booked: seen first, applied only for the ones ticked. */
export function ReassignmentSheet({ scope, onClose }: { scope: ReassignmentScope | null; onClose: () => void }) {
    const t = useT();

    return (
        <Sheet
            wide
            open={scope !== null}
            onOpenChange={(open) => !open && onClose()}
            title={t('Sort out these visits')}
            description={t('Nothing changes until you apply. A new time needs the patient’s yes first.')}
        >
            {scope !== null && <Plan scope={scope} onClose={onClose} />}
        </Sheet>
    );
}

function Plan({ scope, onClose }: { scope: ReassignmentScope; onClose: () => void }) {
    const t = useT();
    const locale = useLocale();
    const plan = useJson<Plan>(route('appointments.reassignment.preview', scope));
    // Untouched: "same time, other doctor" is ticked, a new time is not.
    const [ticks, setTicks] = useState<Record<number, boolean>>({});
    const [picks, setPicks] = useState<Record<number, Pick>>({});
    const [choosing, setChoosing] = useState<number | null>(null);
    const [applying, setApplying] = useState(false);
    const [error, setError] = useState<string>();

    // A time picked for a visit is held for this person while they ask the patient, so it cannot be booked from under them.
    const [held, setHeld] = useState<Record<number, string | null>>({});
    const heldIds = useRef<Set<number>>(new Set());
    const pickKey = JSON.stringify(picks);

    useEffect(() => {
        let current = true;
        const entries = Object.entries(picks).map(([id, pick]) => [Number(id), pick] as const);
        const place = () =>
            entries.forEach(([id, pick]) => {
                heldIds.current.add(id);
                send('POST', route('appointments.holds.store'), { ref: `move:${id}`, doctor_id: pick.doctorId, date: pick.date, time: pick.time, appointment_id: id })
                    .then(() => current && setHeld((now) => ({ ...now, [id]: null })))
                    .catch((failure: Error) => current && setHeld((now) => ({ ...now, [id]: failure.message || t('This time was just taken.') })));
            });

        // A pick that was replaced or removed lets go of its hold.
        heldIds.current.forEach((id) => {
            if (!(id in picks)) {
                heldIds.current.delete(id);
                send('POST', route('appointments.holds.destroy'), { ref: `move:${id}` }).catch(() => undefined);
                setHeld((now) => ({ ...now, [id]: null }));
            }
        });
        place();
        const beat = window.setInterval(place, 60_000);

        return () => {
            current = false;
            window.clearInterval(beat);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [pickKey]);

    useEffect(
        () => () => {
            heldIds.current.forEach((id) => send('POST', route('appointments.holds.destroy'), { ref: `move:${id}` }).catch(() => undefined));
        },
        [],
    );

    if (plan.failed) {
        return (
            <Notice
                tone="danger"
                action={
                    <Button size="sm" variant="secondary" className="self-start" onClick={plan.reload}>
                        {t('Try again')}
                    </Button>
                }
            >
                {t('The plan could not be made.')}
            </Notice>
        );
    }

    if (!plan.data) {
        return (
            <div className="flex justify-center py-10 text-fg-3">
                <Spinner />
            </div>
        );
    }

    const { items, today, lastDate, timezone } = plan.data;

    if (items.length === 0) {
        return <EmptyState icon={<CalendarCheck />} title={t('All sorted')} description={t('No visit needs attention now.')} action={<Button onClick={onClose}>{t('Close')}</Button>} className="py-8" />;
    }

    // What will be applied for a visit: the time picked by hand, else the suggestion.
    const effective = (item: Item): Item => {
        const pick = picks[item.appointment.id];

        return pick
            ? { ...item, action: 'reschedule', doctorId: pick.doctorId, doctorName: pick.doctorName, date: pick.date, time: pick.time, label: `${monthDay(pick.date, locale)}, ${pick.time}`, dayOffset: null }
            : item;
    };
    const ticked = (item: Item) => effective(item).action !== 'call' && (ticks[item.appointment.id] ?? (picks[item.appointment.id] !== undefined || item.action === 'move'));
    const chosen = items.filter(ticked).map(effective);
    const when = (offset: number | null) =>
        offset === null ? null : offset === 0 ? t('Same day') : offset === 1 ? t('Next day') : offset > 1 ? t('In :count days', { count: offset }) : t(':count days earlier', { count: -offset });

    const apply = () => {
        router.post(
            route('appointments.reassignment.apply'),
            {
                items: chosen.map((item) => ({
                    appointment_id: item.appointment.id,
                    action: item.action,
                    doctor_id: item.doctorId,
                    ...(item.action === 'reschedule' ? { date: item.date, time: item.time } : {}),
                })),
            },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => {
                    setApplying(true);
                    setError(undefined);
                },
                onFinish: () => {
                    setApplying(false);
                    setTicks({});
                    setPicks({});
                    setChoosing(null);
                    plan.reload();
                },
                onError: (errors) => setError(errors.items),
            },
        );
    };

    return (
        <div className="flex flex-col gap-4">
            {error && <Notice tone="danger">{error}</Notice>}
            <ul className="flex flex-col gap-4">
                {items.map((original) => {
                    const id = original.appointment.id;

                    return (
                        <VisitCard
                            key={id}
                            warning={picks[id] !== undefined ? held[id] : null}
                            original={original}
                            item={effective(original)}
                            pick={picks[id]}
                            ticked={ticked(effective(original))}
                            when={when}
                            open={choosing === id}
                            today={today}
                            lastDate={lastDate}
                            timezone={timezone}
                            onTick={(value) => setTicks({ ...ticks, [id]: value })}
                            onToggleCalendar={() => setChoosing(choosing === id ? null : id)}
                            onPick={(next) => {
                                setPicks({ ...picks, [id]: next });
                                setTicks({ ...ticks, [id]: true });
                            }}
                        />
                    );
                })}
            </ul>
            <div className="sticky bottom-0 -mx-1 bg-surface px-1 pt-2 pb-1">
                <Button size="lg" fullWidth loading={applying} disabled={chosen.length === 0} onClick={apply}>
                    {chosen.length === 0 ? t('Tick what to change') : t('Apply :count changes', { count: chosen.length })}
                </Button>
            </div>
        </div>
    );
}

interface CardProps {
    /** Why the time picked by hand cannot be kept for this visit (someone got it first). */
    warning?: string | null;
    /** As the plan made it. */
    original: Item;
    /** With a time picked by hand applied. */
    item: Item;
    pick: Pick | undefined;
    ticked: boolean;
    when: (offset: number | null) => string | null;
    open: boolean;
    today: string;
    lastDate: string;
    timezone: string;
    onTick: (value: boolean) => void;
    onToggleCalendar: () => void;
    onPick: (pick: Pick) => void;
}

/** One visit: who and when it was, what is suggested instead (ticked to apply), other places, then the ways to reach the patient. */
function VisitCard({ warning, original, item, pick, ticked, when, open, today, lastDate, timezone, onTick, onToggleCalendar, onPick }: CardProps) {
    const t = useT();
    const locale = useLocale();
    const { appointment } = item;
    const hand = pick !== undefined;
    const call = item.action === 'call';
    const currentDoctor = original.doctors.find((doctor) => doctor.id === appointment.doctorId)?.name;
    const label = when(item.dayOffset);

    return (
        <li className="flex flex-col overflow-hidden rounded-2xl bg-surface shadow-[inset_0_0_0_1px_var(--line)]">
            <div className="flex items-start gap-3 px-4 pt-4">
                <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-accent-soft text-callout font-semibold text-accent" aria-hidden="true">
                    {Array.from(appointment.patientName.trim())[0]?.toUpperCase()}
                </span>
                <div className="min-w-0 flex-1">
                    <p className="text-callout font-semibold break-words text-fg">{appointment.patientName}</p>
                    {appointment.patientPhone && (
                        <p className="flex items-center gap-1 text-footnote text-fg-3 tabular-nums">
                            <Phone className="size-3.5" aria-hidden="true" />
                            {appointment.patientPhone}
                        </p>
                    )}
                </div>
                {appointment.attentionLabel && <Badge tone="warning" className="shrink-0">{appointment.attentionLabel}</Badge>}
            </div>

            {warning && (
                <div className="px-4 pt-3">
                    <Notice tone="warning">{warning}</Notice>
                </div>
            )}

            <div className="grid grid-cols-1 items-stretch gap-2 px-4 pt-3 sm:grid-cols-[minmax(0,1fr)_auto_minmax(0,1.25fr)] sm:gap-3">
                <div className="flex flex-col justify-center gap-0.5 rounded-xl bg-surface-2 px-3 py-2.5">
                    <span className="text-caption font-semibold tracking-wide text-fg-3 uppercase">{t('Booked')}</span>
                    <span className="text-callout font-semibold text-fg-2 tabular-nums line-through decoration-fg-3/60">
                        {longDate(appointment.date, locale)} · {appointment.time}
                    </span>
                    <span className="text-footnote text-fg-3">{[currentDoctor, appointment.serviceName].filter(Boolean).join(' · ')}</span>
                </div>

                <ArrowRight className="mx-auto size-5 self-center text-fg-3 max-sm:rotate-90" aria-hidden="true" />

                {call ? (
                    <div className="flex flex-col justify-center gap-0.5 rounded-xl bg-danger-soft px-3 py-2.5">
                        <span className="text-caption font-semibold tracking-wide text-danger uppercase">{t('No time found')}</span>
                        <span className="text-footnote text-fg">
                            {original.doctors.length === 0 ? t('This visit has no service, so no time can be found. Call the patient.') : t('No free time was found. Pick one by hand, or call the patient.')}
                        </span>
                    </div>
                ) : (
                    <label
                        className={cn(
                            'pressable flex min-h-16 cursor-pointer items-center gap-3 rounded-xl px-3 py-2.5 transition-colors has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-accent',
                            ticked ? 'bg-accent-soft shadow-[inset_0_0_0_1.5px_var(--accent)]' : 'bg-surface-2 hover:bg-surface-3',
                        )}
                    >
                        <input type="checkbox" className="peer sr-only" checked={ticked} onChange={(event) => onTick(event.target.checked)} />
                        <span
                            className={cn('flex size-6 shrink-0 items-center justify-center rounded-md transition-colors', ticked ? 'bg-accent text-accent-fg' : 'bg-surface shadow-[inset_0_0_0_1.5px_var(--line)]')}
                            aria-hidden="true"
                        >
                            {ticked && <Check className="size-4" strokeWidth={3} />}
                        </span>
                        <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                            <span className="text-caption font-semibold tracking-wide text-accent uppercase">{item.action === 'move' ? t('Same time, other doctor') : hand ? t('Picked by you') : t('Suggested')}</span>
                            <span className="text-callout font-semibold text-fg tabular-nums">
                                {longDate(item.date ?? appointment.date, locale)} · {item.time}
                            </span>
                            <span className="flex flex-wrap items-center gap-x-2 text-footnote text-fg-2">
                                <span className="inline-flex items-center gap-1">
                                    <Stethoscope className="size-3.5" aria-hidden="true" />
                                    {item.doctorName}
                                </span>
                                {!hand && label && (
                                    <Badge tone={item.dayOffset === 0 ? 'success' : 'neutral'} className="h-5 px-2">
                                        {label}
                                    </Badge>
                                )}
                            </span>
                        </span>
                    </label>
                )}
            </div>

            {!call && <p className="px-4 pt-1.5 text-footnote text-fg-3">{item.action === 'move' ? t('The time stays, only the doctor changes.') : t('A new time needs the patient’s yes first. Tick it after they agree.')}</p>}

            {original.alternatives.length > 0 && (
                <div role="group" aria-label={t('Other options')} className="flex flex-col gap-1.5 px-4 pt-3">
                    <span className="text-footnote font-medium text-fg-2">{t('Other options')}</span>
                    <div className="flex flex-wrap gap-2">
                        {original.alternatives.map((option) => {
                            const on = hand && pick.doctorId === option.doctorId && pick.date === option.date && pick.time === option.time;

                            return (
                                <button
                                    key={`${option.doctorId}-${option.date}-${option.time}`}
                                    type="button"
                                    aria-pressed={on}
                                    onClick={() => onPick({ doctorId: option.doctorId, doctorName: option.doctorName, date: option.date, time: option.time })}
                                    className={cn(
                                        'pressable flex min-h-12 flex-col items-start justify-center rounded-xl px-3.5 py-1.5 text-left',
                                        on ? 'bg-accent text-accent-fg' : 'bg-surface-2 text-fg shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3',
                                    )}
                                >
                                    <span className="text-footnote font-semibold tabular-nums">
                                        {longDate(option.date, locale)} · {option.time}
                                    </span>
                                    <span className={cn('text-caption', on ? 'text-accent-fg/80' : 'text-fg-3')}>
                                        {option.doctorName} · {when(option.dayOffset)}
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                </div>
            )}

            {open && (
                <div className="px-4 pt-3">
                    <Chooser
                        item={original}
                        today={today}
                        lastDate={lastDate}
                        timezone={timezone}
                        selected={hand ? { date: pick.date, time: pick.time } : original.date && original.time ? { date: original.date, time: original.time } : { date: appointment.date, time: '' }}
                        onPick={(date, slot) => onPick({ doctorId: slot.doctorId, doctorName: slot.doctorName, date, time: slot.time })}
                    />
                </div>
            )}

            <div className="mt-4 flex flex-wrap items-start gap-2 border-t border-separator bg-surface-2/50 px-4 py-3">
                {original.doctors.length > 0 && (
                    <Button
                        size="sm"
                        variant={call ? 'primary' : 'secondary'}
                        aria-expanded={open}
                        onClick={onToggleCalendar}
                        icon={open ? <ChevronUp className="size-4" /> : <CalendarSearch className="size-4" />}
                    >
                        {open ? t('Close the calendar') : call ? t('Find a time') : t('Choose another time')}
                    </Button>
                )}
                <PatientContact appointmentId={appointment.id} message={item.message} />
            </div>
        </li>
    );
}

/**
 * The free times for one visit, as on the booking page: a month with the days that have a free time marked, then that
 * day's times. By default every doctor who does the service; the patient's own doctor is shown first where free.
 */
function Chooser({ item, today, lastDate, timezone, selected, onPick }: { item: Item; today: string; lastDate: string; timezone: string; selected: { date: string; time: string } | null; onPick: (date: string, slot: FreeSlot) => void }) {
    const t = useT();
    // Starts with the doctor the card suggests, so the calendar matches it; "Any doctor" shows everyone's times.
    const [doctorId, setDoctorId] = useState<number | null>(item.doctorId !== null && item.doctors.some((doctor) => doctor.id === item.doctorId) ? item.doctorId : null);
    const id = item.appointment.id;

    return (
        <div className="flex flex-col gap-3 rounded-xl bg-surface-2 p-3">
            {item.doctors.length === 1 && (
                <p className="px-1 text-footnote text-fg-2">
                    {t('Doctor')}: <span className="font-semibold text-fg">{item.doctors[0].name}</span>
                </p>
            )}
            {item.doctors.length > 1 && (
                <div role="radiogroup" aria-label={t('Doctor')} className="flex flex-wrap gap-2">
                    {[{ id: null, name: t('Any doctor') }, ...item.doctors].map((doctor) => (
                        <button
                            key={doctor.id ?? 'any'}
                            type="button"
                            role="radio"
                            aria-checked={doctorId === doctor.id}
                            onClick={() => setDoctorId(doctor.id)}
                            className={cn('pressable inline-flex min-h-11 items-center rounded-full px-4 text-footnote font-semibold', doctorId === doctor.id ? 'bg-accent text-accent-fg' : 'bg-surface text-fg-2 hover:text-fg')}
                        >
                            {doctor.name}
                        </button>
                    ))}
                </div>
            )}
            <TimePicker
                url={(from, to) => route('appointments.reassignment.availability', { appointment: id, from, to, ...(doctorId !== null ? { doctor_id: doctorId } : {}) })}
                version={`${id}:${doctorId ?? 'any'}`}
                today={today}
                lastDate={lastDate}
                showDoctor={doctorId === null && item.doctors.length > 1}
                selected={selected}
                onPick={onPick}
                timezone={timezone}
            />
        </div>
    );
}
