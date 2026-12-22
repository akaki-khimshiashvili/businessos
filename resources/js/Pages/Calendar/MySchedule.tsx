import { confirmDialog } from '@/Components/ui/Dialogs';
import { router } from '@inertiajs/react';
import { CalendarClock, CalendarDays, Clock, Trash2, TreePalm, UserRound, type LucideIcon } from 'lucide-react';
import { useMemo, useState } from 'react';
import { HoursEditor, RangeRows } from '@/Components/clinic/HoursEditor';
import { Notice } from '@/Components/clinic/shared';
import { DoctorProfileSection, type DoctorProfile, type ProfileService } from '@/Components/clinic/DoctorProfile';
import { DoctorServices, type ClinicServiceChoice, type DoctorServiceLink } from '@/Components/clinic/DoctorServices';
import { TimeOffForm } from '@/Components/clinic/TimeOffSheet';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { Button } from '@/Components/ui/Button';
import { MenuSelect } from '@/Components/ui/MenuSelect';
import { DatePicker } from '@/Components/ui/DatePicker';
import { TextField } from '@/Components/ui/TextField';
import { Toggle } from '@/Components/ui/Toggle';
import { longDate, toMinutes, toTime, WEEKDAYS, type Range, type WeekRange } from '@/lib/clinic';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { useServiceIcon } from '@/lib/shop';

interface Props {
    doctor: {
        id: number;
        name: string;
        color: string;
        isMe: boolean;
        acceptsBookings: boolean;
        specialty: string | null;
        profile: DoctorProfile;
        usesClinicHours: boolean;
        hours: WeekRange[];
        preferences: { slotStep: number | null; buffer: number | null; minNotice: number | null; daysAhead: number | null; dailyLimit: number | null };
        dateHours: { date: string; ranges: Range[] }[];
        timeOff: { id: number; label: string; reasonLabel: string; note: string | null }[];
    };
    clinic: { hours: WeekRange[]; slotStep: number; buffer: number; minNotice: number; daysAhead: number };
    shortestServiceMinutes: number | null;
    doctorServices: (ProfileService & DoctorServiceLink)[];
    clinicServices: ClinicServiceChoice[];
    canSetPrices: boolean;
    options: { slotSteps: number[]; maxDaysAhead: number; maxIntervals: number };
    today: string;
    doctors: { id: number; name: string }[];
}

type Tab = 'hours' | 'booking' | 'dates' | 'services' | 'profile' | 'off';
const TABS: Tab[] = ['hours', 'booking', 'dates', 'services', 'profile', 'off'];
const NOTICES = [0, 30, 60, 120, 240, 720, 1440, 2880];

