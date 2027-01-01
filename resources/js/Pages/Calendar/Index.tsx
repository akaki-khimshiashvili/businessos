import { confirmDialog } from '@/Components/ui/Dialogs';
import { Link, router, usePage } from '@inertiajs/react';
import { Check, ChevronRight, Circle, CircleCheck, TriangleAlert } from 'lucide-react';
import { useEffect, useState } from 'react';
import { send } from '@/Components/posts/request';
import { AppointmentFormSheet, type AppointmentDraft } from '@/Components/clinic/AppointmentForm';
import { AppointmentSheet } from '@/Components/clinic/AppointmentSheet';
import { AgendaList } from '@/Components/clinic/calendar/AgendaList';
import { busyOf, freeRanges, isActive, spanLabel } from '@/Components/clinic/calendar/schedule';
import { CalendarToolbar, type CalendarView } from '@/Components/clinic/calendar/Toolbar';
import { WeekStrip } from '@/Components/clinic/calendar/WeekStrip';
import { ReassignmentSheet, type ReassignmentScope } from '@/Components/clinic/ReassignmentSheet';
import { DoctorAvatar, DoctorIcon, Notice } from '@/Components/clinic/shared';
import { FreshVisitsProvider, useFreshVisitIds, useLiveVisits } from '@/lib/liveVisits';
import { TimeGrid, type GridColumn, type HoldBlock } from '@/Components/clinic/TimeGrid';
import { ClosedDaysSheet } from '@/Components/clinic/ClosedDaysSheet';
import { TimeOffSheet } from '@/Components/clinic/TimeOffSheet';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { SetupCard, type SetupProgress } from '@/Components/setup/SetupCard';
import { Button, LinkButton } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import { Sheet } from '@/Components/ui/Sheet';
import {
    addDays,
    longDate,
    monthDay,
    toMinutes,
    useClinicNow,
    useMedia,
    type Appointment,
    type BookableDoctor,
    type BookableService,
    type Day,
    type Range,
    type TimeOffBlock,
} from '@/lib/clinic';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { useIsAppointments, useServiceIcon } from '@/lib/shop';

interface CalendarDoctor {
    id: number;
    name: string;
    specialty: string | null;
    color: string;
    isActive: boolean;
    isMe: boolean;
    shifts: Record<string, Range[]>;
}

interface Props {
    date: string;
    today: string;
    /** When today's work ends ("19:00"); null when nobody works today. */
    closesAt: string | null;
    view: 'day' | 'week';
    mine: boolean;
    myDoctorId: number | null;
    openAppointmentId: number | null;
    prefillPatient: { id: number; name: string; phone: string | null } | null;
    days: (Day & { count: number; load: number; closed: boolean })[];
    doctors: CalendarDoctor[];
    appointments: Appointment[];
    timeOff: TimeOffBlock[];
    holds: HoldBlock[];
    grid: Range;
    attention: { count: number; items: Appointment[] } | null;
    /** The owner's first steps, until they are done or hidden; they take the place of the checklist. */
    setup: SetupProgress | null;
    checklist: { hours: boolean; doctors: boolean; services: boolean; hasServices: boolean; unassigned: string[]; done: boolean } | null;
    services: BookableService[];
    bookable: BookableDoctor[];
    rules: { slotStep: number; buffer: number };
    abilities: { book: boolean; handover: boolean; manageDoctors: boolean; manageTimeOff: boolean; closeClinic: boolean };
}

const VIEW_KEY = 'calendar.view';
const DOCTORS_KEY = 'calendar.doctors';

/** Day and week need the server's day or week; the list reads a week (or the day) of the same data. */
const serverView = (view: CalendarView): 'day' | 'week' => (view === 'day' ? 'day' : 'week');

function readSaved<T>(key: string, parse: (raw: string) => T | null): T | null {
    if (typeof window === 'undefined') {
        return null;
    }

    try {
        const raw = window.localStorage.getItem(key);

        return raw === null ? null : parse(raw);
    } catch {
        return null;
    }
}

