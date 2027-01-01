import { router } from '@inertiajs/react';
import { Bot, CalendarClock, Check, Copy, MessageSquare, Phone, Shuffle, UserRound } from 'lucide-react';
import { useState } from 'react';
import { Notice, PatientContact, StatusBadge } from '@/Components/clinic/shared';
import { Button, LinkButton, buttonClasses } from '@/Components/ui/Button';
import { copyDialog } from '@/Components/ui/Dialogs';
import { Sheet } from '@/Components/ui/Sheet';
import { Spinner } from '@/Components/ui/Spinner';
import { TextArea } from '@/Components/ui/TextArea';
import { TextField } from '@/Components/ui/TextField';
import { fullDate, longDate, useJson, type Appointment, type AppointmentDetail, type BookableDoctor, type Status } from '@/lib/clinic';
import { useLocale, useT } from '@/lib/i18n';
import { useMoneyAdornment, useServiceIcon } from '@/lib/shop';
import { formatMoney, parseMoney } from '@/lib/money';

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
                <div className="flex flex-col gap-4">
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
    const ServiceIcon = useServiceIcon();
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
            {(doctorName ?? doctor?.name) && (
                <p className="flex items-start gap-2 text-callout text-fg">
                    <UserRound className="mt-0.5 size-4 shrink-0 text-fg-3" aria-hidden="true" />
                    <span className="min-w-0">{doctorName ?? doctor?.name}</span>
                </p>
            )}
            {(appointment.serviceName || appointment.price !== null) && (
                <p className="flex items-start gap-2 text-callout text-fg">
                    <ServiceIcon className="mt-0.5 size-4 shrink-0 text-fg-3" aria-hidden="true" />
                    <span className="min-w-0">{[appointment.serviceName, appointment.price === null ? null : appointment.price === 0 ? t('Free') : formatMoney(appointment.price, locale).replace(/\s/g, '\u00A0')].filter(Boolean).join(' · ')}</span>
                </p>
            )}
            {appointment.originalDoctorName && (
                <p className="flex items-start gap-2 text-footnote text-fg-3">
                    <UserRound className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                    <span className="min-w-0">{t('Moved from :doctor', { doctor: appointment.originalDoctorName })}</span>
                </p>
            )}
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
    const smsStates = { sent: t('sent'), delivered: t('delivered'), failed: t('failed'), off: t('not sent (text messages are off)'), number: t('not sent (not a mobile number)'), limit: t('not sent (monthly limit reached)') };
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

    // "Arrived" is an optional waiting-room step: not offered before the visit, only kept as the way back from a finished one.
    const statuses = appointment.allowedStatuses.filter((status) => status !== 'cancelled' && !(status === 'arrived' && ['pending', 'confirmed', 'no_show'].includes(appointment.status)));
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
                <div className="grid grid-cols-2 gap-2">
                    {statuses.map((status, index) => (
                        <Button
                            key={status}
                            size="sm"
                            fullWidth
                            // An odd count would leave one button alone on the last row: the main action takes the first row whole.
                            className={statuses.length % 2 === 1 && index === 0 ? 'col-span-2' : undefined}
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

            <section className="mt-2 flex flex-col gap-2.5">
                <p className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 px-1">
                    <span className="inline-flex items-center gap-1">
                        <span className="text-callout font-semibold text-fg tabular-nums">{appointment.patientPhone ?? t('No phone number')}</span>
                        {appointment.patientPhone && <CopyNumber number={appointment.patientPhone} />}
                    </span>
                    {appointment.noShows > 0 && <span className="text-footnote font-semibold text-danger">{t('Did not come :count times before.', { count: appointment.noShows })}</span>}
                </p>
                {appointment.sms && (
                    <p className={`px-1 text-footnote ${appointment.sms.state === 'failed' ? 'font-semibold text-danger' : 'text-fg-3'}`}>
                        {t('Text message')}: {smsStates[appointment.sms.state]}
                    </p>
                )}
                <div className="flex flex-col gap-2">
                    {appointment.message ? (
                        <PatientContact appointmentId={appointment.id} message={appointment.message} stretch />
                    ) : (
                        appointment.patientPhone && (
                            <a href={`tel:${appointment.patientPhone.replace(/\s/g, '')}`} className={buttonClasses('secondary', 'sm', true)}>
                                <Phone className="size-4" aria-hidden="true" />
                                {t('Call')}
                            </a>
                        )
                    )}
                    {appointment.patientUrl && (
                        <LinkButton href={appointment.patientUrl} size="sm" variant="secondary" fullWidth icon={<UserRound className="size-4" />}>
                            {t('Patient page')}
                        </LinkButton>
                    )}
                    {appointment.chatUrl && (
                        <LinkButton href={appointment.chatUrl} size="sm" variant="secondary" fullWidth icon={<MessageSquare className="size-4" />}>
                            {t('Open chat')}
                        </LinkButton>
                    )}
                </div>
            </section>

            {appointment.services && <PastServices services={appointment.services} />}

            {/* What the visit cost in the end: the finances count this price once the visit is done. */}
            {appointment.canEdit && appointment.status !== 'cancelled' && <PriceField appointment={appointment} busy={busy === 'price'} save={(price, onError) => router.patch(route('appointments.price', appointment.id), { price }, { ...options('price'), onError })} />}

            <div className="flex flex-col gap-2">
                <TextArea label={t('Visit note')} value={note} onChange={(event) => setNote(event.target.value)} maxLength={1000} rows={2} />
                {note !== (appointment.note ?? '') && (
                    <Button size="sm" className="self-start" loading={busy === 'note'} onClick={() => router.patch(route('appointments.note', appointment.id), { note }, options('note'))}>
                        {t('Save note')}
                    </Button>
                )}
            </div>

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
                    <div className="mt-2 flex flex-col gap-2 border-t border-separator pt-5">
                        {movable && (
                            <Button variant="secondary" fullWidth onClick={() => onEdit(appointment)} icon={<CalendarClock className="size-4.5" />}>
                                {t('Move or change')}
                            </Button>
                        )}
                        {cancellable && (
                            <Button variant="danger-soft" fullWidth onClick={() => setCancelling(true)}>
                                {t('Cancel the visit')}
                            </Button>
                        )}
                    </div>
                )
            )}
        </>
    );
}