export default function MySchedule({ doctor, clinic, shortestServiceMinutes, doctorServices, clinicServices, canSetPrices, options, today, doctors }: Props) {
    const t = useT();
    const ServiceIcon = useServiceIcon();
    const locale = useLocale();
    const names = WEEKDAYS[locale === 'ka' ? 'ka' : 'en'];

    const [followsClinic, setFollowsClinic] = useState(doctor.usesClinicHours);
    const [hours, setHours] = useState<WeekRange[]>(doctor.hours.length > 0 ? doctor.hours : doctor.usesClinicHours ? clinic.hours : []);
    const [prefs, setPrefs] = useState({
        slotStep: doctor.preferences.slotStep === null ? '' : String(doctor.preferences.slotStep),
        // Always a number the doctor chose; a doctor who never set one starts from the clinic's.
        buffer: doctor.preferences.buffer === null ? '' : String(doctor.preferences.buffer),
        minNotice: doctor.preferences.minNotice === null ? '' : String(doctor.preferences.minNotice),
        daysAhead: doctor.preferences.daysAhead === null ? '' : String(doctor.preferences.daysAhead),
        dailyLimit: doctor.preferences.dailyLimit === null ? '' : String(doctor.preferences.dailyLimit),
    });
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [tab, setTab] = useState<Tab>(() => {
        const hash = typeof window === 'undefined' ? '' : window.location.hash.slice(1);

        return (TABS as string[]).includes(hash) ? (hash as Tab) : 'hours';
    });

    const setPref = (part: Partial<typeof prefs>) => setPrefs((current) => ({ ...current, ...part }));
    const effectiveHours = followsClinic ? clinic.hours : hours;
    const step = prefs.slotStep === '' ? clinic.slotStep : Number(prefs.slotStep);

    const save = (confirm = false) => {
        router.put(
            route('doctors.schedule', doctor.id),
            {
                uses_clinic_hours: followsClinic,
                hours: followsClinic ? [] : hours,
                slot_step_minutes: prefs.slotStep,
                buffer_minutes: prefs.buffer,
                min_notice_minutes: prefs.minNotice,
                days_ahead: prefs.daysAhead,
                daily_limit: prefs.dailyLimit,
                confirm,
            },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onSuccess: () => setErrors({}),
                onError: setErrors,
            },
        );
    };

    // The week as patients will see it: days with the same hours share a row ("Mon–Fri 10:00–18:00").
    const preview = useMemo(() => {
        const days = names.map((name, index) => {
            const day = effectiveHours.filter((row) => row.weekday === index + 1).sort((a, b) => a.start.localeCompare(b.start));

            return { name: name.slice(0, 3), text: day.map((row) => `${row.start}–${row.end}`).join(', ') };
        });
        const groups: { from: string; to: string; text: string }[] = [];

        days.forEach((day) => {
            const last = groups[groups.length - 1];

            if (day.text === '') {
                return;
            }

            if (last && last.text === day.text && days[days.findIndex((one) => one.name === last.to) + 1]?.name === day.name) {
                last.to = day.name;
            } else {
                groups.push({ from: day.name, to: day.name, text: day.text });
            }
        });

        return groups;
    }, [effectiveHours, names]);

    const tooShort = shortestServiceMinutes === null ? [] : effectiveHours.filter((row) => toMinutes(row.end) - toMinutes(row.start) < shortestServiceMinutes);
    const card = 'flex flex-col gap-4 rounded-xl bg-surface p-4 shadow-card';
    const stepOptions = [{ value: '', label: t('Same as the clinic (every :count min)', { count: clinic.slotStep }) }, ...options.slotSteps.map((value) => ({ value: String(value), label: t('Every :count min', { count: value }) }))];
    const noticeOptions = [{ value: '', label: t('Same as the clinic (:text)', { text: noticeText(clinic.minNotice, t) }) }, ...NOTICES.map((value) => ({ value: String(value), label: noticeText(value, t) }))];

    const tabs: { key: Tab; label: string; icon: LucideIcon }[] = [
        { key: 'hours', label: t('Hours'), icon: Clock },
        { key: 'booking', label: t('Booking'), icon: CalendarClock },
        { key: 'dates', label: t('Dates'), icon: CalendarDays },
        { key: 'services', label: t('Services'), icon: ServiceIcon },
        { key: 'profile', label: t('Profile'), icon: UserRound },
        { key: 'off', label: t('Time off'), icon: TreePalm },
    ];
    const showSide = tab === 'hours' || tab === 'booking';

    const choose = (next: Tab) => {
        setTab(next);
        window.history.replaceState(null, '', `#${next}`);
    };

    return (
        <Page>
            <PageHeader
                title={t('Profile')}
                subtitle={doctor.isMe ? t('Your working days, hours and how patients book you.') : t('Working days, hours and booking rules of :name.', { name: doctor.name })}
                back={{ href: route('calendar.index'), label: t('Calendar'), mobileOnly: true }}
                actions={
                    doctors.length > 1 ? (
                        <div className="w-56">
                            <MenuSelect<string>
                                compact
                                label={t('Doctor')}
                                value={String(doctor.id)}
                                onChange={(id) => router.get(route('my-schedule', { doctor: id }))}
                                groups={[{ options: doctors.map((one) => ({ value: String(one.id), label: one.name })) }]}
                            />
                        </div>
                    ) : undefined
                }
            />

            {doctor.isMe && (doctorServices.length === 0 || (doctor.hours.length === 0 && !doctor.usesClinicHours)) && (
                <div className="mb-4">
                    <Notice
                        action={
                            <div className="flex flex-wrap gap-2">
                                <Button size="sm" variant="secondary" onClick={() => choose('services')}>
                                    {t('Services')}
                                </Button>
                                <Button size="sm" variant="secondary" onClick={() => choose('hours')}>
                                    {t('Hours')}
                                </Button>
                                <Button size="sm" variant="secondary" onClick={() => choose('profile')}>
                                    {t('Profile')}
                                </Button>
                            </div>
                        }
                    >
                        {t('Set up your profile: choose your services, working hours and photo. Until you have services, patients cannot book you.')}
                    </Notice>
                </div>
            )}

            {/* The tabs stay under the top of the screen while the page scrolls. They share the width (two rows on a phone), so nothing scrolls sideways. */}
            <div className="sticky top-[calc(2.75rem+var(--safe-top))] z-20 -mx-4 mb-5 px-4 pt-1 pb-3 sm:-mx-6 sm:px-6 lg:top-3 lg:-mx-10 lg:px-10 lg:pt-2">
                <div role="tablist" aria-label={t('Profile')} className="material grid grid-cols-3 gap-1 rounded-xl border border-line p-1 shadow-card sm:grid-cols-6">
                    {tabs.map((item) => (
                        <button
                            key={item.key}
                            type="button"
                            role="tab"
                            id={`tab-${item.key}`}
                            aria-selected={tab === item.key}
                            aria-controls="schedule-panel"
                            onClick={() => choose(item.key)}
                            className={cn(
                                'pressable flex h-10 min-w-0 items-center justify-center gap-1.5 rounded-lg px-2 text-footnote font-semibold text-balance transition-colors duration-150',
                                tab === item.key ? 'bg-surface text-fg shadow-[0_1px_3px_rgb(0_0_0/0.12)] dark:bg-surface-3' : 'text-fg-2 hover:bg-surface-2/70 hover:text-fg',
                            )}
                        >
                            <item.icon className={cn('size-4.5 shrink-0', tab === item.key ? 'text-accent' : 'text-fg-3')} strokeWidth={2.2} aria-hidden="true" />
                            <span className="truncate">{item.label}</span>
                        </button>
                    ))}
                </div>
            </div>

            <div className={cn('flex flex-col gap-5', showSide && 'lg:grid lg:grid-cols-[minmax(0,1fr)_minmax(0,19rem)] lg:items-start')}>
                <div id="schedule-panel" role="tabpanel" aria-labelledby={`tab-${tab}`} className={cn('flex min-w-0 flex-col gap-5', !showSide && tab !== 'services' && 'max-w-2xl')}>
                    {tab === 'hours' && (
                        <section className={card} aria-labelledby="week-title">
                            <h2 id="week-title" className="flex items-center gap-2 text-headline text-fg">
                                {t('Working days and hours')}
                            </h2>
                            <Toggle
                                compact
                                checked={followsClinic}
                                onChange={(follows) => {
                                    setFollowsClinic(follows);

                                    if (!follows && hours.length === 0) {
                                        setHours(clinic.hours);
                                    }
                                }}
                                label={t('Same as the clinic’s hours')}
                                description={followsClinic ? (clinic.hours.length === 0 ? t('The clinic has no opening hours yet.') : t('Using the clinic’s hours. Changes to them apply to you too.')) : t('Using your own hours. A day without hours is a day off.')}
                            />
                            {!followsClinic && (
                                <>
                                    <HoursEditor hours={hours} onChange={setHours} />
                                    {hours.length === 0 && <p className="text-footnote text-fg-2">{t('No working days: nobody can book you until you add hours.')}</p>}
                                    <p className="text-footnote text-fg-3">{t('Up to :count ranges a day, in steps of 5 minutes. A shift cannot run past midnight.', { count: options.maxIntervals })}</p>
                                </>
                            )}
                            {tooShort.length > 0 && shortestServiceMinutes !== null && (
                                <Notice>{t('Some hours are shorter than your shortest service (:count min), so nobody can book them.', { count: shortestServiceMinutes })}</Notice>
                            )}
                        </section>
                    )}

                    {tab === 'booking' && (
                        <section className={card} aria-labelledby="prefs-title">
                            <h2 id="prefs-title" className="text-headline text-fg">
                                {t('How patients book you')}
                            </h2>
                            <Toggle
                                compact
                                checked={doctor.acceptsBookings}
                                onChange={async (accept) => {
                                    if (!accept && !(await confirmDialog({ message: t('Patients will no longer be able to book :name online. Visits already booked stay.', { name: doctor.name }), confirmLabel: t('Turn off'), destructive: false }))) {
                                        return;
                                    }

                                    router.patch(route('doctors.bookings', doctor.id), { accepts_bookings: accept }, { preserveScroll: true, preserveState: true });
                                }}
                                label={t('Accept online bookings')}
                                description={doctor.acceptsBookings ? t('Patients can book you on the booking page and through the AI assistant.') : t('Off: patients cannot book you online. Visits already booked stay, and the clinic can still book you.')}
                            />
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div className="flex flex-col gap-1.5 sm:col-span-2">
                                    <MenuSelect<string> compact label={t('Visits can start')} value={prefs.slotStep} onChange={(value) => setPref({ slotStep: value })} groups={[{ options: stepOptions }]} />
                                    <p className="px-1 text-footnote text-pretty text-fg-3">
                                        {t('These are the start times patients can choose when booking. For example, every :step min: :times.', { step, times: [0, 1, 2].map((index) => toTime(600 + index * step)).join(', ') })}
                                    </p>
                                </div>
                                <MenuSelect<string> compact label={t('Earliest booking from now')} value={prefs.minNotice} onChange={(value) => setPref({ minNotice: value })} groups={[{ options: noticeOptions }]} />
                                <TextField
                                    compact
                                    label={t('Visits a day, at most')}
                                    inputMode="numeric"
                                    value={prefs.dailyLimit}
                                    onChange={(event) => setPref({ dailyLimit: event.target.value.replace(/\D/g, '') })}
                                    placeholder={t('No limit')}
                                    error={errors.daily_limit}
                                />
                                <TextField
                                    compact
                                    label={t('Book up to (days ahead)')}
                                    inputMode="numeric"
                                    value={prefs.daysAhead}
                                    onChange={(event) => setPref({ daysAhead: event.target.value.replace(/\D/g, '') })}
                                    placeholder={String(clinic.daysAhead)}
                                    hint={t('Never further than the clinic allows (:count days).', { count: clinic.daysAhead })}
                                    error={errors.days_ahead}
                                />
                            </div>
                        </section>
                    )}

                    {tab === 'dates' && <DatesSection doctorId={doctor.id} dateHours={doctor.dateHours} today={today} />}

                    {tab === 'services' && (
                        <section className={card} aria-labelledby="services-title">
                            <h2 id="services-title" className="text-headline text-fg">
                                {t('My services')}
                            </h2>
                            <p className="text-footnote text-fg-2">{t('Choose what you do, how long it takes you and what to tell patients about it.')}</p>
                            <DoctorServices key={`${doctor.id}-${doctorServices.length}`} doctorId={doctor.id} services={clinicServices} links={doctorServices} canSetPrices={canSetPrices} />
                        </section>
                    )}

                    {tab === 'profile' && (
                        <section className={card} aria-labelledby="profile-title">
                            <h2 id="profile-title" className="text-headline text-fg">
                                {t('My profile')}
                            </h2>
                            <p className="text-footnote text-fg-2">{t('What patients and the assistant are told about you. Your services are chosen above.')}</p>
                            <DoctorProfileSection key={doctor.id} doctor={{ id: doctor.id, name: doctor.name, specialty: doctor.specialty, color: doctor.color, profile: doctor.profile }} services={doctorServices} />
                        </section>
                    )}

                    {tab === 'off' && (
                        <section className={card} aria-labelledby="off-title">
                            <h2 id="off-title" className="text-headline text-fg">
                                {t('Time off')}
                            </h2>
                            <p className="text-footnote text-fg-2">{t('Booked visits are not removed: you are shown which ones need attention.')}</p>
                            {doctor.timeOff.length > 0 && (
                                <ul className="divide-y divide-separator rounded-xl border border-line">
                                    {doctor.timeOff.map((off) => (
                                        <li key={off.id} className="flex items-center gap-3 px-3 py-1.5">
                                            <span className="flex min-w-0 flex-1 flex-col">
                                                <span className="text-callout font-semibold text-fg">{off.label}</span>
                                                <span className="text-footnote text-fg-2">{[off.reasonLabel, off.note].filter(Boolean).join(' · ')}</span>
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() => confirmDialog({ message: t('Remove this time off?'), confirmLabel: t('Remove') }).then((accepted) => accepted && router.delete(route('time-off.destroy', off.id), { preserveScroll: true, preserveState: true }))}
                                                aria-label={t('Remove')}
                                                className="pressable flex size-9 items-center justify-center rounded-lg text-fg-3 hover:bg-danger-soft hover:text-danger"
                                            >
                                                <Trash2 className="size-4" />
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <TimeOffForm date={today} doctors={[]} doctorId={doctor.id} onDone={() => router.reload({ only: ['doctor'] })} />
                        </section>
                    )}
                </div>

                {showSide && (
                    <aside className="lg:sticky lg:top-16">
                        <div className={card}>
                            <h2 className="text-headline text-fg">{t('What patients see')}</h2>
                            {effectiveHours.length === 0 ? (
                                <p className="text-footnote text-pretty text-fg-2">{t('Patients cannot book you: there are no working days.')}</p>
                            ) : (
                                <>
                                    <dl className="flex flex-col divide-y divide-separator rounded-lg border border-line text-footnote">
                                        {preview.map((group) => (
                                            <div key={group.from} className="grid grid-cols-[4.5rem_minmax(0,1fr)] gap-2 px-3 py-1.5">
                                                <dt className="font-semibold text-fg">{group.from === group.to ? group.from : `${group.from}–${group.to}`}</dt>
                                                <dd className="text-fg-2 tabular-nums">{group.text}</dd>
                                            </div>
                                        ))}
                                    </dl>
                                    <p className="text-footnote text-fg-3">{t('Every :count min', { count: step })}</p>
                                </>
                            )}
                            {errors.affected && (
                                <Notice
                                    action={
                                        <Button variant="secondary" size="sm" loading={saving} onClick={() => save(true)}>
                                            {t('Save anyway')}
                                        </Button>
                                    }
                                >
                                    {errors.affected} {t('They stay booked and are marked for the clinic to sort out.')}
                                </Notice>
                            )}
                            {Object.entries(errors)
                                .filter(([key]) => key !== 'affected' && !['buffer_minutes', 'daily_limit', 'days_ahead'].includes(key))
                                .slice(0, 1)
                                .map(([key, message]) => (
                                    <Notice key={key} tone="danger">
                                        {message}
                                    </Notice>
                                ))}
                            <Button fullWidth loading={saving} onClick={() => save(false)}>
                                {t('Save')}
                            </Button>
                        </div>
                    </aside>
                )}
            </div>
        </Page>
    );
}

function noticeText(minutes: number, t: ReturnType<typeof useT>): string {
    if (minutes === 0) {
        return t('No notice needed');
    }

    return minutes < 60 ? t(':count min', { count: minutes }) : minutes % 1440 === 0 ? t(':count days', { count: minutes / 1440 }) : t(':count hours', { count: Math.round((minutes / 60) * 10) / 10 });
}

/** One-off hours for a date: an extra Saturday, a swapped shift. A day off is time off. */
function DatesSection({ doctorId, dateHours, today }: { doctorId: number; dateHours: { date: string; ranges: Range[] }[]; today: string }) {
    const t = useT();
    const locale = useLocale();
    const [date, setDate] = useState(today);
    const [ranges, setRanges] = useState<Range[]>([{ start: '10:00', end: '18:00' }]);
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const store = (on: string, next: Range[], confirm = false) => {
        router.post(
            route('doctors.exceptions.store', doctorId),
            { date: on, ranges: next, confirm },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onSuccess: () => setErrors({}),
                onError: setErrors,
            },
        );
    };

    const message = errors.affected ?? errors.date ?? errors.ranges;

    return (
        <section className="flex flex-col gap-4 rounded-xl bg-surface p-4 shadow-card" aria-labelledby="dates-title">
            <h2 id="dates-title" className="text-headline text-fg">
                {t('Single dates')}
            </h2>
            <p className="text-footnote text-pretty text-fg-2">{t('Other hours on one date: an extra Saturday, a swapped shift. They replace that day’s usual hours. For a day off, add time off.')}</p>
            {dateHours.length > 0 && (
                <ul className="divide-y divide-separator rounded-xl border border-line">
                    {dateHours.map((one) => (
                        <li key={one.date} className="flex items-center gap-3 px-4 py-2">
                            <span className="flex min-w-0 flex-1 flex-col">
                                <span className="text-callout font-semibold text-fg">{longDate(one.date, locale)}</span>
                                <span className="text-footnote text-fg-2 tabular-nums">{one.ranges.map((range) => `${range.start}–${range.end}`).join(', ')}</span>
                            </span>
                            <button type="button" onClick={() => store(one.date, [])} aria-label={t('Remove')} className="pressable flex size-10 items-center justify-center rounded-lg text-fg-3 hover:bg-danger-soft hover:text-danger">
                                <Trash2 className="size-4.5" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            <div className="flex flex-col gap-3 rounded-xl bg-surface-2/60 p-3.5">
                <DatePicker compact label={t('Date')} today={today} min={today} value={date} onChange={setDate} />
                <RangeRows ranges={ranges} onChange={setRanges} label={t('Hours')} />
                {message && (
                    <Notice
                        tone={errors.affected ? 'warning' : 'danger'}
                        action={
                            errors.affected ? (
                                <Button variant="secondary" size="sm" loading={saving} onClick={() => store(date, ranges, true)}>
                                    {t('Save anyway')}
                                </Button>
                            ) : undefined
                        }
                    >
                        {message}
                    </Notice>
                )}
                <Button size="sm" className="self-end" loading={saving} disabled={date === '' || ranges.length === 0} onClick={() => store(date, ranges)}>
                    {t('Save these hours')}
                </Button>
            </div>
        </section>
    );
}