export default function CalendarIndex(props: Props) {
    const ServiceIcon = useServiceIcon();
    const { date, today, closesAt, view, mine, myDoctorId, days, doctors, appointments, timeOff, holds, grid, attention, setup, checklist, services, bookable, rules, abilities, openAppointmentId, prefillPatient } = props;
    const t = useT();
    const locale = useLocale();
    const { shop } = usePage().props;

    // A visit booked anywhere (website, a chat, another screen) appears here at once, and flashes.
    useLiveVisits(['appointments', 'grid', 'days', 'attention', 'timeOff', 'holds', 'doctors', 'bookable']);
    const fresh = useFreshVisitIds(appointments, `${view}:${view === 'week' ? days[0]?.date : date}:${mine}`);
    const { url } = usePage();
    const isDoctor = shop?.role === 'doctor';
    const desktop = useMedia('(min-width: 1024px)');
    const now = useClinicNow(shop?.timezone ?? 'Asia/Tbilisi');

    const [loading, setLoading] = useState(false);
    const [draft, setDraft] = useState<AppointmentDraft | null>(null);
    const [openId, setOpenId] = useState<number | null>(openAppointmentId);
    const [reassign, setReassign] = useState<ReassignmentScope | null>(null);
    const [addingTimeOff, setAddingTimeOff] = useState(false);
    const [closedDaysOpen, setClosedDaysOpen] = useState(false);
    const [timeOffShown, setTimeOffShown] = useState<TimeOffBlock | null>(null);

    // How to look at the calendar is remembered; without a choice a phone opens the list and a big screen the day it was sent.
    const [saved, setSaved] = useState<CalendarView | null>(() => readSaved(VIEW_KEY, (raw) => (raw === 'day' || raw === 'week' || raw === 'list' ? raw : null)));
    const chosen: CalendarView = saved ?? (desktop ? view : 'list');
    // A week of seven columns does not fit a phone: it reads as the list there.
    const shownView: CalendarView = chosen === 'week' && !desktop ? 'list' : chosen;

    // Whose visits: everyone, or the ticked ones (remembered), or only oneself (the server's `mine`).
    const [picked, setPicked] = useState<number[] | null>(() =>
        readSaved(DOCTORS_KEY, (raw) => {
            const ids = JSON.parse(raw);

            return Array.isArray(ids) ? ids.filter((id): id is number => typeof id === 'number') : null;
        }),
    );
    const everyone = doctors.map((doctor) => doctor.id);
    const ticked = picked === null ? null : picked.filter((id) => everyone.includes(id));
    const filtered = mine || isDoctor || ticked === null ? doctors : doctors.filter((doctor) => ticked.includes(doctor.id));
    const shown = filtered.length > 0 ? filtered : doctors;
    const choosePicked = (next: number[] | null) => {
        setPicked(next);

        if (next === null) {
            window.localStorage.removeItem(DOCTORS_KEY);
        } else {
            window.localStorage.setItem(DOCTORS_KEY, JSON.stringify(next));
        }
    };

    // The week shows one doctor at a time: the one picked among those shown, else oneself, else the first.
    const [weekDoctor, setWeekDoctor] = useState<number | null>(null);
    const current = shown.find((doctor) => doctor.id === weekDoctor) ?? shown.find((doctor) => doctor.isMe) ?? shown[0];
    const oneDoctor = view === 'week' || shown.length === 1;

    const visit = (next: { date?: string; view?: 'day' | 'week'; mine?: boolean }, done?: () => void) => {
        const to = { date, view, mine, ...next };

        router.get(
            route('calendar.index'),
            { date: to.date, view: to.view, ...(to.mine && !isDoctor ? { mine: 1 } : {}) },
            { preserveState: true, preserveScroll: true, replace: true, onStart: () => setLoading(true), onFinish: () => {
                setLoading(false);
                done?.();
            } },
        );
    };

    const chooseView = (next: CalendarView) => {
        setSaved(next);
        window.localStorage.setItem(VIEW_KEY, next);

        if (serverView(next) !== view) {
            visit({ view: serverView(next) });
        }
    };

    // Remembered for the server too, so the next opening brings the right days at once.
    const needs = serverView(shownView);
    useEffect(() => {
        document.cookie = `calendar_view=${needs}; path=/; max-age=31536000; SameSite=Lax`;
    }, [needs]);

    // Until the first fetch below has answered, the list would show one day and then redraw as the week.
    const [catchingUp, setCatchingUp] = useState(() => serverView(shownView) !== view && shownView === 'list');

    // Opening on a view whose data is not what was sent (a phone's list needs the week): fetch it once.
    useEffect(() => {
        if (serverView(shownView) !== view) {
            visit({ view: serverView(shownView) }, () => setCatchingUp(false));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const book = (part: Partial<AppointmentDraft> = {}) => {
        const day = part.date ?? (date < today ? today : date);
        setDraft({ key: `new-${part.doctorId ?? ''}-${day}-${part.time ?? ''}`, date: day, doctorId: oneDoctor || mine ? current?.id : undefined, ...part });
    };

    // A notification opens its appointment; the "+" of the tab bar and the sidebar arrives with ?new=1.
    useEffect(() => {
        const query = new URLSearchParams(window.location.search);

        if (query.has('appointment')) {
            setOpenId(Number(query.get('appointment')) || null);
        }

        if (query.get('new') === '1' && abilities.book) {
            book({
                ...(query.has('chat') ? { chatId: Number(query.get('chat')) || undefined } : {}),
                ...(prefillPatient ? { customerId: prefillPatient.id, patientName: prefillPatient.name, patientPhone: prefillPatient.phone } : {}),
            });
        }

        // Time off that leaves visits without their doctor arrives here with the plan to sort them out.
        const toSort = query.get('reassign');

        if (toSort !== null && abilities.book) {
            setReassign(toSort === 'all' ? {} : { doctor: Number(toSort) });
        }

        if (query.has('new') || query.has('appointment') || toSort !== null) {
            query.delete('reassign');
            query.delete('new');
            query.delete('appointment');
            query.delete('chat');
            query.delete('customer');
            window.history.replaceState(window.history.state, '', window.location.pathname + (query.size > 0 ? `?${query}` : ''));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [url]);

    const step = view === 'week' ? 7 : 1;
    const day = days.find((one) => one.date === date);
    const known = appointments.find((one) => one.id === openId) ?? attention?.items.find((one) => one.id === openId);
    const colorOf = (id: number) => doctors.find((doctor) => doctor.id === id)?.color ?? bookable.find((doctor) => doctor.id === id)?.color ?? 'blue';

    const offFor = (doctorId: number, on: string) => timeOff.filter((block) => block.date === on && (block.doctorId === null || block.doctorId === doctorId));
    const holdsFor = (doctorId: number, on: string) => holds.filter((hold) => hold.doctorId === doctorId && hold.date === on);
    const visitsFor = (doctorId: number, on: string) => appointments.filter((one) => one.doctorId === doctorId && one.date === on);

    const doctorHeader = (doctor: CalendarDoctor) => {
        const count = visitsFor(doctor.id, date).filter(isActive).length;

        return (
            <span className="flex min-w-0 items-center gap-2.5">
                <DoctorAvatar name={doctor.name} color={doctor.color} className="size-8" />
                <span className="flex min-w-0 flex-col">
                    <span className="truncate text-footnote font-semibold text-fg">{doctor.name}</span>
                    <span className="truncate text-caption text-fg-3">{[doctor.specialty, count > 0 ? t(':count visits', { count }) : t('No visits')].filter(Boolean).join(' · ')}</span>
                </span>
            </span>
        );
    };

    const columns: GridColumn[] =
        view === 'week'
            ? current
                ? days.map((one) => ({
                      key: one.date,
                      header: (
                          <button type="button" onClick={() => visit({ view: 'day', date: one.date })} className="mx-auto flex flex-col items-center leading-tight">
                              <span className="text-caption text-fg-3">{one.weekday}</span>
                              <span className={cn('flex size-7 items-center justify-center rounded-full text-callout font-semibold tabular-nums', one.date === today ? 'bg-accent text-accent-fg' : 'text-fg')}>{one.day}</span>
                          </button>
                      ),
                      doctorId: current.id,
                      date: one.date,
                      color: current.color,
                      shifts: current.shifts[one.date] ?? [],
                      timeOff: offFor(current.id, one.date),
                      holds: holdsFor(current.id, one.date),
                      appointments: visitsFor(current.id, one.date),
                  }))
                : []
            : shown.map((doctor) => ({
                  key: String(doctor.id),
                  header: doctorHeader(doctor),
                  doctorId: doctor.id,
                  date,
                  color: doctor.color,
                  shifts: doctor.shifts[date] ?? [],
                  timeOff: offFor(doctor.id, date),
                  holds: holdsFor(doctor.id, date),
                  appointments: visitsFor(doctor.id, date),
              }));

    const weekLabel = `${monthDay(days[0].date, locale)} – ${monthDay(days[6].date, locale)}`;
    const closed = view === 'day' && day?.closed;

    // The one-line summary: visits shown, time still free today, and who comes next.
    const shownIds = shown.map((doctor) => doctor.id);
    const inRange = appointments.filter((one) => isActive(one) && shownIds.includes(one.doctorId) && (view === 'week' || one.date === date));
    const next = appointments
        .filter((one) => one.date === today && shownIds.includes(one.doctorId) && (one.status === 'pending' || one.status === 'confirmed') && toMinutes(one.time) >= now.minutes)
        .sort((a, b) => toMinutes(a.time) - toMinutes(b.time))[0];
    const freeLeft =
        date === today && view === 'day'
            ? shown.reduce((sum, doctor) => sum + freeRanges(doctor.shifts[today] ?? [], busyOf(visitsFor(doctor.id, today), offFor(doctor.id, today)), now.minutes).reduce((all, range) => all + range.end - range.start, 0), 0)
            : 0;
    const summary = [
        inRange.length > 0 ? t(':count visits', { count: inRange.length }) : t('No visits'),
        freeLeft > 0 ? t(':span free today', { span: spanLabel(freeLeft, t) }) : null,
        next ? t('Next: :time :name', { time: next.time, name: next.patientName }) : null,
    ]
        .filter(Boolean)
        .join(' · ');

    // Today's finished visits whose result nobody chose, asked about once the working day is over: after midnight they
    // become "done" by themselves (visits:finish-days).
    const isDayOver = now.minutes >= toMinutes(closesAt ?? '00:00');
    const unmarkedToday = isDayOver
        ? appointments.filter((one) => one.date === today && shownIds.includes(one.doctorId) && ['pending', 'confirmed', 'arrived'].includes(one.status) && toMinutes(one.endTime) <= now.minutes).length
        : 0;

    const toggleDoctor = (id: number) => {
        const before = ticked ?? everyone;
        const after = before.includes(id) ? before.filter((one) => one !== id) : [...before, id];

        if (after.length > 0) {
            choosePicked(after.length === everyone.length ? null : after);
        }
    };

    return (
        <FreshVisitsProvider value={fresh}>
        <Page>
            <PageHeader title={isDoctor || mine ? t('My appointments') : t('Calendar')} subtitle={<span className="tabular-nums">{summary}</span>} />

            <div className="flex flex-col gap-4">
                {setup ? <SetupCard setup={setup} className="mb-0" /> : checklist && !checklist.done && <Checklist checklist={checklist} canManage={abilities.manageDoctors} />}

                {attention && attention.count > 0 && (
                    <div className="flex flex-wrap items-center gap-x-4 gap-y-3 rounded-xl border border-line bg-warning-soft px-4 py-3.5">
                        <TriangleAlert className="size-5 shrink-0 text-warning" aria-hidden="true" />
                        <div className="min-w-0 flex-[1_1_14rem]">
                            <p className="text-callout font-semibold text-fg">{attention.count === 1 ? t('1 visit needs attention') : t(':count visits need attention', { count: attention.count })}</p>
                            <p className="text-footnote text-pretty text-fg-2">
                                {attention.items
                                    .slice(0, 2)
                                    .map((one) => `${one.patientName}, ${monthDay(one.date, locale)} ${one.time}`)
                                    .join(' · ')}
                                {attention.count > 2 && ' …'}
                            </p>
                        </div>
                        <Button size="sm" onClick={() => setReassign({})}>
                            {t('Sort them out')}
                        </Button>
                    </div>
                )}

                {unmarkedToday > 0 && (
                    <Notice>
                        <span className="font-semibold">{t('Visits not marked yet today: :count', { count: unmarkedToday })}</span>
                        <span className="mt-0.5 block text-footnote text-fg-2">{t('Press a visit and choose “Visit done” or “Did not come”. Visits left unmarked are marked as done automatically at midnight.')}</span>
                    </Notice>
                )}

                <CalendarToolbar
                    date={date}
                    today={today}
                    title={view === 'week' ? weekLabel : longDate(date, locale)}
                    view={shownView}
                    desktop={desktop}
                    stepLabels={view === 'week' ? { previous: t('Previous week'), next: t('Next week') } : { previous: t('Previous day'), next: t('Next day') }}
                    onStep={(direction) => visit({ date: addDays(date, direction * step) })}
                    onToday={() => visit({ date: today })}
                    onDate={(picked) => visit({ date: picked })}
                    onView={chooseView}
                    onBook={abilities.book ? () => book() : undefined}
                    specialists={
                        isDoctor
                            ? undefined
                            : {
                                  all: doctors.map((doctor) => ({ id: doctor.id, name: doctor.name, color: doctor.color, isMe: doctor.isMe })),
                                  selected: mine ? null : ticked,
                                  mine,
                                  canPickMine: myDoctorId !== null,
                                  onAll: () => {
                                      choosePicked(null);

                                      if (mine) {
                                          visit({ mine: false });
                                      }
                                  },
                                  onMine: () => visit({ mine: !mine }),
                                  onToggle: toggleDoctor,
                              }
                    }
                    menu={{
                        timeOffLabel: abilities.manageTimeOff ? (isDoctor ? t('I will be away') : t('Time off')) : null,
                        onTimeOff: () => setAddingTimeOff(true),
                        onClosedDays: abilities.closeClinic ? () => setClosedDaysOpen(true) : null,
                    }}
                />

                <WeekStrip days={days} date={date} today={today} onPick={(picked) => visit({ date: picked })} />

                {view === 'week' && shownView !== 'list' && shown.length > 1 && (
                    <ul className="scroll-area -mt-1 flex gap-1.5 overflow-x-auto" aria-label={t('Doctor')}>
                        {shown.map((doctor) => (
                            <li key={doctor.id} className="shrink-0">
                                <button
                                    type="button"
                                    aria-pressed={doctor.id === current?.id}
                                    onClick={() => setWeekDoctor(doctor.id)}
                                    className={cn(
                                        'pressable flex h-9 items-center gap-2 rounded-lg px-2.5 text-footnote font-semibold',
                                        doctor.id === current?.id ? 'bg-fg text-canvas' : 'bg-surface text-fg-2 shadow-[inset_0_0_0_1px_var(--line)] hover:text-fg',
                                    )}
                                >
                                    <DoctorAvatar name={doctor.name} color={doctor.color} className="size-6 text-[0.625rem]" />
                                    {doctor.name}
                                </button>
                            </li>
                        ))}
                    </ul>
                )}

                {closed && doctors.length > 0 && <p className="rounded-xl border border-line bg-surface px-4 py-3 text-footnote text-pretty text-fg-2">{t('Nobody works on this day. You can still squeeze a visit in.')}</p>}

                <div className={cn('transition-opacity duration-150 motion-reduce:transition-none', loading && 'pointer-events-none opacity-55')} aria-busy={loading || undefined}>
                    {doctors.length === 0 ? (
                        <EmptyState
                            icon={<ServiceIcon />}
                            title={isDoctor || mine ? t('Your calendar is not set up yet') : t('No doctors yet')}
                            description={isDoctor || mine ? t('Ask the clinic owner to link your login to your name in the list of doctors.') : t('Visits are booked with a doctor. Invite the first one to see the calendar.')}
                            action={abilities.manageDoctors && <LinkButton href={route('doctors.index')}>{t('Invite a doctor')}</LinkButton>}
                        />
                    ) : catchingUp ? (
                        <div className="min-h-96" />
                    ) : shownView === 'list' ? (
                        <AgendaList
                            days={view === 'week' ? days : days.filter((one) => one.date === date)}
                            date={date}
                            today={today}
                            now={now}
                            doctors={shown}
                            appointments={appointments}
                            timeOff={timeOff}
                            step={rules.slotStep}
                            onBook={abilities.book && shown.length <= 3 ? (part) => book(part) : undefined}
                            onOpen={(one) => setOpenId(one.id)}
                        />
                    ) : (
                        <TimeGrid
                            columns={columns}
                            range={grid}
                            step={rules.slotStep}
                            now={now}
                            onSlot={abilities.book ? (column, time) => book({ doctorId: column.doctorId, date: column.date, time }) : undefined}
                            onOpen={(one) => setOpenId(one.id)}
                            onTimeOff={setTimeOffShown}
                            onReserved={(hold) => {
                                const moving = hold.appointmentId === null ? undefined : appointments.find((one) => one.id === hold.appointmentId);
                                const minutes = toMinutes(hold.end) - toMinutes(hold.start);

                                // Reserved while changing a visit: the form opens on that visit again, not on a new one.
                                if (moving) {
                                    setDraft({ key: `edit-${moving.id}-${hold.ref}`, appointment: moving, doctorId: hold.doctorId, date: hold.date, time: hold.start, minutes, reservedRef: hold.ref });

                                    return;
                                }

                                book({ doctorId: hold.doctorId, date: hold.date, time: hold.start, minutes, reservedRef: hold.ref, patientName: hold.label ?? undefined });
                            }}
                            onReleaseHold={(hold) => {
                                send('POST', route('appointments.holds.destroy'), { ref: hold.ref }).catch(() => undefined);
                            }}
                            scrollKey={`${view}-${date}-${oneDoctor ? current?.id : 'all'}`}
                        />
                    )}
                </div>
            </div>

            <AppointmentSheet
                id={openId}
                known={known}
                doctors={[...bookable, ...doctors.filter((doctor) => !bookable.some((one) => one.id === doctor.id))]}
                onClose={() => setOpenId(null)}
                onEdit={(appointment) => {
                    setOpenId(null);
                    setDraft({ key: `edit-${appointment.id}`, appointment, date: appointment.date });
                }}
                onReassign={(appointment) => {
                    setOpenId(null);
                    setReassign({ appointment });
                }}
            />
            <AppointmentFormSheet draft={draft} services={services} doctors={bookable} onClose={() => setDraft(null)} />
            <ReassignmentSheet scope={reassign} onClose={() => setReassign(null)} />
            <ClosedDaysSheet open={closedDaysOpen} onClose={() => setClosedDaysOpen(false)} />
            <TimeOffSheet
                open={addingTimeOff}
                title={isDoctor ? t('I will be away') : undefined}
                date={date < today ? today : date}
                doctors={isDoctor ? [] : bookable}
                doctorId={isDoctor ? (shop?.doctorId ?? undefined) : undefined}
                canCloseClinic={abilities.closeClinic}
                reason={isDoctor ? 'sick' : 'vacation'}
                onDone={() => setAddingTimeOff(false)}
            />
            <TimeOffInfo
                block={timeOffShown}
                name={timeOffShown?.doctorId === null ? t('The whole clinic') : (doctors.find((doctor) => doctor.id === timeOffShown?.doctorId)?.name ?? '')}
                color={timeOffShown?.doctorId ? colorOf(timeOffShown.doctorId) : null}
                canRemove={timeOffShown !== null && (timeOffShown.doctorId === null ? abilities.closeClinic : abilities.manageTimeOff && (!isDoctor || timeOffShown.doctorId === myDoctorId))}
                onClose={() => setTimeOffShown(null)}
            />
        </Page>
        </FreshVisitsProvider>
    );
}

/** What is still missing before the calendar is any use. */
function Checklist({ checklist, canManage }: { checklist: NonNullable<Props['checklist']>; canManage: boolean }) {
    const t = useT();
    const isAppointments = useIsAppointments();
    const steps = [
        ...(isAppointments ? [{ done: checklist.hasServices, label: t('Add your services'), href: route('services.index'), detail: undefined as string | undefined }] : []),
        { done: checklist.hours, label: t('Set the clinic’s opening hours'), href: route('booking.settings') },
        { done: checklist.doctors, label: t('Add at least one doctor'), href: route('doctors.index') },
        {
            done: checklist.services,
            label: t('Choose who does each service'),
            href: checklist.unassigned.length > 0 ? route('doctors.index') : route('services.index'),
            detail: checklist.unassigned.length > 0 ? t('Without a doctor: :services', { services: checklist.unassigned.slice(0, 4).join(', ') + (checklist.unassigned.length > 4 ? '…' : '') }) : undefined,
        },
    ];
    const done = steps.filter((step) => step.done).length;

    return (
        <section className="rounded-xl border border-line bg-surface p-5" aria-labelledby="setup-title">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="setup-title" className="text-headline text-fg">
                    {t('Set up your calendar')}
                </h2>
                <span className="text-footnote text-fg-3 tabular-nums">{t(':done of :total done', { done, total: steps.length })}</span>
            </div>
            <ul className={cn('mt-3 grid gap-2', isAppointments ? 'lg:grid-cols-2 xl:grid-cols-4' : 'lg:grid-cols-3')}>
                {steps.map((step) => {
                    const body = (
                        <>
                            {step.done ? <CircleCheck className="size-5 shrink-0 text-success" aria-hidden="true" /> : <Circle className="size-5 shrink-0 text-fg-3" aria-hidden="true" />}
                            <span className="flex min-w-0 flex-1 flex-col">
                                <span className={cn('text-callout font-medium text-pretty', step.done ? 'text-fg-3' : 'text-fg')}>{step.label}</span>
                                {!step.done && step.detail && <span className="text-footnote text-pretty text-fg-3">{step.detail}</span>}
                                {step.done && <span className="sr-only">{t('Done')}</span>}
                            </span>
                        </>
                    );
                    const classes = 'flex min-h-14 items-center gap-3 rounded-lg bg-surface-2 px-3.5 py-2.5';

                    return (
                        <li key={step.label}>
                            {!step.done && canManage ? (
                                <Link href={step.href} className={cn(classes, 'pressable hover:bg-surface-3')}>
                                    {body}
                                    <ChevronRight className="size-4.5 shrink-0 text-fg-3" aria-hidden="true" />
                                </Link>
                            ) : (
                                <div className={classes}>{body}</div>
                            )}
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}

function TimeOffInfo({ block, name, color, canRemove, onClose }: { block: TimeOffBlock | null; name: string; color: string | null; canRemove: boolean; onClose: () => void }) {
    const t = useT();
    const locale = useLocale();
    const [removing, setRemoving] = useState(false);

    const remove = async () => {
        if (block && (await confirmDialog({ message: t('Remove this time off?'), confirmLabel: t('Remove') }))) {
            router.delete(route('time-off.destroy', block.id), {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setRemoving(true),
                onFinish: () => setRemoving(false),
                onSuccess: onClose,
            });
        }
    };

    return (
        <Sheet open={block !== null} onOpenChange={(open) => !open && onClose()} title={block?.reasonLabel ?? t('Time off')}>
            {block && (
                <div className="flex flex-col gap-4">
                    <div className="flex flex-col gap-1 rounded-xl bg-surface-2 px-4 py-3.5">
                        <p className="flex items-center gap-2 text-callout font-semibold text-fg">
                            {color && <DoctorIcon />}
                            {name}
                        </p>
                        <p className="text-callout text-fg-2 tabular-nums">
                            {longDate(block.date, locale)} · {block.allDay ? t('All day') : `${block.start}–${block.end}`}
                        </p>
                        {block.note && <p className="text-footnote text-fg-2">{block.note}</p>}
                    </div>
                    {canRemove ? (
                        <Button variant="danger-soft" loading={removing} onClick={remove}>
                            {t('Remove this time off')}
                        </Button>
                    ) : (
                        <Button variant="secondary" onClick={onClose} icon={<Check className="size-4.5" />}>
                            {t('Close')}
                        </Button>
                    )}
                </div>
            )}
        </Sheet>
    );
}
