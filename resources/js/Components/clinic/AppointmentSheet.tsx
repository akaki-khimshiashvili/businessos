import { router } from '@inertiajs/react';
import { Bot, CalendarClock, MessageSquare, Phone, Shuffle } from 'lucide-react';
import { useState } from 'react';
import { DoctorDot, Notice, PatientContact, StatusBadge } from '@/Components/clinic/shared';
import { Button, LinkButton, buttonClasses } from '@/Components/ui/Button';
import { Sheet } from '@/Components/ui/Sheet';
import { Spinner } from '@/Components/ui/Spinner';
import { TextArea } from '@/Components/ui/TextArea';
import { TextField } from '@/Components/ui/TextField';
import { longDate, STATUS, useJson, type Appointment, type AppointmentDetail, type BookableDoctor, type Status } from '@/lib/clinic';
import { useLocale, useT } from '@/lib/i18n';
import { formatMoney } from '@/lib/money';

/** What the status buttons say: the action, not the state it leads to. */
function actionLabel(status: Status, from: Status): string {
    if (status === 'confirmed') {
        return from === 'pending' ? 'Confirm' : from === 'cancelled' ? 'Restore the visit' : 'Back to confirmed';
    }

    return { arrived: 'Patient arrived', completed: 'Visit done', no_show: 'Did not come', pending: 'Waiting for confirmation', cancelled: 'Cancel the visit' }[status];
}

interface Props {
    id: number | null;
    /** What the calendar already knows, shown while the rest loads. */
    known?: Appointment;
    doctors: BookableDoctor[];
    onClose: () => void;
    onEdit: (appointment: Appointment) => void;
    onReassign: (appointmentId: number) => void;
}

export function AppointmentSheet({ id, known, doctors, onClose, onEdit, onReassign }: Props) {
    const t = useT();
    const detail = useJson<AppointmentDetail>(id === null ? null : route('appointments.show', id));
    const shown: Appointment | undefined = detail.data ?? known;

    return (
        <Sheet open={id !== null} onOpenChange={(open) => !open && onClose()} title={shown?.patientName ?? t('Appointment')}>
            {id !== null && (
                <div className="flex flex-col gap-5">
                    {shown && <Summary appointment={shown} doctor={doctors.find((one) => one.id === shown.doctorId)} doctorName={detail.data?.doctorName} />}
                    {detail.data ? (
                        <Detail key={id} appointment={detail.data} reload={detail.reload} onEdit={onEdit} onReassign={onReassign} />
                    ) : detail.failed ? (
                        <Notice
                            tone="danger"
                            action={
                                <Button size="sm" variant="secondary" className="self-start" onClick={detail.reload}>
                                    {t('Try again')}
                                </Button>
                            }
                        >
                            {t('This appointment could not be loaded.')}
                        </Notice>
                    ) : (
                        <div className="flex justify-center py-8 text-fg-3">
                            <Spinner />
                        </div>
                    )}
                </div>
            )}
        </Sheet>
    );
}

function Summary({ appointment, doctor, doctorName }: { appointment: Appointment; doctor?: BookableDoctor; doctorName?: string }) {
    const t = useT();
    const locale = useLocale();

    return (
        <div className="flex flex-col gap-1.5 rounded-xl bg-surface-2 px-4 py-3.5">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-headline text-fg tabular-nums">
                    {appointment.time}–{appointment.endTime}
                </p>
                <StatusBadge status={appointment.status} />
            </div>
            <p className="text-callout text-fg-2">{longDate(appointment.date, locale)}</p>
            <p className="flex items-start gap-2 text-callout text-fg">
                {doctor && <DoctorDot color={doctor.color} className="mt-1.5" />}
                <span className="min-w-0">{[doctorName ?? doctor?.name, appointment.serviceName, appointment.price === null ? null : formatMoney(appointment.price, locale)].filter(Boolean).join(' · ')}</span>
            </p>
            {appointment.originalDoctorName && <p className="text-footnote text-fg-3">{t('Moved from :doctor', { doctor: appointment.originalDoctorName })}</p>}
            {appointment.source !== 'staff' && (
                <p className="flex items-center gap-1.5 text-footnote text-fg-3">
                    <Bot className="size-3.5" aria-hidden="true" />
                    {appointment.source === 'assistant' ? t('Booked by the AI assistant') : t('Booked online')}
                </p>
            )}
            {appointment.cancelReason && <p className="text-footnote text-fg-2">{t('Cancelled: :reason', { reason: appointment.cancelReason })}</p>}
        </div>
    );
}

