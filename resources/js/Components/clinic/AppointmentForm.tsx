import { router, usePage } from '@inertiajs/react';
import { Info, UserRound } from 'lucide-react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { chipClasses, FieldTitle, Notice } from '@/Components/clinic/shared';
import { send } from '@/Components/posts/request';
import { Button } from '@/Components/ui/Button';
import { infoDialog } from '@/Components/ui/Dialogs';
import { MenuSelect } from '@/Components/ui/MenuSelect';
import { Sheet } from '@/Components/ui/Sheet';
import { Spinner } from '@/Components/ui/Spinner';
import { TextArea } from '@/Components/ui/TextArea';
import { DatePicker } from '@/Components/ui/DatePicker';
import { TextField } from '@/Components/ui/TextField';
import { toMinutes, toTime, useJson, type Appointment, type BookableDoctor, type BookableService } from '@/lib/clinic';
import { useLocale, useT } from '@/lib/i18n';
import { formatMoney } from '@/lib/money';
import { phoneFieldProps } from '@/lib/phone';
import { useIsDoctor, useIsGeorgian } from '@/lib/shop';
import type { SharedProps } from '@/types/global';

/** What the booking form opens with: a new visit (maybe at a clicked place) or one to change. */
export type AppointmentDraft = { key: string; appointment?: Appointment; doctorId?: number; serviceId?: number; date: string; time?: string; chatId?: number; reservedRef?: string; patientName?: string; patientPhone?: string | null; customerId?: number; minutes?: number };

interface Props {
    draft: AppointmentDraft | null;
    services: BookableService[];
    doctors: BookableDoctor[];
    onClose: () => void;
}

export function AppointmentFormSheet({ draft, services, doctors: everyone, onClose }: Props) {
    const t = useT();
    const isDoctor = useIsDoctor();
    const myDoctorId = usePage<SharedProps>().props.shop?.doctorId ?? null;
    // A doctor's new visit is always in their own calendar; moving one they may give to any colleague.
    const doctors = isDoctor && !draft?.appointment ? everyone.filter((doctor) => doctor.id === myDoctorId) : everyone;

    return (
        <Sheet open={draft !== null} onOpenChange={(open) => !open && onClose()} title={draft?.appointment ? t('Change the visit') : t('New appointment')}>
            {draft !== null &&
                (doctors.length === 0 ? (
                    <div className="flex flex-col gap-4 pt-1">
                        <Notice>{t('Add a doctor first: visits are booked with a doctor.')}</Notice>
                        <Button variant="ghost" onClick={onClose}>
                            {t('Close')}
                        </Button>
                    </div>
                ) : (
                    <Form key={draft.key} draft={draft} services={services} doctors={doctors} onClose={onClose} />
                ))}
        </Sheet>
    );
}

const DURATIONS = [15, 30, 45, 60, 90];

/** How long a reserved time is kept (the server keeps it for the same ten minutes). */
const RESERVE_MINUTES = 10;

/** The server formats phones with the country code, which the Georgian field already shows in front. */
const localPhone = (phone: string | null, prefix?: string) => (prefix ? (phone ?? '').replace(/^\+995\s*/, '') : (phone ?? ''));