/** What the patient had done here before, so whoever sees them now knows: the service, the day and the doctor, nothing else. */
function PastServices({ services }: { services: NonNullable<AppointmentDetail['services']> }) {
    const t = useT();
    const locale = useLocale();
    const [all, setAll] = useState(false);
    const shown = all ? services.list : services.list.slice(0, 5);

    return (
        <section aria-labelledby="past-services" className="mt-2 flex flex-col gap-2">
            <h3 id="past-services" className="px-1 text-footnote font-medium text-fg-3">
                {t('Done here before')}
            </h3>
            {services.list.length === 0 ? (
                <p className="px-1 text-callout text-fg-2">{t('Nothing yet.')}</p>
            ) : (
                <ul className="divide-y divide-separator overflow-hidden rounded-xl bg-surface-2">
                    {shown.map((service, index) => (
                        <li key={index} className="px-4 py-2.5">
                            <p className="text-callout font-semibold text-fg">{service.serviceName ?? t('Visit')}</p>
                            <p className="text-footnote text-fg-2 tabular-nums">{[fullDate(service.date, locale), service.doctorName].filter(Boolean).join(' · ')}</p>
                        </li>
                    ))}
                </ul>
            )}
            {services.list.length > shown.length && (
                <Button size="sm" variant="secondary" className="self-start" onClick={() => setAll(true)}>
                    {t('Show all :count', { count: services.list.length })}
                </Button>
            )}
            {services.others > 0 && <p className="px-1 text-footnote text-pretty text-fg-3">{t('This phone number also booked for other people. What they had done is not shown here.')}</p>}
        </section>
    );
}

/** The visit's price, with a save button once it is changed. */
function PriceField({ appointment, busy, save }: { appointment: AppointmentDetail; busy: boolean; save: (price: string, onError: (errors: Record<string, string>) => void) => void }) {
    const t = useT();
    const adornment = useMoneyAdornment();
    const saved = appointment.price === null ? '' : String(appointment.price / 100);
    const [price, setPrice] = useState(saved);
    const [error, setError] = useState<string>();
    const changed = price.trim() === '' ? appointment.price !== null : parseMoney(price) !== appointment.price;

    return (
        <div className="flex flex-col gap-2">
            <TextField
                label={t('Price of the visit')}
                inputMode="decimal"
                value={price}
                onChange={(event) => {
                    setPrice(event.target.value);
                    setError(undefined);
                }}
                error={error}
                placeholder="0"
                {...adornment}
            />
            {changed && (
                <Button size="sm" className="self-start" loading={busy} onClick={() => save(price, (errors) => setError(errors.price))}>
                    {t('Save price')}
                </Button>
            )}
        </div>
    );
}

/** A small button beside the phone number that copies it. */
function CopyNumber({ number }: { number: string }) {
    const t = useT();
    const [copied, setCopied] = useState(false);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(number);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1800);
        } catch {
            void copyDialog({ title: t('Copy'), text: number });
        }
    };

    return (
        <button
            type="button"
            onClick={copy}
            aria-label={copied ? t('Copied') : t('Copy')}
            className="pressable flex size-8 shrink-0 items-center justify-center rounded-lg text-fg-3 hover:bg-fg/6 hover:text-fg"
        >
            {copied ? <Check className="size-4 text-success" aria-hidden="true" /> : <Copy className="size-4" aria-hidden="true" />}
        </button>
    );
}
