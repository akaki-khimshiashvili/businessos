import { confirmDialog } from '@/Components/ui/Dialogs';
import { router, useForm, usePage } from '@inertiajs/react';
import { CalendarDays, Check, Clock, Send, Trash2, TreePalm } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import { HoursEditor, RangeRows } from '@/Components/clinic/HoursEditor';
import { PlanLimit } from '@/Components/clinic/PlanLimit';
import { chipClasses, FieldTitle, Notice } from '@/Components/clinic/shared';
import { TimeOffForm } from '@/Components/clinic/TimeOffSheet';
import { ShareInvite } from '@/Components/team/ShareInvite';
import { Button } from '@/Components/ui/Button';
import { SegmentedControl } from '@/Components/ui/SegmentedControl';
import { RoleGuide } from '@/Components/team/RoleGuide';
import { PermissionSwitches, type PermissionInfo, type Permissions } from '@/Components/team/PermissionSwitches';
import { Sheet } from '@/Components/ui/Sheet';
import { DatePicker } from '@/Components/ui/DatePicker';
import { TextField } from '@/Components/ui/TextField';
import { Toggle } from '@/Components/ui/Toggle';
import type { DoctorProfile } from '@/Components/clinic/DoctorProfile';
import { longDate, type Range, type TimeOffReason, type WeekRange } from '@/lib/clinic';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { phoneFieldProps } from '@/lib/phone';
import { useIsGeorgian } from '@/lib/shop';

export interface Doctor {
    id: number;
    name: string;
    specialty: string | null;
    phone: string | null;
    color: string;
    isActive: boolean;
    acceptsBookings: boolean;
    dailyLimit: number | null;
    isMe: boolean;
    profile: DoctorProfile;
    services: { id: number; duration: number | null; price: number | null; note: string | null }[];
    hours: WeekRange[];
    dateHours: { date: string; label: string; ranges: Range[] }[];
    timeOff: { id: number; label: string; reason: TimeOffReason; reasonLabel: string; note: string | null }[];
    login: { status: 'none' | 'invited' | 'linked'; contact: string | null; memberId?: number | null; permissions?: Permissions | null };
    upcoming: number;
    needsAttention: number;
    canDelete: boolean;
    /** Joined with their own login, but no services (or hours of their own) yet. */
    needsSetup: boolean;
}

export interface ClinicService {
    id: number;
    name: string;
    category: string | null;
    duration: number;
    price: number | null;
    salePrice: number | null;
    priceFrom: boolean;
    isActive: boolean;
}

/** Names of the colours, for screen readers. */
const COLOR_NAMES: Record<string, string> = {
    blue: 'Blue',
    green: 'Green',
    orange: 'Orange',
    purple: 'Purple',
    pink: 'Pink',
    teal: 'Teal',
    red: 'Red',
    indigo: 'Indigo',
    brown: 'Brown',
    yellow: 'Yellow',
};

/** Edit a doctor: their details, colour and services. New doctors join by invite. */
export function DoctorFormSheet({ open, doctor, services, colors, nextColor, onClose }: { open: boolean; doctor: Doctor | null; services: ClinicService[]; colors: string[]; nextColor: string; onClose: () => void }) {
    const t = useT();

    return (
        <Sheet open={open} onOpenChange={(next) => !next && onClose()} title={t('Edit doctor')}>
            {open && <DoctorForm key={doctor?.id ?? 'new'} doctor={doctor} services={services} colors={colors} nextColor={nextColor} onClose={onClose} />}
        </Sheet>
    );
}