function Form({ draft, services, doctors, onClose }: Omit<Props, 'draft'> & { draft: AppointmentDraft }) {
    const t = useT();
    const locale = useLocale();
    const phoneField = phoneFieldProps(useIsGeorgian());
    const editing = draft.appointment;
    const isDoctor = useIsDoctor();

    const offering = (serviceId: number | null) => {
        const ids = services.find((one) => one.id === serviceId)?.doctors.map((one) => one.id) ?? [];
        const able = doctors.filter((doctor) => ids.includes(doctor.id));

        // A service nobody is set up for can still be booked with anyone (the server says if not).
        return able.length > 0 ? able : doctors;
    };
    const durationOf = (serviceId: number | null, doctorId: number) => {
        const service = services.find((one) => one.id === serviceId);

        return service ? (service.doctors.find((one) => one.id === doctorId)?.duration ?? service.duration) : 30;
    };

    const [data, setData] = useState(() => {
        const serviceId = editing ? editing.serviceId : (draft.serviceId ?? null);
        // Moving a visit from a reserved time: the reserved doctor, day, time and length win over the visit's own.
        const fromReservation = editing !== undefined && draft.reservedRef !== undefined;
        const doctorId = (fromReservation ? draft.doctorId : undefined) ?? editing?.doctorId ?? draft.doctorId ?? offering(serviceId)[0].id;

        return {
            serviceId,
            doctorId,
            date: (fromReservation ? draft.date : undefined) ?? editing?.date ?? draft.date,
            time: (fromReservation ? draft.time : undefined) ?? editing?.time ?? draft.time ?? '',
            duration: String(draft.minutes ?? editing?.durationMinutes ?? durationOf(serviceId, doctorId)),
            name: editing?.patientName ?? draft.patientName ?? '',
            phone: localPhone(editing?.patientPhone ?? draft.patientPhone ?? null, phoneField.prefix),
            note: editing?.note ?? '',
        };
    });
    const [customTime, setCustomTime] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    const change = (part: Partial<typeof data>) => {
        setData((current) => ({ ...current, ...part }));
        setErrors({});
    };

    const chooseService = (serviceId: number | null) => {
        const able = offering(serviceId);
        const doctorId = able.some((doctor) => doctor.id === data.doctorId) ? data.doctorId : able[0].id;
        change({ serviceId, doctorId, duration: String(durationOf(serviceId, doctorId)) });
    };

    const slots = useJson<{ slots: { time: string; touching: boolean }[] }>(
        data.serviceId !== null && data.date !== ''
            ? route('appointments.slots', { service_id: data.serviceId, date: data.date, doctor_id: data.doctorId, ...(editing ? { appointment_id: editing.id } : {}) })
            : null,
    );
    const free = slots.data?.slots.map((slot) => slot.time) ?? [];
    // A clicked or current time that is not among the offered ones is typed in the time field.
    const typing = customTime || (slots.data !== null && data.time !== '' && !free.includes(data.time));

    // While a time is picked it is held for this person, so it cannot be booked from under them by the website, the chat or a colleague.
    const holdRef = editing ? `edit:${editing.id}` : 'new';
    const handedOver = useRef(false);
    const [heldAgainst, setHeldAgainst] = useState<string | null>(null);
    const reloadSlots = useRef(slots.reload);
    reloadSlots.current = slots.reload;

    useEffect(() => {
        if (data.time === '' || data.date === '' || !/^\d{2}:\d{2}$/.test(data.time)) {
            setHeldAgainst(null);

            return;
        }

        let current = true;
        const place = () =>
            send('POST', route('appointments.holds.store'), {
                ref: holdRef,
                doctor_id: data.doctorId,
                date: data.date,
                time: data.time,
                service_id: data.serviceId,
                duration_minutes: data.duration === '' ? null : Number(data.duration),
                appointment_id: editing?.id ?? null,
            })
                .then(() => {
                    if (current) {
                        setHeldAgainst(null);
                    }

                    // Opened from a reservation: this form's own hold takes over from it.
                    if (draft.reservedRef && !handedOver.current) {
                        handedOver.current = true;
                        send('POST', route('appointments.holds.destroy'), { ref: draft.reservedRef }).catch(() => undefined);
                    }
                })
                .catch((error: Error) => {
                    if (current) {
                        setHeldAgainst(error.message || t('This time was just taken.'));
                        reloadSlots.current();
                    }
                });
        const wait = window.setTimeout(place, 350);
        // Renewed while the form stays open; also notices a time that went in the meantime.
        const beat = window.setInterval(place, 60_000);

        return () => {
            current = false;
            window.clearTimeout(wait);
            window.clearInterval(beat);
        };
    }, [data.doctorId, data.date, data.time, data.duration, data.serviceId, holdRef, editing?.id]);

    useEffect(
        () => () => {
            send('POST', route('appointments.holds.destroy'), { ref: holdRef }).catch(() => undefined);
        },
        [holdRef],
    );

    const [reserving, setReserving] = useState(false);
    const [reservation, setReservation] = useState<{ ref: string; endsAt: number } | null>(null);
    const [expired, setExpired] = useState(false);
    const [now, setNow] = useState(() => Date.now());
    const reservedRef = useRef<string | null>(null);
    reservedRef.current = reservation?.ref ?? null;
    const remaining = reservation ? Math.max(0, reservation.endsAt - now) : 0;

    // The countdown ticks once a second while a time is reserved; at zero the server has let go of it too.
    useEffect(() => {
        if (!reservation) {
            return;
        }

        setNow(Date.now());
        const tick = window.setInterval(() => setNow(Date.now()), 1000);

        return () => window.clearInterval(tick);
    }, [reservation]);

    useEffect(() => {
        if (reservation && remaining === 0) {
            setReservation(null);
            setExpired(true);
            reloadSlots.current();
        }
    }, [reservation, remaining]);

    /** Gives the reserved time back at once, so anyone can book it again. */
    const release = () => {
        const ref = reservedRef.current;

        if (ref === null) {
            return;
        }

        setReservation(null);
        send('POST', route('appointments.holds.destroy'), { ref })
            .catch(() => undefined)
            .then(() => reloadSlots.current());
    };

    // Another time, doctor or length is a different reservation: the old one is given back.
    const mounted = useRef(false);
    useEffect(() => {
        if (!mounted.current) {
            mounted.current = true;

            return;
        }

        release();
        setExpired(false);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data.doctorId, data.date, data.time, data.duration, data.serviceId]);

    /** Keeps the time for a patient for ten minutes, with the form still open and a countdown. */
    const reserve = () => {
        setReserving(true);
        setExpired(false);
        send<{ ref: string }>('POST', route('appointments.holds.reserve'), {
            doctor_id: data.doctorId,
            date: data.date,
            time: data.time,
            service_id: data.serviceId,
            duration_minutes: data.duration === '' ? null : Number(data.duration),
            appointment_id: editing?.id ?? null,
            label: data.name.trim() === '' ? null : data.name.trim(),
        })
            .then((result) => setReservation({ ref: result.ref, endsAt: Date.now() + RESERVE_MINUTES * 60_000 }))
            .catch((error: Error) => {
                setHeldAgainst(error.message || t('This time was just taken.'));
                reloadSlots.current();
            })
            .finally(() => setReserving(false));
    };

    const save = (force: boolean) => {
        const payload = {
            doctor_id: data.doctorId,
            service_id: data.serviceId,
            date: data.date,
            time: data.time,
            duration_minutes: data.duration === '' ? null : Number(data.duration),
            patient_name: data.name,
            patient_phone: data.phone,
            note: data.note,
            force,
        };
        const options = {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setSaving(true),
            onFinish: () => setSaving(false),
            onError: (next: Record<string, string>) => setErrors(next),
            onSuccess: () => {
                release();
                onClose();
            },
        };

        if (editing) {
            router.put(route('appointments.update', editing.id), payload, options);
        } else {
            // Opened from a patient's page: theirs only while the name and phone still are.
            const theirs = data.name === draft.patientName && data.phone === localPhone(draft.patientPhone ?? null, phoneField.prefix);

            router.post(route('appointments.store'), { ...payload, chat_conversation_id: draft.chatId ?? null, customer_id: theirs ? (draft.customerId ?? null) : null }, options);
        }
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        save(false);
    };

    const able = offering(data.serviceId);
    const service = services.find((one) => one.id === data.serviceId);
    const categories = [...new Set(services.map((one) => one.category))];

    return (
        <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
            {isDoctor && editing ? (
                <p className="px-1 text-headline text-fg">{data.name}</p>
            ) : (
                <PatientFields name={data.name} phone={data.phone} errors={errors} autoFocus={!editing} searchable={!editing} onChange={change} />
            )}

            {isDoctor && editing && (
                <Notice>
                    {data.doctorId !== editing.doctorId
                        ? t('Talk to your colleague first, and to the patient if they are fine with it. Saving gives the visit to the other doctor at once, and your colleague is told.')
                        : t('Talk to the patient before you change the time. If you move the visit to another day, make sure they know.')}
                </Notice>
            )}

            <MenuSelect
                label={t('Service')}
                value={data.serviceId === null ? '' : String(data.serviceId)}
                onChange={(value) => chooseService(value === '' ? null : Number(value))}
                groups={[
                    { options: [{ value: '', label: t('No service chosen') }] },
                    ...categories.map((category) => ({
                        label: category ?? undefined,
                        options: services
                            .filter((one) => one.category === category)
                            .map((one) => ({ value: String(one.id), label: one.price === null ? one.name : `${one.name} · ${one.price === 0 ? t('Free') : formatMoney(one.price, locale)}` })),
                    })),
                ]}
            />

            <div className="flex flex-col gap-1.5">
                <MenuSelect<string>
                    label={t('Doctor')}
                    searchPlaceholder={t('Search doctors')}
                    maxRows={5}
                    value={String(data.doctorId)}
                    onChange={(id) => change({ doctorId: Number(id), duration: String(durationOf(data.serviceId, Number(id))) })}
                    groups={[{ options: able.map((doctor) => ({ value: String(doctor.id), label: doctor.name, icon: UserRound })) }]}
                />
                {errors.doctor_id && (
                    <p role="alert" className="px-1 text-footnote text-danger">
                        {errors.doctor_id}
                    </p>
                )}
            </div>

            <DatePicker label={t('Date')} value={data.date} onChange={(date) => change({ date })} error={errors.date} />

            <div className="flex flex-col gap-1.5">
                <FieldTitle>{data.serviceId === null ? t('Time') : t('Free times')}</FieldTitle>
                {data.serviceId !== null &&
                    (slots.loading ? (
                        <p className="flex h-10 items-center gap-2 px-1 text-footnote text-fg-3">
                            <Spinner className="size-4" /> {t('Looking for free times…')}
                        </p>
                    ) : slots.failed ? (
                        <p className="px-1 text-footnote text-danger">{t('Free times could not be loaded. Type the time instead.')}</p>
                    ) : (
                        <>
                            {free.length === 0 && <p className="px-1 text-footnote text-fg-2">{t('No free times with this doctor on this day.')}</p>}
                            <div className="scroll-area flex max-h-40 flex-wrap gap-2 overflow-y-auto">
                                {free.map((time) => (
                                    <button
                                        key={time}
                                        type="button"
                                        aria-pressed={data.time === time && !customTime}
                                        onClick={() => {
                                            setCustomTime(false);
                                            change({ time });
                                        }}
                                        className={chipClasses(data.time === time && !customTime)}
                                    >
                                        {time}
                                    </button>
                                ))}
                                <button type="button" aria-pressed={typing} onClick={() => setCustomTime(true)} className={chipClasses(typing)}>
                                    {t('Other time')}
                                </button>
                            </div>
                        </>
                    ))}
                {(data.serviceId === null || typing || slots.failed) && <TextField label={t('Time')} hideLabel type="time" value={data.time} onChange={(event) => change({ time: event.target.value })} />}
                {errors.time && (
                    <p role="alert" className="px-1 text-footnote text-danger">
                        {errors.time}
                    </p>
                )}
            </div>

            <div className="flex flex-col gap-1.5">
                <FieldTitle>{t('Duration, minutes')}</FieldTitle>
                <div className="flex flex-wrap items-center gap-2">
                    {/* The chosen service's own length is always one of the chips, so it shows as picked. */}
                    {[...new Set([...DURATIONS, ...(service ? [durationOf(data.serviceId, data.doctorId)] : [])])].sort((a, b) => a - b).map((minutes) => (
                        <button key={minutes} type="button" aria-pressed={data.duration === String(minutes)} onClick={() => change({ duration: String(minutes) })} className={chipClasses(data.duration === String(minutes))}>
                            {minutes}
                        </button>
                    ))}
                    <TextField
                        label={t('Duration, minutes')}
                        hideLabel
                        compact
                        inputMode="numeric"
                        className="w-20"
                        value={data.duration}
                        onChange={(event) => change({ duration: event.target.value.replace(/\D/g, '') })}
                    />
                </div>
                <p className="px-1 text-footnote text-fg-3">
                    {[
                        data.time !== '' && Number(data.duration) > 0 ? t('Ends at :time', { time: toTime((toMinutes(data.time) + Number(data.duration)) % 1440) }) : null,
                        service?.price != null ? (service.price === 0 ? t('Free') : formatMoney(service.price, locale)) : null,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </p>
                {errors.duration_minutes && (
                    <p role="alert" className="px-1 text-footnote text-danger">
                        {errors.duration_minutes}
                    </p>
                )}
            </div>

            {/* Moving a visit leaves its note alone (it is written in the visit's own window). */}
            {!editing && <TextArea label={t('Note (optional)')} value={data.note} onChange={(event) => change({ note: event.target.value })} error={errors.note} maxLength={1000} rows={2} />}

            {heldAgainst !== null && !errors.starts_at && <Notice tone="warning">{heldAgainst}</Notice>}

            {errors.starts_at && (
                <Notice
                    tone={errors.force ? 'warning' : 'danger'}
                    action={
                        errors.force && (
                            <Button size="sm" variant="secondary" className="self-start" onClick={() => save(true)} loading={saving}>
                                {t('Book anyway')}
                            </Button>
                        )
                    }
                >
                    {errors.starts_at}
                </Notice>
            )}

            {data.time !== '' && data.date !== '' &&
                (reservation ? (
                    <ReservationTimer remaining={remaining} total={RESERVE_MINUTES * 60_000} onRelease={release} />
                ) : (
                    <div className="flex flex-col gap-2">
                        {expired && <Notice>{t('The reservation ended and the time is free again.')}</Notice>}
                        <div className="flex items-center gap-2">
                            <Button type="button" variant="secondary" className="min-w-0 flex-1" loading={reserving} onClick={reserve}>
                                {t('Reserve for :minutes minutes', { minutes: RESERVE_MINUTES })}
                            </Button>
                            <InfoButton
                                title={t('Reserve for :minutes minutes', { minutes: RESERVE_MINUTES })}
                                message={t('This is not a booking. It only keeps this time free for a few minutes, so nobody else takes it while you ask the patient. It lapses by itself, and you can book it or release it from the calendar.')}
                            />
                        </div>
                    </div>
                ))}

            <Button type="submit" size="lg" fullWidth loading={saving} disabled={data.name.trim() === '' || data.time === '' || data.date === ''}>
                {editing ? t('Save') : t('Book the visit')}
            </Button>
        </form>
    );
}

type Patient = { id: number; name: string; phone: string | null; noShows: number };

/** Name and phone; typing either looks for someone the clinic already knows. */
function PatientFields({
    name,
    phone,
    errors,
    autoFocus,
    searchable,
    onChange,
}: {
    name: string;
    phone: string;
    errors: Record<string, string>;
    autoFocus: boolean;
    searchable: boolean;
    onChange: (part: { name?: string; phone?: string }) => void;
}) {
    const t = useT();
    const phoneField = phoneFieldProps(useIsGeorgian());
    const [term, setTerm] = useState('');
    const [picked, setPicked] = useState<Patient | null>(null);
    const [query, setQuery] = useState('');

    // Waits for a pause in typing before asking.
    useEffect(() => {
        const timer = window.setTimeout(() => setQuery(term.trim()), 300);

        return () => window.clearTimeout(timer);
    }, [term]);

    const found = useJson<{ patients: Patient[] }>(searchable && picked === null && query.length >= 2 ? route('appointments.patients', { q: query }) : null);
    const patients = found.data?.patients ?? [];

    return (
        <div className="flex flex-col gap-3">
            <TextField
                label={t('Patient name')}
                value={name}
                onChange={(event) => {
                    setPicked(null);
                    setTerm(event.target.value);
                    onChange({ name: event.target.value });
                }}
                error={errors.patient_name}
                autoFocus={autoFocus}
                autoComplete="off"
                maxLength={120}
            />
            {patients.length > 0 && (
                <ul aria-label={t('Known patients')} className="enter-fade -mt-1 divide-y divide-separator overflow-hidden rounded-xl shadow-[inset_0_0_0_1px_var(--line)]">
                    {patients.map((patient) => (
                        <li key={patient.id}>
                            <button
                                type="button"
                                onClick={() => {
                                    setPicked(patient);
                                    onChange({ name: patient.name, phone: localPhone(patient.phone, phoneField.prefix) });
                                }}
                                className="flex min-h-11 w-full flex-wrap items-center justify-between gap-x-3 px-4 py-2 text-left text-callout hover:bg-surface-2"
                            >
                                <span className="font-semibold text-fg">{patient.name}</span>
                                <span className="text-footnote text-fg-3 tabular-nums">{patient.phone}</span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {picked !== null && picked.noShows > 0 && <Notice>{t('Did not come :count times before.', { count: picked.noShows })}</Notice>}
            <TextField
                label={t('Phone (optional)')}
                type="tel"
                inputMode="tel"
                autoComplete="off"
                {...phoneField}
                value={phone}
                onChange={(event) => {
                    setPicked(null);
                    setTerm(event.target.value);
                    onChange({ phone: event.target.value });
                }}
                error={errors.patient_phone}
            />
        </div>
    );
}

/** The reserved time counting down, with a way to give it back before it runs out. */
function ReservationTimer({ remaining, total, onRelease }: { remaining: number; total: number; onRelease: () => void }) {
    const t = useT();
    const seconds = Math.ceil(remaining / 1000);
    const clock = `${String(Math.floor(seconds / 60)).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`;
    const low = seconds <= 60;

    return (
        <div role="timer" aria-label={t('Time reserved')} className="flex flex-col gap-3 rounded-2xl bg-accent-soft p-4">
            <div className="flex items-center justify-between gap-3">
                <div className="flex flex-col">
                    <span className="flex items-center gap-1 text-footnote font-semibold text-accent">
                        {t('Time reserved')}
                        <InfoButton title={t('Time reserved')} message={t('Nobody else can book this time until the timer ends. Book the visit here, or release the time if the patient says no.')} />
                    </span>
                    <span className={`text-large-title font-semibold tabular-nums ${low ? 'text-danger' : 'text-fg'}`}>{clock}</span>
                </div>
                <Button type="button" size="sm" variant="danger-soft" onClick={onRelease}>
                    {t('Release the time')}
                </Button>
            </div>
            <div className="h-1.5 overflow-hidden rounded-full bg-surface-3" aria-hidden="true">
                <div className={`h-full rounded-full transition-[width] duration-1000 ease-linear ${low ? 'bg-danger' : 'bg-accent'}`} style={{ width: `${Math.min(100, (remaining / total) * 100)}%` }} />
            </div>
        </div>
    );
}

/** A small (i) that explains something in a popup, so the form itself stays free of paragraphs. */
function InfoButton({ title, message }: { title: string; message: string }) {
    const t = useT();

    return (
        <button
            type="button"
            onClick={() => void infoDialog({ title, message })}
            aria-label={t('Information')}
            className="pressable flex size-8 shrink-0 items-center justify-center rounded-full text-fg-3 hover:bg-fg/6 hover:text-fg"
        >
            <Info className="size-4.5" aria-hidden="true" />
        </button>
    );
}
