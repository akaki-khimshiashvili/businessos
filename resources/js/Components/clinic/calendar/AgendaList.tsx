import { CalendarDays, Plus } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { blockClasses, statusIcon } from '@/Components/clinic/TimeGrid';
import { DoctorAvatar, StatusBadge } from '@/Components/clinic/shared';
import { busyOf, freeRanges, isActive } from '@/Components/clinic/calendar/schedule';
import type { StripDay } from '@/Components/clinic/calendar/WeekStrip';
import { EmptyState } from '@/Components/ui/EmptyState';
import { cn } from '@/lib/cn';
import { useFreshVisits } from '@/lib/liveVisits';
import { useLocale, useT } from '@/lib/i18n';
import { longDate, STATUS, toMinutes, toTime, type Appointment, type Range, type TimeOffBlock } from '@/lib/clinic';

export interface AgendaDoctor {
    id: number;
    name: string;
    color: string;
    shifts: Record<string, Range[]>;
}

interface Props {
    days: StripDay[];
    /** The day the page is on: the list scrolls to it when it changes. */
    date: string;
    today: string;
    now: { date: string; minutes: number };
    doctors: AgendaDoctor[];
    appointments: Appointment[];
    timeOff: TimeOffBlock[];
    step: number;
    /** Free stretches between visits, each opening the booking form; off when booking is not allowed or many are shown. */
    onBook?: (part: { doctorId: number; date: string; time: string }) => void;
    onOpen: (appointment: Appointment) => void;
}

type Row = { kind: 'visit'; start: number; appointment: Appointment } | { kind: 'gap'; start: number; end: number; doctor: AgendaDoctor };

/** Visits as a list grouped by day, with the free stretches between them (like Square's day list). */
export function AgendaList({ days, date, today, now, doctors, appointments, timeOff, step, onBook, onOpen }: Props) {
    const t = useT();
    const locale = useLocale();
    const fresh = useFreshVisits();
    const first = useRef(true);
    const byId = new Map(doctors.map((doctor) => [doctor.id, doctor]));

    useEffect(() => {
        if (first.current) {
            first.current = false;

            return;
        }

        document.getElementById(`agenda-${date}`)?.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
    }, [date]);

    const sections = days
        .map((day) => {
            const rows: Row[] = appointments
                .filter((one) => one.date === day.date && byId.has(one.doctorId))
                .map((one) => ({ kind: 'visit', start: toMinutes(one.time), appointment: one }));

            if (onBook && day.date >= today) {
                for (const doctor of doctors) {
                    const visits = appointments.filter((one) => one.date === day.date && one.doctorId === doctor.id);
                    const off = timeOff.filter((block) => block.date === day.date && (block.doctorId === null || block.doctorId === doctor.id));
                    const from = day.date === today ? Math.ceil(now.minutes / step) * step : 0;

                    for (const free of freeRanges(doctor.shifts[day.date] ?? [], busyOf(visits, off), from)) {
                        if (free.end - free.start >= step) {
                            rows.push({ kind: 'gap', start: free.start, end: free.end, doctor });
                        }
                    }
                }
            }

            return { day, rows: rows.sort((a, b) => a.start - b.start) };
        })
        .filter((section) => section.rows.length > 0);

    if (sections.length === 0) {
        return <EmptyState icon={<CalendarDays />} title={days.length > 1 ? t('No visits this week') : t('No visits')} />;
    }

    return (
        <div className="flex flex-col gap-5">
            {sections.map(({ day, rows }) => {
                const visits = rows.filter((row) => row.kind === 'visit' && isActive(row.appointment)).length;

                return (
                    <section key={day.date} id={`agenda-${day.date}`} aria-label={longDate(day.date, locale)} className="scroll-mt-14">
                        <h2 className="sticky top-12 z-10 flex items-baseline justify-between gap-3 bg-canvas py-2 text-footnote font-semibold lg:top-0">
                            <span className={day.date === today ? 'text-accent' : 'text-fg-2'}>
                                {longDate(day.date, locale)}
                                {day.date === today && ` · ${t('Today')}`}
                            </span>
                            <span className="font-normal text-fg-3 tabular-nums">{visits > 0 ? t(':count visits', { count: visits }) : t('No visits')}</span>
                        </h2>
                        <ul className="flex flex-col gap-1.5">
                            {rows.map((row) =>
                                row.kind === 'visit' ? (
                                    <li key={`v${row.appointment.id}`}>
                                        <VisitRow appointment={row.appointment} doctor={byId.get(row.appointment.doctorId)!} fresh={fresh.has(row.appointment.id)} onOpen={onOpen} />
                                    </li>
                                ) : (
                                    <li key={`g${row.doctor.id}-${row.start}`}>
                                        <button
                                            type="button"
                                            onClick={() => onBook?.({ doctorId: row.doctor.id, date: day.date, time: toTime(row.start) })}
                                            className="pressable group flex min-h-11 w-full items-center gap-3 rounded-lg border border-dashed border-line px-3 py-2 text-left text-footnote text-fg-3 transition-colors duration-150 hover:border-accent hover:bg-accent-soft hover:text-accent"
                                        >
                                            <span className="w-22 shrink-0 tabular-nums">{toTime(row.start)}</span>
                                            <span className="min-w-0 flex-1 text-pretty">{t('Free :range', { range: `${toTime(row.start)}–${toTime(row.end)}` })}</span>
                                            {doctors.length > 1 && <DoctorAvatar name={row.doctor.name} color={row.doctor.color} className="size-6 text-[0.625rem]" />}
                                            <span className="flex shrink-0 items-center gap-1 font-semibold">
                                                <Plus className="size-4" aria-hidden="true" />
                                                {t('Book')}
                                            </span>
                                        </button>
                                    </li>
                                ),
                            )}
                        </ul>
                    </section>
                );
            })}
        </div>
    );
}

function VisitRow({ appointment, doctor, fresh, onOpen }: { appointment: Appointment; doctor: AgendaDoctor; fresh: boolean; onOpen: (appointment: Appointment) => void }) {
    const t = useT();
    const cancelled = appointment.status === 'cancelled' || appointment.status === 'no_show';

    return (
        <button
            type="button"
            data-doc={doctor.color}
            onClick={() => onOpen(appointment)}
            className={cn('pressable flex min-h-14 w-full items-center gap-3 rounded-lg py-2 pr-3 pl-4 text-left', blockClasses(appointment), cancelled && 'opacity-65', fresh && 'visit-fresh')}
        >
            <span className="flex w-22 shrink-0 flex-col text-footnote tabular-nums">
                <span className="font-semibold">{appointment.time}</span>
                <span className="text-fg-3">{appointment.endTime}</span>
            </span>
            <span className="flex min-w-0 flex-1 flex-col">
                <span className={cn('truncate text-callout font-semibold', cancelled && 'line-through')}>{appointment.patientName}</span>
                <span className="truncate text-footnote text-fg-2">{[appointment.serviceName, appointment.source === 'assistant' ? t('Booked by assistant') : null].filter(Boolean).join(' · ')}</span>
            </span>
            <DoctorAvatar name={doctor.name} color={doctor.color} className="size-7 text-[0.625rem]" />
            <span className="flex shrink-0 items-center gap-1 sm:hidden">{statusIcon(appointment)}</span>
            <span className="max-sm:hidden">
                <StatusBadge status={appointment.status} />
            </span>
            <span className="sr-only">{t(STATUS[appointment.status].label)}</span>
        </button>
    );
}
