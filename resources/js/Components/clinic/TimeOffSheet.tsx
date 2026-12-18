import { router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { chipClasses, FieldTitle, Notice } from '@/Components/clinic/shared';
import { Button } from '@/Components/ui/Button';
import { MenuSelect } from '@/Components/ui/MenuSelect';
import { Sheet } from '@/Components/ui/Sheet';
import { TextField } from '@/Components/ui/TextField';
import { Toggle } from '@/Components/ui/Toggle';
import { REASONS, type BookableDoctor, type TimeOffReason } from '@/lib/clinic';
import { useT } from '@/lib/i18n';

interface FormProps {
    /** The date it starts from. */
    date: string;
    /** Whose it may be. */
    doctors: BookableDoctor[];
    /** Fixed: this doctor's, or (null) the whole clinic's. Left out: the person picks. */
    doctorId?: number | null;
    /** May the whole clinic be closed from here (the owner)? */
    canCloseClinic?: boolean;
    reason?: TimeOffReason;
    onDone: () => void;
}

export function TimeOffSheet({ open, title, ...form }: FormProps & { open: boolean; title?: string }) {
    const t = useT();

    return (
        <Sheet open={open} onOpenChange={(next) => !next && form.onDone()} title={title ?? t('Time off')} description={t('Booked visits are not removed: you are shown which ones need attention.')}>
            {open && <TimeOffForm {...form} />}
        </Sheet>
    );
}

export function TimeOffForm({ date, doctors, doctorId, canCloseClinic = false, reason = 'vacation', onDone }: FormProps) {
    const t = useT();
    const [data, setData] = useState({
        doctor: doctorId !== undefined ? String(doctorId ?? '') : canCloseClinic || doctors.length === 0 ? '' : String(doctors[0].id),
        reason: reason as TimeOffReason,
        allDay: true,
        from: date,
        to: date,
        fromTime: '09:00',
        toTime: '18:00',
        note: '',
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const change = (part: Partial<typeof data>) => setData((current) => ({ ...current, ...part }));

    const submit = (event: FormEvent) => {
        event.preventDefault();
        router.post(
            route('time-off.store'),
            {
                doctor_id: data.doctor === '' ? null : Number(data.doctor),
                reason: data.reason,
                note: data.note,
                from_date: data.from,
                to_date: data.to < data.from ? data.from : data.to,
                ...(data.allDay ? {} : { from_time: data.fromTime, to_time: data.toTime }),
            },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onSuccess: onDone,
                onError: (next) => setErrors(next),
            },
        );
    };

    const general = errors.doctor_id ?? errors.reason ?? errors.from_date;

    return (
        <form onSubmit={submit} className="flex flex-col gap-3.5" noValidate>
            {doctorId === undefined && (canCloseClinic || doctors.length > 1) && (
                <MenuSelect
                    compact
                    label={t('Who is away')}
                    value={data.doctor}
                    onChange={(doctor) => change({ doctor, reason: doctor === '' ? 'holiday' : data.reason })}
                    groups={[
                        ...(canCloseClinic ? [{ options: [{ value: '', label: t('The whole clinic') }] }] : []),
                        { options: doctors.map((doctor) => ({ value: String(doctor.id), label: doctor.name })) },
                    ]}
                />
            )}
            <div className="flex flex-col gap-1.5">
                <FieldTitle>{t('Reason')}</FieldTitle>
                <div className="flex flex-wrap gap-2">
                    {REASONS.map((option) => (
                        <button key={option.value} type="button" aria-pressed={data.reason === option.value} onClick={() => change({ reason: option.value })} className={chipClasses(data.reason === option.value)}>
                            {t(option.label)}
                        </button>
                    ))}
                </div>
            </div>
            <Toggle compact checked={data.allDay} onChange={(allDay) => change({ allDay, ...(allDay ? {} : { to: data.from }) })} label={t('All day')} />
            <div className="grid grid-cols-2 gap-3">
                <TextField compact label={t('First day')} type="date" value={data.from} onChange={(event) => change({ from: event.target.value, to: data.to < event.target.value ? event.target.value : data.to })} />
                <TextField compact label={t('Last day')} type="date" min={data.from} value={data.to} onChange={(event) => change({ to: event.target.value })} error={errors.to_date} />
                {!data.allDay && (
                    <>
                        <TextField compact label={t('From')} type="time" value={data.fromTime} onChange={(event) => change({ fromTime: event.target.value })} error={errors.from_time} />
                        <TextField compact label={t('To')} type="time" value={data.toTime} onChange={(event) => change({ toTime: event.target.value })} error={errors.to_time} />
                    </>
                )}
            </div>
            <TextField compact label={t('Note (optional)')} value={data.note} onChange={(event) => change({ note: event.target.value })} maxLength={200} error={errors.note} />
            {general && <Notice tone="danger">{general}</Notice>}
            <Button type="submit" size="sm" className="self-end" loading={saving} disabled={data.from === ''}>
                {t('Save time off')}
            </Button>
        </form>
    );
}
