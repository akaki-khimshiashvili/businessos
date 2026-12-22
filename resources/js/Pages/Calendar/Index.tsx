import { confirmDialog } from '@/Components/ui/Dialogs';
import { Link, router, usePage } from '@inertiajs/react';
import { CalendarDays, CalendarOff, Check, ChevronLeft, ChevronRight, Circle, CircleCheck, Coffee, Plus, TriangleAlert, UserRound } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { send } from '@/Components/posts/request';
import { AppointmentFormSheet, type AppointmentDraft } from '@/Components/clinic/AppointmentForm';
import { AppointmentSheet } from '@/Components/clinic/AppointmentSheet';
import { ReassignmentSheet, type ReassignmentScope } from '@/Components/clinic/ReassignmentSheet';
import { DoctorAvatar, DoctorIcon } from '@/Components/clinic/shared';
import { FreshVisitsProvider, useFreshVisitIds, useFreshVisits, useLiveVisits } from '@/lib/liveVisits';
import { blockClasses, statusIcon, TimeGrid, type GridColumn, type HoldBlock } from '@/Components/clinic/TimeGrid';
import { ClosedDaysSheet } from '@/Components/clinic/ClosedDaysSheet';
import { TimeOffSheet } from '@/Components/clinic/TimeOffSheet';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { Button, LinkButton } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import { MenuSelect } from '@/Components/ui/MenuSelect';
import { DatePicker } from '@/Components/ui/DatePicker';
import { SegmentedControl } from '@/Components/ui/SegmentedControl';
import { Sheet } from '@/Components/ui/Sheet';
import {
    addDays,
    longDate,
    monthDay,
    STATUS,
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
    view: 'day' | 'week';
    mine: boolean;
    myDoctorId: number | null;
    openAppointmentId: number | null;
    days: (Day & { count: number; load: number; closed: boolean })[];
    doctors: CalendarDoctor[];
    appointments: Appointment[];
    timeOff: TimeOffBlock[];
    holds: HoldBlock[];
    grid: Range;
    attention: { count: number; items: Appointment[] } | null;
    checklist: { hours: boolean; doctors: boolean; services: boolean; hasServices: boolean; unassigned: string[]; done: boolean } | null;
    services: BookableService[];
    bookable: BookableDoctor[];
    rules: { slotStep: number; buffer: number };
    abilities: { book: boolean; handover: boolean; manageDoctors: boolean; manageTimeOff: boolean; closeClinic: boolean };
}