function Detail({ appointment, reload, onEdit, onReassign }: { appointment: AppointmentDetail; reload: () => void; onEdit: Props['onEdit']; onReassign: Props['onReassign'] }) {
    const t = useT();
    const [note, setNote] = useState(appointment.note ?? '');
    const [busy, setBusy] = useState<string | null>(null);
    const [refused, setRefused] = useState<{ status: Status; errors: Record<string, string> } | null>(null);
    const [cancelling, setCancelling] = useState(false);
    const [reason, setReason] = useState('');

    const options = (key: string) => ({
        preserveScroll: true,
        preserveState: true,
        onStart: () => setBusy(key),
        onFinish: () => setBusy(null),
        onSuccess: () => {
            setRefused(null);
            setCancelling(false);
            reload();
        },
    });

    const setStatus = (status: Status, force = false) => {
        router.patch(route('appointments.status', appointment.id), { status, force }, { ...options(status), onError: (errors) => setRefused({ status, errors }) });
    };

    const statuses = appointment.allowedStatuses.filter((status) => status !== 'cancelled');
    const cancellable = appointment.canCancel && appointment.allowedStatuses.includes('cancelled');
    const movable = appointment.canMove && ['pending', 'confirmed', 'arrived'].includes(appointment.status);

    return (
        <>
            {appointment.attentionLabel && (
                <Notice
                    action={
                        appointment.canEdit && (
                            <Button size="sm" variant="secondary" className="self-start" onClick={() => onReassign(appointment.id)} icon={<Shuffle className="size-4" />}>
                                {t('Find another doctor or time')}
                            </Button>
                        )
                    }
                >
                    {appointment.attentionLabel}
                </Notice>
            )}

            {statuses.length > 0 && (
                <div className="flex flex-wrap gap-2">
                    {statuses.map((status) => (
                        <Button
                            key={status}
                            size="sm"
                            variant={status === 'arrived' || (status === 'confirmed' && appointment.status === 'pending') ? 'primary' : status === 'completed' ? 'success-soft' : 'secondary'}
                            loading={busy === status}
                            onClick={() => setStatus(status)}
                        >
                            {t(actionLabel(status, appointment.status))}
                        </Button>
                    ))}
                </div>
            )}
            {refused && (
                <Notice
                    tone={refused.errors.force ? 'warning' : 'danger'}
                    action={
                        refused.errors.force && (
                            <Button size="sm" variant="secondary" className="self-start" onClick={() => setStatus(refused.status, true)}>
                                {t('Do it anyway')}
                            </Button>
                        )
                    }
                >
                    {refused.errors.status}
                </Notice>
            )}

            <section className="flex flex-col gap-2">
                <p className="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <span className="text-callout text-fg tabular-nums">{appointment.patientPhone ?? t('No phone number')}</span>
                    {appointment.noShows > 0 && <span className="text-footnote font-semibold text-danger">{t('Did not come :count times before.', { count: appointment.noShows })}</span>}
                </p>
                <div className="flex flex-wrap gap-2">
                    {appointment.message ? (
                        <PatientContact appointmentId={appointment.id} message={appointment.message} />
                    ) : (
                        appointment.patientPhone && (
                            <a href={`tel:${appointment.patientPhone.replace(/\s/g, '')}`} className={buttonClasses('secondary', 'sm')}>
                                <Phone className="size-4" aria-hidden="true" />
                                {t('Call')}
                            </a>
                        )
                    )}
                    {appointment.chatUrl && (
                        <LinkButton href={appointment.chatUrl} size="sm" variant="secondary" icon={<MessageSquare className="size-4" />}>
                            {t('Open chat')}
                        </LinkButton>
                    )}
                </div>
            </section>

            <div className="flex flex-col gap-2">
                <TextArea label={t('Visit note')} value={note} onChange={(event) => setNote(event.target.value)} maxLength={1000} rows={2} />
                {note !== (appointment.note ?? '') && (
                    <Button size="sm" className="self-start" loading={busy === 'note'} onClick={() => router.patch(route('appointments.note', appointment.id), { note }, options('note'))}>
                        {t('Save note')}
                    </Button>
                )}
            </div>

            {appointment.history.length > 0 && (
                <section className="flex flex-col gap-2">
                    <h3 className="px-1 text-footnote font-semibold text-fg-2">{t('Earlier and coming visits')}</h3>
                    <ul className="divide-y divide-separator rounded-xl shadow-[inset_0_0_0_1px_var(--line)]">
                        {appointment.history.map((visit) => (
                            <li key={visit.id} className="flex flex-col gap-0.5 px-4 py-2.5">
                                <span className="flex flex-wrap items-center justify-between gap-2">
                                    <span className="text-footnote font-semibold text-fg tabular-nums">{visit.label}</span>
                                    <span className="text-caption text-fg-3">{t(STATUS[visit.status].label)}</span>
                                </span>
                                <span className="text-footnote text-fg-2">{[visit.serviceName, visit.doctorName].filter(Boolean).join(' · ')}</span>
                                {visit.note && <span className="text-footnote text-fg-3">{visit.note}</span>}
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            {cancelling ? (
                <div className="flex flex-col gap-2.5">
                    <TextField label={t('Why is it cancelled? (optional)')} value={reason} onChange={(event) => setReason(event.target.value)} maxLength={300} autoFocus />
                    <div className="flex gap-2">
                        <Button variant="danger" className="flex-1" loading={busy === 'cancel'} onClick={() => router.post(route('appointments.cancel', appointment.id), { reason }, options('cancel'))}>
                            {t('Cancel the visit')}
                        </Button>
                        <Button variant="secondary" onClick={() => setCancelling(false)}>
                            {t('Keep it')}
                        </Button>
                    </div>
                </div>
            ) : (
                (movable || cancellable) && (
                    <div className="flex flex-wrap gap-2">
                        {movable && (
                            <Button variant="secondary" className="flex-1" onClick={() => onEdit(appointment)} icon={<CalendarClock className="size-4.5" />}>
                                {t('Move or change')}
                            </Button>
                        )}
                        {cancellable && (
                            <Button variant="danger-soft" className="flex-1" onClick={() => setCancelling(true)}>
                                {t('Cancel the visit')}
                            </Button>
                        )}
                    </div>
                )
            )}
        </>
    );
}
