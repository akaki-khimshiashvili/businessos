import { confirmDialog } from '@/Components/ui/Dialogs';
import { useLiveVisits } from '@/lib/liveVisits';
import { router, usePage } from '@inertiajs/react';
import { CalendarClock, ChevronRight, KeyRound, Mail, Pencil, Send, Trash2, TriangleAlert, UserRound } from 'lucide-react';
import { useState } from 'react';
import type { PermissionInfo } from '@/Components/team/PermissionSwitches';
import { AddMeSheet, DoctorFormSheet, InviteSpecialistSheet, LoginSheet, ScheduleSheet, type ClinicService, type Doctor, type ScheduleTab } from '@/Components/clinic/DoctorSheets';
import { DoctorProfileSection } from '@/Components/clinic/DoctorProfile';
import { PlanLimit } from '@/Components/clinic/PlanLimit';
import { ReassignmentSheet, type ReassignmentScope } from '@/Components/clinic/ReassignmentSheet';
import { DoctorAvatar, Notice } from '@/Components/clinic/shared';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { Badge } from '@/Components/ui/Badge';
import { Sheet } from '@/Components/ui/Sheet';
import { Button, LinkButton } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import { useClinicNow, WEEKDAYS, type WeekRange } from '@/lib/clinic';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { useServiceIcon } from '@/lib/shop';
import { formatMoney } from '@/lib/money';

interface InvitedSpecialist {
    id: number;
    contact: string;
    expiresOn: string;
}

interface Props {
    doctors: Doctor[];
    services: ClinicService[];
    colors: string[];
    clinicHours: WeekRange[];
    seats: { limit: number | null; active: number; invited: number };
    invitedSpecialists: InvitedSpecialist[];
    canAddSelf: boolean;
    canChange: boolean;
    canManageDoctors: boolean;
    doctorPermissionList: PermissionInfo[];
}