export default function CalendarIndex(props: Props) {
    const ServiceIcon = useServiceIcon();
    const { date, today, view, mine, myDoctorId, days, doctors, appointments, timeOff, holds, grid, attention, checklist, services, bookable, rules, abilities, openAppointmentId } = props;
    const t = useT();
    const locale = useLocale();
    const { shop, app } = usePage().props;

    // A visit booked anywhere (website, a chat, another screen) appears here at once, and flashes.
    useLiveVisits(['appointments', 'grid', 'days', 'attention', 'timeOff', 'holds', 'doctors', 'bookable']);
    const fresh = useFreshVisitIds(appointments);
    const { url } = usePage();
    const isDoctor = shop?.role === 'doctor';
    const desktop = useMedia('(min-width: 1024px)');
    const now = useClinicNow(shop?.timezone ?? 'Asia/Tbilisi');

    const [loading, setLoading] = useState(false);
    const [picked, setPicked] = useState<number | null>(null);
    const [draft, setDraft] = useState<AppointmentDraft | null>(null);
    const [openId, setOpenId] = useState<number | null>(openAppointmentId);
    const [reassign, setReassign] = useState<ReassignmentScope | null>(null);
    const [addingTimeOff, setAddingTimeOff] = useState(false);
    const [closedDaysOpen, setClosedDaysOpen] = useState(false);
    const [timeOffShown, setTimeOffShown] = useState<TimeOffBlock | null>(null);

    // One doctor at a time: the one picked, else oneself, else the first.
    const current = doctors.find((doctor) => doctor.id === picked) ?? doctors.find((doctor) => doctor.isMe) ?? doctors[0];
    // On a big screen the day shows every doctor side by side, or one at a time (the choice is remembered; many doctors start as one).
    const [focus, setFocus] = useState<'one' | 'all'>(() => {
        const saved = typeof window === 'undefined' ? null : window.localStorage.getItem('calendar.focus');

        return saved === 'one' || saved === 'all' ? saved : doctors.length > 3 ? 'one' : 'all';
    });
    const oneDoctor = !desktop || view === 'week' || focus === 'one';
    const chooseFocus = (value: 'one' | 'all') => {
        setFocus(value);
        window.localStorage.setItem('calendar.focus', value);
    };

    const visit = (next: { date?: string; view?: 'day' | 'week'; mine?: boolean }) => {
        const to = { date, view, mine, ...next };

        router.get(
            route('calendar.index'),
            { date: to.date, ...(to.view === 'week' ? { view: 'week' } : {}), ...(to.mine && !isDoctor ? { mine: 1 } : {}) },
            { preserveState: true, preserveScroll: true, replace: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) },
        );
    };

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
            book(query.has('chat') ? { chatId: Number(query.get('chat')) || undefined } : {});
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

    const doctorHeader = (doctor: CalendarDoctor) => (
        <span className="flex min-w-0 items-center gap-2">
            <DoctorAvatar name={doctor.name} color={doctor.color} className="size-8" />
            <span className="flex min-w-0 flex-col">
                <span className="truncate text-footnote font-semibold text-fg">{doctor.name}</span>
                <span className="truncate text-caption text-fg-3">
                    {visitsFor(doctor.id, date).length > 0 ? t(':count visits', { count: visitsFor(doctor.id, date).length }) : (doctor.specialty ?? t('No visits'))}
                </span>
            </span>
        </span>
    );

    const columns: GridColumn[] =
        view === 'week'
            ? current
                ? days.map((one) => ({
                      key: one.date,
                      header: (
                          <button type="button" onClick={() => visit({ view: 'day', date: one.date })} className="flex flex-col items-center leading-tight">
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
            : (oneDoctor ? (current ? [current] : []) : doctors).map((doctor) => ({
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

    return (
        <FreshVisitsProvider value={fresh}>
        <Page>
            <PageHeader
                title={isDoctor || mine ? t('My appointments') : t('Calendar')}
                subtitle={
                    <span className="tabular-nums">
                        {view === 'week' ? weekLabel : longDate(date, app.locale)}
                        {view === 'day' && day && ` · ${day.count > 0 ? t(':count visits', { count: day.count }) : t('No visits')}`}
                    </span>
                }
                actions={
                    <>
                        {abilities.manageTimeOff && (
                            <Button variant="secondary" onClick={() => setAddingTimeOff(true)} icon={<Coffee className="size-4.5" />}>
                                {isDoctor ? t('I will be away') : t('Time off')}
                            </Button>
                        )}
                        {abilities.closeClinic && (
                            <Button variant="secondary" onClick={() => setClosedDaysOpen(true)} icon={<CalendarOff className="size-4.5" />}>
                                {t('Closed days')}
                            </Button>
                        )}
                        {abilities.book && (
                            <Button onClick={() => book()} icon={<Plus className="size-4.5" />} className="max-lg:hidden">
                                {t('New appointment')}
                            </Button>
                        )}
                    </>
                }
            />

            <div className="flex flex-col gap-5">
                {checklist && !checklist.done && <Checklist checklist={checklist} canManage={abilities.manageDoctors} />}

                {attention && attention.count > 0 && (
                    <div className="flex flex-wrap items-center gap-x-4 gap-y-3 rounded-xl bg-warning-soft px-4 py-3.5">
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


                <div className="flex flex-col gap-3">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div className="flex items-center gap-1.5">
                            <ArrowButton label={view === 'week' ? t('Previous week') : t('Previous day')} onClick={() => visit({ date: addDays(date, -step) })}>
                                <ChevronLeft className="size-5" />
                            </ArrowButton>
                            <Button size="sm" variant="secondary" onClick={() => visit({ date: today })} disabled={date === today}>
                                {t('Today')}
                            </Button>
                            <ArrowButton label={view === 'week' ? t('Next week') : t('Next day')} onClick={() => visit({ date: addDays(date, step) })}>
                                <ChevronRight className="size-5" />
                            </ArrowButton>
                            <DatePicker toolbar className="ml-1.5" label={t('Pick a date')} today={today} value={date} onChange={(next) => visit({ date: next })} />
                        </div>
                        <div className="flex flex-wrap items-end gap-x-3 gap-y-2 max-sm:w-full">
                            {!isDoctor && myDoctorId !== null && (
                                <Captioned caption={t('Whose visits')} className="max-sm:w-full">
                                    <SegmentedControl
                                        label={t('Whose visits')}
                                        className="max-sm:w-full sm:w-64"
                                        value={mine ? 'mine' : 'all'}
                                        onChange={(value) => visit({ mine: value === 'mine' })}
                                        options={[
                                            { value: 'all', label: t('All doctors’ visits') },
                                            { value: 'mine', label: t('Only mine') },
                                        ]}
                                    />
                                </Captioned>
                            )}
                            {/* Always in place on a big screen (it only dims in the week view, where one doctor is shown anyway), so the row never jumps. */}
                            <Captioned caption={t('Doctors shown')} className={cn('max-lg:hidden', view === 'week' && 'pointer-events-none opacity-50')}>
                                <SegmentedControl
                                    label={t('Doctors shown')}
                                    className="sm:w-60"
                                    value={focus}
                                    onChange={chooseFocus}
                                    options={[
                                        { value: 'one', label: t('One doctor') },
                                        { value: 'all', label: t('All together') },
                                    ]}
                                />
                            </Captioned>
                            <Captioned caption={t('View')} className="max-sm:w-full">
                                <SegmentedControl
                                    label={t('View')}
                                    className="max-sm:w-full sm:w-44"
                                    value={view}
                                    onChange={(value) => visit({ view: value })}
                                    options={[
                                        { value: 'day', label: t('Day') },
                                        { value: 'week', label: t('Week') },
                                    ]}
                                />
                            </Captioned>
                        </div>
                    </div>

                    <WeekStrip days={days} date={date} today={today} onPick={(next) => visit({ date: next })} />

                    {oneDoctor && doctors.length > 0 && (
                        <div className="w-full sm:w-72">
                            <MenuSelect<string> compact searchPlaceholder={t('Search doctors')} maxRows={5} label={t('Doctor')} value={String(current?.id ?? '')} onChange={(id) => setPicked(Number(id))} groups={[{ options: doctors.map((doctor) => ({ value: String(doctor.id), label: doctor.name, icon: UserRound })) }]} />
                        </div>
                    )}
                </div>

                {closed && doctors.length > 0 && <p className="-mb-2 px-1 text-footnote text-fg-2">{t('Nobody works on this day. You can still squeeze a visit in.')}</p>}

                <div className={cn('transition-opacity duration-150 motion-reduce:transition-none', loading && 'pointer-events-none opacity-55')} aria-busy={loading || undefined}>
                    {doctors.length === 0 ? (
                        <EmptyState
                            icon={<ServiceIcon />}
                            title={isDoctor || mine ? t('Your calendar is not set up yet') : t('No doctors yet')}
                            description={isDoctor || mine ? t('Ask the clinic owner to link your login to your name in the list of doctors.') : t('Visits are booked with a doctor. Add the first one to see the calendar.')}
                            action={abilities.manageDoctors && <LinkButton href={route('doctors.index')}>{t('Add a doctor')}</LinkButton>}
                        />
                    ) : view === 'week' && !desktop ? (
                        <Agenda days={days} appointments={current ? appointments.filter((one) => one.doctorId === current.id) : []} color={current?.color ?? 'blue'} today={today} onOpen={(one) => setOpenId(one.id)} />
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

function ArrowButton({ label, onClick, children }: { label: string; onClick: () => void; children: React.ReactNode }) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-label={label}
            className="pressable flex size-9 shrink-0 items-center justify-center rounded-lg bg-surface text-fg-2 shadow-[inset_0_0_0_1px_var(--line)] hover:text-fg"
        >
            {children}
        </button>
    );
}

/** Monday to Sunday of the shown week, each with how full it is. */
function WeekStrip({ days, date, today, onPick }: { days: Props['days']; date: string; today: string; onPick: (date: string) => void }) {
    const t = useT();

    return (
        <ul className="grid grid-cols-7 gap-1 rounded-xl bg-surface p-1 shadow-card sm:gap-1.5 sm:p-1.5">
            {days.map((day) => {
                const selected = day.date === date;

                return (
                    <li key={day.date} className="flex">
                        <button
                            type="button"
                            aria-current={selected ? 'date' : undefined}
                            aria-label={`${day.weekday} ${day.label}: ${day.closed ? t('Day off') : t(':count visits', { count: day.count })}`}
                            onClick={() => onPick(day.date)}
                            className={cn('pressable flex min-w-0 flex-1 flex-col items-center gap-0.5 rounded-lg px-1 py-2', selected ? 'bg-accent text-accent-fg' : 'text-fg hover:bg-surface-2', day.closed && !selected && 'opacity-55')}
                        >
                            <span className={cn('text-caption', selected ? 'opacity-80' : 'text-fg-3')}>{day.weekday}</span>
                            <span className="relative text-headline leading-tight tabular-nums">
                                {day.day}
                                {day.date === today && <span className={cn('absolute top-1 -right-2 size-1.5 rounded-full', selected ? 'bg-accent-fg' : 'bg-accent')} aria-hidden="true" />}
                            </span>
                            <span className={cn('mt-0.5 text-caption tabular-nums max-sm:hidden', selected ? 'opacity-80' : 'text-fg-3')}>{day.closed ? t('Day off') : day.count > 0 ? t(':count visits', { count: day.count }) : '–'}</span>
                        </button>
                    </li>
                );
            })}
        </ul>
    );
}

/** A doctor's week on a phone: a list reads better than seven narrow columns. */
function Agenda({ days, appointments, color, today, onOpen }: { days: Props['days']; appointments: Appointment[]; color: string; today: string; onOpen: (appointment: Appointment) => void }) {
    const t = useT();
    const fresh = useFreshVisits();

    if (appointments.length === 0) {
        return <EmptyState icon={<CalendarDays />} title={t('No visits this week')} />;
    }

    return (
        <ul className="flex flex-col gap-4">
            {days.map((day) => {
                const visits = appointments.filter((one) => one.date === day.date);

                return visits.length === 0 ? null : (
                    <li key={day.date} className="flex flex-col gap-2">
                        <h2 className={cn('px-1 text-footnote font-semibold', day.date === today ? 'text-accent' : 'text-fg-2')}>
                            {day.weekday}, {day.label}
                        </h2>
                        <ul className="flex flex-col gap-1.5">
                            {visits.map((one) => (
                                <li key={one.id}>
                                    <button type="button" data-doc={color} onClick={() => onOpen(one)} className={cn('flex min-h-14 w-full items-center gap-3 rounded-lg py-2 pr-3 pl-4 text-left', blockClasses(one), fresh.has(one.id) && 'visit-fresh')}>
                                        <span className="w-12 shrink-0 text-footnote font-semibold tabular-nums">{one.time}</span>
                                        <span className="flex min-w-0 flex-1 flex-col">
                                            <span className="truncate text-callout font-semibold">{one.patientName}</span>
                                            <span className="truncate text-footnote text-fg-2">{[one.serviceName, t(STATUS[one.status].label), one.source === 'assistant' ? t('Booked by assistant') : null].filter(Boolean).join(' · ')}</span>
                                        </span>
                                        {statusIcon(one)}
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </li>
                );
            })}
        </ul>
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
        <section className="rounded-xl bg-surface p-5 shadow-card" aria-labelledby="setup-title">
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

/** A control with a short visible name above it, so each choice in the toolbar says what it decides. */
function Captioned({ caption, className, children }: { caption: string; className?: string; children: ReactNode }) {
    return (
        <div className={cn('flex flex-col gap-1.5', className)}>
            <span className="px-1 text-footnote font-medium text-fg-2">{caption}</span>
            {children}
        </div>
    );
}