function DoctorForm({ doctor, services, colors, nextColor, onClose }: { doctor: Doctor | null; services: ClinicService[]; colors: string[]; nextColor: string; onClose: () => void }) {
    const t = useT();
    const phoneField = phoneFieldProps(useIsGeorgian());
    const form = useForm({
        name: doctor?.name ?? '',
        specialty: doctor?.specialty ?? '',
        phone: (doctor?.phone ?? '').replace(phoneField.prefix ? /^\+995\s*/ : /^$/, ''),
        color: doctor?.color ?? nextColor,
        accepts_bookings: doctor?.acceptsBookings ?? true,
        daily_limit: doctor?.dailyLimit ? String(doctor.dailyLimit) : '',
        services: (doctor?.services ?? []).map((one) => ({ id: one.id, duration_minutes: one.duration === null ? '' : String(one.duration) })),
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            daily_limit: data.daily_limit === '' ? null : Number(data.daily_limit),
            services: data.services.map((one) => ({ id: one.id, duration_minutes: one.duration_minutes === '' ? null : Number(one.duration_minutes) })),
        }));
        const options = { preserveScroll: true, onSuccess: onClose };

        if (doctor) {
            form.put(route('doctors.update', doctor.id), options);
        }
    };

    const chosen = (id: number) => form.data.services.find((one) => one.id === id);
    const toggle = (id: number, on: boolean) => form.setData('services', on ? [...form.data.services, { id, duration_minutes: '' }] : form.data.services.filter((one) => one.id !== id));
    const all = services.length > 0 && services.every((service) => chosen(service.id));
    const serviceError = Object.entries(errors).find(([key]) => key.startsWith('services'))?.[1];

    return (
        <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
            <TextField label={t('Name')} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={errors.name} maxLength={120} autoFocus={!doctor} placeholder={t('e.g. Dr. Nino Beridze')} />
            <TextField label={t('Specialty (optional)')} value={form.data.specialty} onChange={(e) => form.setData('specialty', e.target.value)} error={errors.specialty} maxLength={120} placeholder={t('e.g. Orthodontist')} />
            <TextField label={t('Phone (optional)')} type="tel" inputMode="tel" {...phoneField} value={form.data.phone} onChange={(e) => form.setData('phone', e.target.value)} error={errors.phone} />

            <div className="flex flex-col gap-1.5">
                <FieldTitle>{t('Colour in the calendar')}</FieldTitle>
                <div role="radiogroup" aria-label={t('Colour in the calendar')} className="flex flex-wrap gap-2">
                    {colors.map((color) => (
                        <button
                            key={color}
                            type="button"
                            role="radio"
                            aria-checked={form.data.color === color}
                            aria-label={t(COLOR_NAMES[color] ?? color)}
                            data-doc={color}
                            onClick={() => form.setData('color', color)}
                            className={cn('pressable flex size-10 items-center justify-center rounded-full bg-(--doc)', form.data.color === color && 'ring-2 ring-(--doc) ring-offset-2 ring-offset-surface')}
                        >
                            {form.data.color === color && <Check className="size-5 text-surface" strokeWidth={3} aria-hidden="true" />}
                        </button>
                    ))}
                </div>
            </div>

            <div className="flex flex-col gap-1.5">
                <div className="flex items-center justify-between gap-3">
                    <FieldTitle>{t('Services they do')}</FieldTitle>
                    {services.length > 1 && (
                        <button type="button" className="hit-area text-footnote font-semibold text-accent" onClick={() => form.setData('services', all ? [] : services.map((service) => ({ id: service.id, duration_minutes: chosen(service.id)?.duration_minutes ?? '' })))}>
                            {all ? t('Clear all') : t('Select all')}
                        </button>
                    )}
                </div>
                {services.length === 0 ? (
                    <p className="rounded-xl bg-surface-2 px-4 py-3 text-footnote text-fg-2">{t('Add services first, then choose which of them this doctor does.')}</p>
                ) : (
                    <ul className="divide-y divide-separator rounded-xl shadow-[inset_0_0_0_1px_var(--line)]">
                        {services.map((service) => {
                            const own = chosen(service.id);

                            return (
                                <li key={service.id} className="flex items-center gap-3 px-3.5 py-1">
                                    <label className="flex min-h-11 min-w-0 flex-1 cursor-pointer items-center gap-3 py-1">
                                        <input type="checkbox" className="size-5 shrink-0 accent-[var(--accent)]" checked={own !== undefined} onChange={(e) => toggle(service.id, e.target.checked)} />
                                        <span className="flex min-w-0 flex-col">
                                            <span className="text-callout text-fg">{service.name}</span>
                                            {!service.isActive && <span className="text-caption text-fg-3">{t('Switched off')}</span>}
                                        </span>
                                    </label>
                                    {own && (
                                        <TextField
                                            label={t('Own duration for :name, minutes', { name: service.name })}
                                            hideLabel
                                            compact
                                            inputMode="numeric"
                                            className="w-24 shrink-0"
                                            placeholder={String(service.duration)}
                                            trailing={<span className="pr-2.5 text-caption text-fg-3">{t('min')}</span>}
                                            value={own.duration_minutes}
                                            onChange={(e) => form.setData('services', form.data.services.map((one) => (one.id === service.id ? { ...one, duration_minutes: e.target.value.replace(/\D/g, '') } : one)))}
                                        />
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                )}
                {services.length > 0 && <p className="px-1 text-footnote text-fg-3">{t('Leave the duration empty to use the service’s own.')}</p>}
                {serviceError && (
                    <p role="alert" className="px-1 text-footnote text-danger">
                        {serviceError}
                    </p>
                )}
            </div>

            <Toggle checked={form.data.accepts_bookings} onChange={(accepts) => form.setData('accepts_bookings', accepts)} label={t('Takes bookings from patients')} description={t('Off: your team can still book them, the AI assistant cannot.')} />
            <TextField
                label={t('Most visits a day (optional)')}
                inputMode="numeric"
                value={form.data.daily_limit}
                onChange={(e) => form.setData('daily_limit', e.target.value.replace(/\D/g, ''))}
                error={errors.daily_limit}
                hint={t('Leave empty for no limit.')}
            />
            {errors.plan && <PlanLimit message={errors.plan} />}
            <Button type="submit" size="lg" fullWidth loading={form.processing} disabled={form.data.name.trim() === ''}>
                {t('Save')}
            </Button>
        </form>
    );
}

export type ScheduleTab = 'week' | 'dates' | 'off';

export function ScheduleSheet({ doctor, clinicHours, today, tab, onTab, onClose, timeOffOnly = false }: { doctor: Doctor | null; clinicHours: WeekRange[]; today: string; tab: ScheduleTab; onTab: (tab: ScheduleTab) => void; onClose: () => void; timeOffOnly?: boolean }) {
    const t = useT();

    return (
        <Sheet wide open={doctor !== null} onOpenChange={(open) => !open && onClose()} title={doctor?.name ?? ''} description={t('When they work.')}>
            {doctor && (
                <div className="flex flex-col gap-4">
                    {!timeOffOnly && <SegmentedControl<ScheduleTab>
                        label={t('Schedule')}
                        value={tab}
                        onChange={onTab}
                        options={[
                            { value: 'week', label: <><Clock aria-hidden="true" />{t('Every week')}</> },
                            { value: 'dates', label: <><CalendarDays aria-hidden="true" />{t('Single dates')}</> },
                            { value: 'off', label: <><TreePalm aria-hidden="true" />{t('Time off')}</> },
                        ]}
                    />}
                    {tab === 'week' && <WeekTab key={doctor.id} doctor={doctor} clinicHours={clinicHours} />}
                    {tab === 'dates' && <DatesTab key={doctor.id} doctor={doctor} today={today} />}
                    {tab === 'off' && <OffTab key={doctor.id} doctor={doctor} today={today} />}
                </div>
            )}
        </Sheet>
    );
}

function WeekTab({ doctor, clinicHours }: { doctor: Doctor; clinicHours: WeekRange[] }) {
    const t = useT();
    const [own, setOwn] = useState(doctor.hours.length > 0);
    const [hours, setHours] = useState<WeekRange[]>(doctor.hours.length > 0 ? doctor.hours : clinicHours);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string>();
    const [affected, setAffected] = useState<string>();

    const save = (confirm = false) => {
        router.put(
            route('doctors.hours', doctor.id),
            { hours: own ? hours : [], confirm },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onSuccess: () => {
                    setError(undefined);
                    setAffected(undefined);
                },
                onError: (errors) => {
                    setAffected(errors.affected);
                    setError(errors.affected ? undefined : Object.values(errors)[0]);
                },
            },
        );
    };

    return (
        <div className="flex flex-col gap-3">
            <Toggle
                checked={!own}
                onChange={(follows) => setOwn(!follows)}
                label={t('Same as the clinic’s hours')}
                description={own ? t('Switch on to follow the clinic’s opening hours.') : clinicHours.length === 0 ? t('The clinic has no opening hours yet. Set them in booking settings.') : t('Changes to the clinic’s hours apply to this doctor too.')}
            />
            {own && <HoursEditor hours={hours} onChange={setHours} />}
            {error && <Notice tone="danger">{error}</Notice>}
            {affected && (
                <Notice
                    action={
                        <Button variant="secondary" size="sm" loading={saving} onClick={() => save(true)}>
                            {t('Save anyway')}
                        </Button>
                    }
                >
                    {affected} {t('They stay booked and are marked for the clinic to sort out.')}
                </Notice>
            )}
            <Button size="lg" fullWidth loading={saving} onClick={() => save()}>
                {t('Save')}
            </Button>
        </div>
    );
}

function DatesTab({ doctor, today }: { doctor: Doctor; today: string }) {
    const t = useT();
    const locale = useLocale();
    const [date, setDate] = useState(today);
    const [ranges, setRanges] = useState<Range[]>([{ start: '10:00', end: '18:00' }]);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string>();

    const [affected, setAffected] = useState<string>();

    const store = (on: string, next: Range[], confirm = false) => {
        router.post(
            route('doctors.dates.store', doctor.id),
            { date: on, ranges: next, confirm },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onSuccess: () => {
                    setError(undefined);
                    setAffected(undefined);
                },
                onError: (errors) => {
                    setAffected(errors.affected);
                    setError(errors.affected ? undefined : Object.values(errors)[0]);
                },
            },
        );
    };

    return (
        <div className="flex flex-col gap-4">
            <p className="text-footnote text-pretty text-fg-2">{t('Other hours on one date: an extra Saturday, a swapped shift. They replace that day’s usual hours. For a day off, add time off.')}</p>
            {doctor.dateHours.length > 0 && (
                <ul className="divide-y divide-separator rounded-xl shadow-[inset_0_0_0_1px_var(--line)]">
                    {doctor.dateHours.map((one) => (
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
                <DatePicker label={t('Date')} today={today} min={today} value={date} onChange={setDate} />
                <RangeRows ranges={ranges} onChange={setRanges} label={t('Hours')} />
                {error && <Notice tone="danger">{error}</Notice>}
                {affected && (
                    <Notice
                        action={
                            <Button variant="secondary" size="sm" loading={saving} onClick={() => store(date, ranges, true)}>
                                {t('Save anyway')}
                            </Button>
                        }
                    >
                        {affected} {t('They stay booked and are marked for the clinic to sort out.')}
                    </Notice>
                )}
                <Button loading={saving} disabled={date === '' || ranges.length === 0} onClick={() => store(date, ranges)}>
                    {t('Save these hours')}
                </Button>
            </div>
        </div>
    );
}

function OffTab({ doctor, today }: { doctor: Doctor; today: string }) {
    const t = useT();
    const [round, setRound] = useState(0);

    return (
        <div className="flex flex-col gap-4">
            {doctor.timeOff.length > 0 && (
                <ul className="divide-y divide-separator rounded-xl shadow-[inset_0_0_0_1px_var(--line)]">
                    {doctor.timeOff.map((off) => (
                        <li key={off.id} className="flex items-center gap-3 px-4 py-2">
                            <span className="flex min-w-0 flex-1 flex-col">
                                <span className="text-callout font-semibold text-fg">{off.label}</span>
                                <span className="text-footnote text-fg-2">{[off.reasonLabel, off.note].filter(Boolean).join(' · ')}</span>
                            </span>
                            <button
                                type="button"
                                onClick={() => confirmDialog({ message: t('Remove this time off?'), confirmLabel: t('Remove') }).then((accepted) => accepted && router.delete(route('time-off.destroy', off.id), { preserveScroll: true, preserveState: true }))}
                                aria-label={t('Remove')}
                                className="pressable flex size-10 items-center justify-center rounded-lg text-fg-3 hover:bg-danger-soft hover:text-danger"
                            >
                                <Trash2 className="size-4.5" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            <TimeOffForm key={round} date={today} doctors={[]} doctorId={doctor.id} onDone={() => setRound((value) => value + 1)} />
        </div>
    );
}

/** "Invite a doctor": a new person who joins as a doctor with their own login and calendar. The doctor appears on the list once they accept. */
export function InviteSpecialistSheet({ open, list, onClose }: { open: boolean; list: PermissionInfo[]; onClose: () => void }) {
    const t = useT();

    return (
        <Sheet open={open} onOpenChange={(next) => !next && onClose()} title={t('Invite a doctor')} description={t('They get their own login and calendar, and choose their services and hours when they set up their profile.')}>
            {open && <InviteSpecialist list={list} onClose={onClose} />}
        </Sheet>
    );
}

function InviteSpecialist({ list, onClose }: { list: PermissionInfo[]; onClose: () => void }) {
    const t = useT();
    const { flash } = usePage();
    const [url, setUrl] = useState<string | null>(null);
    const chats = list.find((permission) => permission.key === 'chats');
    const form = useForm<{ channel: 'email'; email: string; permissions: Permissions }>({ channel: 'email', email: '', permissions: { own_visits: true, hand_over: true, own_money: true, chats: false } });
    const errors = form.errors as Record<string, string | undefined>;

    // The raw invite link is shown once, right after it is created.
    useEffect(() => {
        if (flash.inviteUrl) {
            setUrl(flash.inviteUrl);
        }
    }, [flash.inviteUrl]);

    if (url) {
        return <ShareInvite url={url} onDone={onClose} />;
    }

    return (
        <form
            noValidate
            className="flex flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                form.post(route('doctors.invite'), { preserveScroll: true, preserveState: true });
            }}
        >
            <RoleGuide role="doctor" short />
            {chats && <Toggle checked={Boolean(form.data.permissions.chats)} onChange={(value) => form.setData('permissions', { ...form.data.permissions, chats: value })} label={chats.label} description={chats.description} />}
            <TextField label={t('Email')} type="email" inputMode="email" autoCapitalize="none" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} error={errors.email} hint={t('We email them the link.')} autoFocus />
            {errors.plan && <PlanLimit message={errors.plan} />}
            <Button type="submit" fullWidth loading={form.processing} disabled={form.data.email.trim() === ''} icon={<Send className="size-4.5" />}>
                {t('Create invite')}
            </Button>
        </form>
    );
}

/** A doctor's own login: their own calendar and visits, and what the owner switches on besides. */
export function LoginSheet({ doctor, list, onClose }: { doctor: Doctor | null; list: PermissionInfo[]; onClose: () => void }) {
    const t = useT();

    return (
        <Sheet open={doctor !== null} onOpenChange={(open) => !open && onClose()} title={t('Login for :name', { name: doctor?.name ?? '' })} description={t('With their own login a doctor works with their own calendar and patients, and never sees colleagues’ patients. It does not use a team seat.')}>
            {doctor && <Login key={doctor.id} doctor={doctor} list={list} onClose={onClose} />}
        </Sheet>
    );
}

function Login({ doctor, list, onClose }: { doctor: Doctor; list: PermissionInfo[]; onClose: () => void }) {
    const t = useT();
    const { flash } = usePage();
    const [url, setUrl] = useState<string | null>(null);
    const form = useForm<{ channel: 'email'; email: string }>({ channel: 'email', email: '' });

    // The raw invite link is shown once, right after it is created.
    useEffect(() => {
        if (flash.inviteUrl) {
            setUrl(flash.inviteUrl);
        }
    }, [flash.inviteUrl]);

    if (url) {
        return <ShareInvite url={url} onDone={onClose} />;
    }

    if (doctor.login.status !== 'none') {
        const linked = doctor.login.status === 'linked';

        return (
            <div className="flex flex-col gap-4">
                <div className="rounded-xl bg-surface-2 px-4 py-3.5">
                    <p className="text-callout font-semibold text-fg">{linked ? t('Can log in') : t('Invite sent, not accepted yet')}</p>
                    <p className="text-footnote break-all text-fg-2">{doctor.login.contact}</p>
                </div>
                {linked && doctor.login.memberId != null && doctor.login.permissions && <DoctorAccess memberId={doctor.login.memberId} saved={doctor.login.permissions} list={list} onSaved={onClose} />}
                <Button
                    variant="danger-soft"
                    onClick={() =>
                        confirmDialog(
                            linked
                                ? { message: t('Remove the login? The doctor and their visits stay.'), confirmLabel: t('Remove the login') }
                                : { message: t('Cancel the invite? The link stops working.'), confirmLabel: t('Yes, cancel it'), cancelLabel: t('No, keep it') },
                        ).then((accepted) => accepted && router.delete(route('doctors.login.unlink', doctor.id), { preserveScroll: true, onSuccess: onClose }))
                    }
                >
                    {linked ? t('Remove the login') : t('Cancel the invite')}
                </Button>
            </div>
        );
    }

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route('doctors.login.invite', doctor.id), { preserveScroll: true, preserveState: true });
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
            <RoleGuide role="doctor" />
            <TextField label={t('Email')} type="email" inputMode="email" autoCapitalize="none" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} error={form.errors.email} hint={t('We email them the link.')} />
            <Button type="submit" fullWidth loading={form.processing} icon={<Send className="size-4.5" />}>
                {t('Create invite')}
            </Button>
        </form>
    );
}

/** What this doctor may do besides their own calendar: the owner's switches, saved for them. */
function DoctorAccess({ memberId, saved, list, onSaved }: { memberId: number; saved: Permissions; list: PermissionInfo[]; onSaved: () => void }) {
    const t = useT();
    const form = useForm<{ permissions: Permissions }>({ permissions: saved });

    return (
        <form
            noValidate
            className="flex flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                form.put(route('team.members.permissions', memberId), { preserveScroll: true, onSuccess: onSaved });
            }}
        >
            <PermissionSwitches permissions={form.data.permissions} list={list} onChange={(permissions) => form.setData('permissions', permissions)} doctor />
            <Button type="submit" fullWidth loading={form.processing}>
                {t('Save')}
            </Button>
        </form>
    );
}

/** "I am a doctor too": a new doctor for the owner, or one already on the list. */
export function AddMeSheet({ open, unlinked, onClose }: { open: boolean; unlinked: Doctor[]; onClose: () => void }) {
    const t = useT();
    const [choice, setChoice] = useState<number | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    const save = () => {
        router.post(route('doctors.me'), choice === null ? {} : { doctor_id: choice }, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setSaving(true),
            onFinish: () => setSaving(false),
            onSuccess: onClose,
            onError: (next) => setErrors(next),
        });
    };

    return (
        <Sheet open={open} onOpenChange={(next) => !next && onClose()} title={t('I am a doctor too')} description={t('Your own visits get a column in the calendar and a “Mine” view.')}>
            <div className="flex flex-col gap-4">
                {unlinked.length > 0 && (
                    <div role="radiogroup" aria-label={t('Which doctor are you?')} className="flex flex-wrap gap-2">
                        <button type="button" role="radio" aria-checked={choice === null} onClick={() => setChoice(null)} className={chipClasses(choice === null)}>
                            {t('Add me as a new doctor')}
                        </button>
                        {unlinked.map((doctor) => (
                            <button key={doctor.id} type="button" role="radio" aria-checked={choice === doctor.id} onClick={() => setChoice(doctor.id)} className={chipClasses(choice === doctor.id)}>
                                {doctor.name}
                            </button>
                        ))}
                    </div>
                )}
                {errors.plan && <PlanLimit message={errors.plan} />}
                {errors.doctor_id && <Notice tone="danger">{errors.doctor_id}</Notice>}
                <Button size="lg" loading={saving} onClick={save}>
                    {t('Confirm')}
                </Button>
            </div>
        </Sheet>
    );
}