export default function DoctorsIndex({ doctors, services, colors, clinicHours, seats, invitedSpecialists, canAddSelf, canChange, canManageDoctors, doctorPermissionList }: Props) {
    const t = useT();
    const ServiceIcon = useServiceIcon();
    useLiveVisits(['doctors']);
    const { shop } = usePage().props;
    const today = useClinicNow(shop?.timezone ?? 'Asia/Tbilisi').date;
    const [form, setForm] = useState<{ doctor: number | null } | null>(null);
    const [schedule, setSchedule] = useState<number | null>(null);
    const [tab, setTab] = useState<ScheduleTab>('week');
    const [login, setLogin] = useState<number | null>(null);
    const [profile, setProfile] = useState<number | null>(null);
    const [details, setDetails] = useState<number | null>(null);
    const [addingMe, setAddingMe] = useState(false);
    const [inviting, setInviting] = useState(false);
    const [reassign, setReassign] = useState<ReassignmentScope | null>(null);
    const [planError, setPlanError] = useState<string>();
    const find = (id: number | null) => doctors.find((doctor) => doctor.id === id) ?? null;
    const full = seats.limit !== null && seats.active >= seats.limit;
    const nextColor = colors[0];

    const setActive = async (doctor: Doctor, active: boolean) => {
        const question = active ? null : doctor.upcoming > 0 ? t(':name has :count coming visits. They are kept, and you choose what happens to each. Deactivate?', { name: doctor.name, count: doctor.upcoming }) : t('Deactivate :name? They can be switched on again.', { name: doctor.name });

        if (question && !(await confirmDialog({ message: question, confirmLabel: t('Deactivate') }))) {
            return;
        }

        setPlanError(undefined);
        router.patch(
            route('doctors.active', doctor.id),
            { is_active: active },
            {
                preserveScroll: true,
                preserveState: true,
                onError: (errors) => setPlanError(errors.plan),
                onSuccess: (page) => {
                    const fresh = (page.props as unknown as Props).doctors.find((one) => one.id === doctor.id);

                    if (!active && fresh && fresh.needsAttention > 0) {
                        setReassign({ doctor: doctor.id });
                    }
                },
            },
        );
    };

    const cancelInvite = async (invite: InvitedSpecialist) => {
        if (await confirmDialog({ message: t('Cancel the invite for :contact? The link stops working.', { contact: invite.contact }), confirmLabel: t('Yes, cancel it'), cancelLabel: t('No, keep it') })) {
            router.delete(route('team.invites.destroy', invite.id), { preserveScroll: true });
        }
    };

    const remove = async (doctor: Doctor) => {
        if (await confirmDialog({ message: t('Delete “:name”?', { name: doctor.name }), confirmLabel: t('Delete') })) {
            router.delete(route('doctors.destroy', doctor.id), { preserveScroll: true });
        }
    };

    return (
        <Page>
            <PageHeader
                title={t('Doctors')}
                subtitle={seats.limit === null ? t('Who patients can be booked with.') : t(':active of :limit doctors on your plan.', { active: seats.active, limit: seats.limit })}
                back={{ href: route('more'), label: t('More'), mobileOnly: true }}
                actions={
                    !canManageDoctors ? undefined : <>
                        {canAddSelf && doctors.length > 0 && (
                            <Button variant="secondary" onClick={() => setAddingMe(true)} icon={<UserRound className="size-4.5" />}>
                                {t('I am a doctor too')}
                            </Button>
                        )}
                        <Button onClick={() => setInviting(true)} icon={<Send className="size-4.5" />}>
                            {t('Invite a doctor')}
                        </Button>
                    </>
                }
            />

            <div className="flex flex-col gap-4">
                {planError && <PlanLimit message={planError} />}
                {!planError && full && (
                    <p className="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl bg-accent-soft px-4 py-3 text-callout text-fg">
                        {t('All doctor places on your plan are taken.')}
                        <LinkButton href={route('settings.plan')} size="sm" variant="ghost">
                            {t('See plans')}
                        </LinkButton>
                    </p>
                )}

                {doctors.length === 0 && invitedSpecialists.length === 0 ? (
                    <EmptyState
                        icon={<ServiceIcon />}
                        title={t('No doctors yet')}
                        description={t('Invite who sees patients. They get their own login and calendar, and choose their services and hours when they set up their profile.')}
                        action={
                            !canManageDoctors ? undefined : <div className="flex flex-wrap justify-center gap-2.5">
                                <Button onClick={() => setInviting(true)} icon={<Send className="size-4.5" />}>
                                    {t('Invite a doctor')}
                                </Button>
                                {canAddSelf && (
                                    <Button variant="secondary" onClick={() => setAddingMe(true)}>
                                        {t('I am a doctor too')}
                                    </Button>
                                )}
                            </div>
                        }
                    />
                ) : (
                    <ul className="grid gap-3 sm:grid-cols-2 2xl:grid-cols-3">
                        {invitedSpecialists.map((invite) => (
                            <li key={`invite-${invite.id}`} className="flex">
                                <InvitedCard invite={invite} canCancel={canManageDoctors} onCancel={() => cancelInvite(invite)} />
                            </li>
                        ))}
                        {doctors.map((doctor) => (
                            <li key={doctor.id} className="flex">
                                <DoctorCard doctor={doctor} onOpen={() => setDetails(doctor.id)} onReassign={() => setReassign({ doctor: doctor.id })} />
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            <Sheet open={details !== null} onOpenChange={(open) => !open && setDetails(null)} title={find(details)?.name ?? ''}>
                {find(details) && (
                    <DoctorDetails
                        doctor={find(details)!}
                        services={services}
                        canChange={canChange}
                        canManageDoctors={canManageDoctors}
                        // Each action opens its own window, so this one closes first.
                        onEdit={() => {
                            setDetails(null);
                            setForm({ doctor: details });
                        }}
                        onSchedule={() => {
                            setDetails(null);
                            setTab('week');
                            setSchedule(details);
                        }}
                        onTimeOff={() => {
                            setDetails(null);
                            setTab('off');
                            setSchedule(details);
                        }}
                        onProfile={() => {
                            setDetails(null);
                            setProfile(details);
                        }}
                        onLogin={() => {
                            setDetails(null);
                            setLogin(details);
                        }}
                        onActive={(active) => {
                            setDetails(null);
                            setActive(find(details)!, active);
                        }}
                        onDelete={() => {
                            setDetails(null);
                            remove(find(details)!);
                        }}
                        onReassign={() => {
                            setDetails(null);
                            setReassign({ doctor: details! });
                        }}
                    />
                )}
            </Sheet>
            <DoctorFormSheet open={form !== null} doctor={find(form?.doctor ?? null)} services={services} colors={colors} nextColor={nextColor} onClose={() => setForm(null)} />
            <ScheduleSheet timeOffOnly={!canChange} doctor={find(schedule)} clinicHours={clinicHours} today={today} tab={tab} onTab={setTab} onClose={() => setSchedule(null)} />
            <Sheet wide open={profile !== null} onOpenChange={(open) => !open && setProfile(null)} title={find(profile)?.name ?? ''} description={t('What patients and the assistant are told about this doctor.')}>
                {find(profile) && (
                    <DoctorProfileSection
                        key={profile}
                        doctor={find(profile)!}
                        services={services
                            .filter((service) => find(profile)!.services.some((one) => one.id === service.id))
                            .map((service) => {
                                const own = find(profile)!.services.find((one) => one.id === service.id)!;

                                return { id: service.id, name: service.name, duration: own.duration ?? service.duration, price: service.salePrice != null ? Math.min(service.salePrice, own.price ?? service.salePrice) : (own.price ?? service.price), priceFrom: service.priceFrom, note: own.note };
                            })}
                    />
                )}
            </Sheet>
            <InviteSpecialistSheet open={inviting} list={doctorPermissionList} onClose={() => setInviting(false)} />
            <LoginSheet doctor={find(login)} list={doctorPermissionList} onClose={() => setLogin(null)} />
            <AddMeSheet open={addingMe} unlinked={doctors.filter((doctor) => doctor.login.status === 'none')} onClose={() => setAddingMe(false)} />
            <ReassignmentSheet scope={reassign} onClose={() => setReassign(null)} />
        </Page>
    );
}

/** "Mon–Fri 10:00–18:00", one part per set of days with the same hours. */
function useHoursSummary(hours: WeekRange[]): string {
    const names = WEEKDAYS[useLocale() === 'ka' ? 'ka' : 'en'];
    const short = (weekday: number) => names[weekday - 1].slice(0, 3);
    const groups: { from: number; to: number; text: string }[] = [];

    for (let weekday = 1; weekday <= 7; weekday++) {
        const text = hours
            .filter((row) => row.weekday === weekday)
            .map((row) => `${row.start}–${row.end}`)
            .join(', ');
        const last = groups[groups.length - 1];

        if (text === '') {
            continue;
        }

        if (last && last.to === weekday - 1 && last.text === text) {
            last.to = weekday;
        } else {
            groups.push({ from: weekday, to: weekday, text });
        }
    }

    return groups.map((group) => `${short(group.from)}${group.to > group.from ? `–${short(group.to)}` : ''} ${group.text}`).join(' · ');
}

/** The service's name, and the doctor's own price when it differs from the clinic's. */
function priceLabel(service: ClinicService, doctor: Doctor, t: (key: string) => string): string {
    const set = doctor.services.find((one) => one.id === service.id)?.price;
    // A sale holds for every doctor, so it beats a higher price of their own.
    const own = set != null && service.salePrice != null ? Math.min(set, service.salePrice) : set;

    return own != null ? `${service.name} (${own === 0 ? t('Free') : formatMoney(own)})` : service.name;
}

/** One doctor in the list: name, specialty and two numbers. Everything else is behind "See more". */
function DoctorCard({ doctor, onOpen, onReassign }: { doctor: Doctor; onOpen: () => void; onReassign: () => void }) {
    const t = useT();
    const status = !doctor.isActive ? <Badge tone="warning">{t('Deactivated')}</Badge> : doctor.isMe ? <Badge tone="accent">{t('You')}</Badge> : null;

    return (
        <article className={cn('flex w-full flex-col gap-3 rounded-xl bg-surface p-3.5 shadow-card transition-shadow duration-200 hover:shadow-raised', !doctor.isActive && 'opacity-70')}>
            <div className="flex items-center gap-3">
                <DoctorAvatar name={doctor.name} color={doctor.color} className={cn('size-10 text-footnote', !doctor.isActive && 'opacity-50')} />
                <div className="min-w-0 flex-1">
                    <h2 className="truncate text-callout font-semibold text-fg">{doctor.name}</h2>
                    <p className="truncate text-footnote text-fg-3">{doctor.specialty || t('No specialty written')}</p>
                </div>
                {status}
            </div>
            {doctor.needsSetup && <p className="text-footnote text-fg-3">{t('Setting up: add services and working hours')}</p>}
            <div className="flex items-center gap-2 text-footnote whitespace-nowrap text-fg-2">
                <span>{t(':count services', { count: doctor.services.length })}</span>
                <span aria-hidden="true" className="text-fg-3">·</span>
                <span>{t(':count visits', { count: doctor.upcoming })}</span>
            </div>
            {doctor.needsAttention > 0 && (
                <button type="button" onClick={onReassign} className="pressable flex min-h-9 items-center gap-2 rounded-lg bg-warning-soft px-3 py-1.5 text-left text-footnote font-semibold text-warning">
                    <TriangleAlert className="size-4 shrink-0" aria-hidden="true" />
                    <span className="min-w-0 flex-1">{doctor.needsAttention === 1 ? t('1 visit needs attention') : t(':count visits need attention', { count: doctor.needsAttention })}</span>
                    <ChevronRight className="size-4 shrink-0" aria-hidden="true" />
                </button>
            )}
            <button type="button" onClick={onOpen} className="pressable mt-auto flex h-9 items-center justify-center gap-1 rounded-lg bg-surface-2 text-footnote font-semibold text-fg hover:bg-surface-3">
                {t('See more')}
                <ChevronRight className="size-4" aria-hidden="true" />
            </button>
        </article>
    );
}

/** A person invited as a doctor who has not joined yet. */
function InvitedCard({ invite, canCancel, onCancel }: { invite: InvitedSpecialist; canCancel: boolean; onCancel: () => void }) {
    const t = useT();

    return (
        <article className="flex w-full flex-col gap-3 rounded-xl bg-surface p-3.5 opacity-80 shadow-card">
            <div className="flex items-center gap-3">
                <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-surface-2 text-fg-3">
                    <Mail className="size-4.5" aria-hidden="true" />
                </span>
                <div className="min-w-0 flex-1">
                    <h2 className="truncate text-callout font-semibold text-fg">{invite.contact}</h2>
                    <p className="truncate text-footnote text-fg-3">{t('Invited · waiting to join')}</p>
                </div>
            </div>
            <div className="mt-auto flex items-center justify-between gap-2 text-footnote text-fg-2">
                <span>{t('Expires :date', { date: invite.expiresOn })}</span>
                {canCancel && (
                    <Button size="sm" variant="danger-soft" onClick={onCancel}>
                        {t('Cancel')}
                    </Button>
                )}
            </div>
        </article>
    );
}

/** The full picture of one doctor and every action, in a window. */
function DoctorDetails({
    doctor,
    services,
    canChange,
    canManageDoctors,
    onEdit,
    onSchedule,
    onTimeOff,
    onProfile,
    onLogin,
    onActive,
    onDelete,
    onReassign,
}: {
    doctor: Doctor;
    services: ClinicService[];
    canChange: boolean;
    canManageDoctors: boolean;
    onEdit: () => void;
    onSchedule: () => void;
    onTimeOff: () => void;
    onProfile: () => void;
    onLogin: () => void;
    onActive: (active: boolean) => void;
    onDelete: () => void;
    onReassign: () => void;
}) {
    const t = useT();
    const hours = useHoursSummary(doctor.hours);
    const own = services.filter((service) => doctor.services.some((one) => one.id === service.id));
    const away = doctor.timeOff[0];

    return (
        <div className="flex flex-col gap-5">
            <div className="flex items-start gap-3">
                <DoctorAvatar name={doctor.name} color={doctor.color} className={cn('size-12 text-callout', !doctor.isActive && 'opacity-50')} />
                <div className="min-w-0 flex-1">
                    <p className="text-footnote text-fg-2">{[doctor.specialty, doctor.phone].filter(Boolean).join(' · ') || t('No specialty written')}</p>
                    <div className="mt-2 flex flex-wrap gap-1.5">
                        {!doctor.isActive && <Badge tone="warning">{t('Deactivated')}</Badge>}
                        {doctor.isMe && <Badge tone="accent">{t('You')}</Badge>}
                        {doctor.isActive && !doctor.acceptsBookings && <Badge>{t('No patient bookings')}</Badge>}
                        {doctor.login.status === 'linked' && !doctor.isMe && <Badge tone="success">{t('Has a login')}</Badge>}
                        {doctor.login.status === 'invited' && <Badge>{t('Invited')}</Badge>}
                        {doctor.dailyLimit !== null && <Badge>{t('Up to :count a day', { count: doctor.dailyLimit })}</Badge>}
                    </div>
                </div>
                {canChange && <button type="button" onClick={onEdit} aria-label={t('Edit :name', { name: doctor.name })} className="pressable flex size-10 shrink-0 items-center justify-center rounded-lg bg-surface-2 text-fg-2 hover:text-fg">
                    <Pencil className="size-4.5" />
                </button>}
            </div>

            <dl className="grid gap-x-6 gap-y-2 text-footnote sm:grid-cols-[8rem_minmax(0,1fr)]">
                <dt className="text-fg-3">{t('Services')}</dt>
                <dd className="text-fg max-sm:mb-1">
                    {own.length === 0 ? <span className="text-warning">{t('None chosen yet')}</span> : own.slice(0, 4).map((service) => priceLabel(service, doctor, t)).join(', ') + (own.length > 4 ? ` +${own.length - 4}` : '')}
                </dd>
                <dt className="text-fg-3">{t('Working hours')}</dt>
                <dd className="text-fg tabular-nums max-sm:mb-1">{hours || t('Same as the clinic’s hours')}</dd>
                <dt className="text-fg-3">{t('Coming visits')}</dt>
                <dd className="text-fg tabular-nums">
                    {doctor.upcoming}
                    {away && <span className="text-fg-2"> · {t('Away: :dates', { dates: away.label })}</span>}
                </dd>
            </dl>

            {doctor.needsAttention > 0 && (
                <Notice
                    action={
                        <Button size="sm" variant="secondary" className="self-start" onClick={onReassign}>
                            {t('Sort them out')}
                        </Button>
                    }
                >
                    {doctor.needsAttention === 1 ? t('1 visit needs attention') : t(':count visits need attention', { count: doctor.needsAttention })}
                </Notice>
            )}

            <div className="flex flex-wrap gap-2 border-t border-separator pt-4">
                {doctor.isActive ? (
                    <>
                        {canChange && (
                            <>
                                <Button size="sm" variant="secondary" onClick={onSchedule} icon={<CalendarClock className="size-4" />}>
                                    {t('Hours')}
                                </Button>
                                <Button size="sm" variant="secondary" onClick={onProfile}>
                                    {t('Profile')}
                                </Button>
                            </>
                        )}
                        <Button size="sm" variant="secondary" onClick={onTimeOff}>
                            {t('Time off')}
                        </Button>
                        {canManageDoctors && !doctor.isMe && (
                            <Button size="sm" variant="secondary" onClick={onLogin} icon={<KeyRound className="size-4" />}>
                                {doctor.login.status === 'none' ? t('Give login') : t('Login')}
                            </Button>
                        )}
                        {canChange && (
                            <Button size="sm" variant="ghost" className="ml-auto text-fg-2" onClick={() => onActive(false)}>
                                {t('Deactivate')}
                            </Button>
                        )}
                    </>
                ) : (
                    canChange && (
                        <Button size="sm" variant="secondary" onClick={() => onActive(true)}>
                            {t('Switch on again')}
                        </Button>
                    )
                )}
                {canManageDoctors && doctor.canDelete && <Button size="sm" variant="danger-soft" onClick={onDelete} aria-label={t('Delete :name', { name: doctor.name })} icon={<Trash2 className="size-4" />} />}
            </div>
        </div>
    );
}
