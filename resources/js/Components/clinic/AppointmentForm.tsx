import { router } from '@inertiajs/react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { chipClasses, DoctorDot, FieldTitle, Notice } from '@/Components/clinic/shared';
import { send } from '@/Components/posts/request';
import { Button } from '@/Components/ui/Button';
import { MenuSelect } from '@/Components/ui/MenuSelect';
import { Sheet } from '@/Components/ui/Sheet';
import { Spinner } from '@/Components/ui/Spinner';
import { TextArea } from '@/Components/ui/TextArea';
import { TextField } from '@/Components/ui/TextField';
import { longDate, toMinutes, toTime, useJson, type Appointment, type BookableDoctor, type BookableService } from '@/lib/clinic';
import { useLocale, useT } from '@/lib/i18n';
import { formatMoney } from '@/lib/money';
import { phoneFieldProps } from '@/lib/phone';
import { useIsGeorgian } from '@/lib/shop';

/** What the booking form opens with: a new visit (maybe at a clicked place) or one to change. */
export type AppointmentDraft = { key: string; appointment?: Appointment; doctorId?: number; serviceId?: number; date: string; time?: string; chatId?: number; reservedRef?: string; patientName?: string };

interface Props {
    draft: AppointmentDraft | null;
    services: BookableService[];
    doctors: BookableDoctor[];
    onClose: () => void;
}

export function AppointmentFormSheet({ draft, services, doctors, onClose }: Props) {
    const t = useT();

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

/** The server formats phones with the country code, which the Georgian field already shows in front. */
const localPhone = (phone: string | null, prefix?: string) => (prefix ? (phone ?? '').replace(/^\+995\s*/, '') : (phone ?? ''));

function Form({ draft, services, doctors, onClose }: Omit<Props, 'draft'> & { draft: AppointmentDraft }) {
    const t = useT();
    const locale = useLocale();
    const phoneField = phoneFieldProps(useIsGeorgian());
    const editing = draft.appointment;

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
        const doctorId = editing?.doctorId ?? draft.doctorId ?? offering(serviceId)[0].id;

        return {
            serviceId,
            doctorId,
            date: editing?.date ?? draft.date,
            time: editing?.time ?? draft.time ?? '',
            duration: String(editing?.durationMinutes ?? durationOf(serviceId, doctorId)),
            name: editing?.patientName ?? draft.patientName ?? '',
            phone: localPhone(editing?.patientPhone ?? null, phoneField.prefix),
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

    /** Keeps the time for a patient for a few minutes with the form closed. */
    const reserve = () => {
        setReserving(true);
        send('POST', route('appointments.holds.reserve'), {
            doctor_id: data.doctorId,
            date: data.date,
            time: data.time,
            service_id: data.serviceId,
            duration_minutes: data.duration === '' ? null : Number(data.duration),
            appointment_id: editing?.id ?? null,
            label: data.name.trim() === '' ? null : data.name.trim(),
        })
            .then(onClose)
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
            onSuccess: onClose,
        };

        if (editing) {
            router.put(route('appointments.update', editing.id), payload, options);
        } else {
            router.post(route('appointments.store'), { ...payload, chat_conversation_id: draft.chatId ?? null }, options);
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
            <PatientFields name={data.name} phone={data.phone} errors={errors} autoFocus={!editing} searchable={!editing} onChange={change} />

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
                            .map((one) => ({ value: String(one.id), label: one.price === null ? one.name : `${one.name} · ${formatMoney(one.price, locale)}` })),
                    })),
                ]}
            />

            <div className="flex flex-col gap-1.5">
                <FieldTitle>{t('Doctor')}</FieldTitle>
                <div className="flex flex-wrap gap-2">
                    {able.map((doctor) => (
                        <button
                            key={doctor.id}
                            type="button"
                            aria-pressed={doctor.id === data.doctorId}
                            onClick={() => change({ doctorId: doctor.id, duration: String(durationOf(data.serviceId, doctor.id)) })}
                            className={chipClasses(doctor.id === data.doctorId)}
                        >
                            <DoctorDot color={doctor.color} />
                            {doctor.name}
                        </button>
                    ))}
                </div>
                {errors.doctor_id && (
                    <p role="alert" className="px-1 text-footnote text-danger">
                        {errors.doctor_id}
                    </p>
                )}
            </div>

            <TextField label={t('Date')} type="date" value={data.date} onChange={(event) => change({ date: event.target.value })} error={errors.date} hint={data.date ? longDate(data.date, locale) : undefined} />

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
                    {DURATIONS.map((minutes) => (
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
                        service?.price != null ? formatMoney(service.price, locale) : null,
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

            <TextArea label={t('Note (optional)')} value={data.note} onChange={(event) => change({ note: event.target.value })} error={errors.note} maxLength={1000} rows={2} />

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

            {data.time !== '' && data.date !== '' && (
                <div className="flex flex-col gap-2 rounded-2xl bg-surface-2 p-3">
                    <Button type="button" variant="secondary" fullWidth loading={reserving} onClick={reserve}>
                        {t('Reserve for :minutes minutes', { minutes: 10 })}
                    </Button>
                    <p className="px-1 text-footnote text-fg-3">
                        {t('This is not a booking. It only keeps this time free for a few minutes, so nobody else takes it while you ask the patient. It lapses by itself, and you can book it or release it from the calendar.')}
                    </p>
                </div>
            )}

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
