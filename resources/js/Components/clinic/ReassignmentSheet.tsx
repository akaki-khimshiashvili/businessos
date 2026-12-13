import { router } from '@inertiajs/react';
import { CalendarCheck } from 'lucide-react';
import { useState } from 'react';
import { Notice, PatientContact } from '@/Components/clinic/shared';
import { Badge } from '@/Components/ui/Badge';
import { Button } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import { Sheet } from '@/Components/ui/Sheet';
import { Spinner } from '@/Components/ui/Spinner';
import { monthDay, useJson, type Appointment, type PatientMessage } from '@/lib/clinic';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';

/** One appointment, one doctor's flagged ones, or all of them. */
export type ReassignmentScope = { appointment?: number; doctor?: number };

type Item = {
    appointment: Appointment;
    action: 'move' | 'reschedule' | 'call';
    doctorId: number | null;
    doctorName: string | null;
    date: string | null;
    time: string | null;
    label: string | null;
    message: PatientMessage;
};

/** The plan for appointments that can no longer happen as booked: seen first, applied only for the ones ticked. */
export function ReassignmentSheet({ scope, onClose }: { scope: ReassignmentScope | null; onClose: () => void }) {
    const t = useT();

    return (
        <Sheet
            wide
            open={scope !== null}
            onOpenChange={(open) => !open && onClose()}
            title={t('Sort out these visits')}
            description={t('Nothing changes until you apply. A new time needs the patient’s yes first.')}
        >
            {scope !== null && <Plan scope={scope} onClose={onClose} />}
        </Sheet>
    );
}

function Plan({ scope, onClose }: { scope: ReassignmentScope; onClose: () => void }) {
    const t = useT();
    const locale = useLocale();
    const plan = useJson<{ items: Item[] }>(route('appointments.reassignment.preview', scope));
    // Untouched: "same time, other doctor" is ticked, a new time is not.
    const [ticks, setTicks] = useState<Record<number, boolean>>({});
    const [applying, setApplying] = useState(false);
    const [error, setError] = useState<string>();

    if (plan.failed) {
        return (
            <Notice
                tone="danger"
                action={
                    <Button size="sm" variant="secondary" className="self-start" onClick={plan.reload}>
                        {t('Try again')}
                    </Button>
                }
            >
                {t('The plan could not be made.')}
            </Notice>
        );
    }

    if (!plan.data) {
        return (
            <div className="flex justify-center py-10 text-fg-3">
                <Spinner />
            </div>
        );
    }

    const items = plan.data.items;

    if (items.length === 0) {
        return <EmptyState icon={<CalendarCheck />} title={t('All sorted')} description={t('No visit needs attention now.')} action={<Button onClick={onClose}>{t('Close')}</Button>} className="py-8" />;
    }

    const ticked = (item: Item) => item.action !== 'call' && (ticks[item.appointment.id] ?? item.action === 'move');
    const chosen = items.filter(ticked);

    const apply = () => {
        router.post(
            route('appointments.reassignment.apply'),
            {
                items: chosen.map((item) => ({
                    appointment_id: item.appointment.id,
                    action: item.action,
                    doctor_id: item.doctorId,
                    ...(item.action === 'reschedule' ? { date: item.date, time: item.time } : {}),
                })),
            },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => {
                    setApplying(true);
                    setError(undefined);
                },
                onFinish: () => {
                    setApplying(false);
                    setTicks({});
                    plan.reload();
                },
                onError: (errors) => setError(errors.items),
            },
        );
    };

    return (
        <div className="flex flex-col gap-4">
            {error && <Notice tone="danger">{error}</Notice>}
            <ul className="flex flex-col gap-3">
                {items.map((item) => (
                    <li key={item.appointment.id} className="flex flex-col gap-3 rounded-xl p-4 shadow-[inset_0_0_0_1px_var(--line)]">
                        <div className="flex flex-wrap items-start justify-between gap-2">
                            <div className="min-w-0">
                                <p className="text-callout font-semibold text-fg">{item.appointment.patientName}</p>
                                <p className="text-footnote text-fg-2 tabular-nums">
                                    {monthDay(item.appointment.date, locale)}, {item.appointment.time}
                                    {item.appointment.serviceName && ` · ${item.appointment.serviceName}`}
                                </p>
                                {item.appointment.patientPhone && <p className="text-footnote text-fg-3 tabular-nums">{item.appointment.patientPhone}</p>}
                            </div>
                            {item.appointment.attentionLabel && <Badge tone="warning">{item.appointment.attentionLabel}</Badge>}
                        </div>

                        {item.action === 'call' ? (
                            <p className="rounded-lg bg-danger-soft px-3 py-2 text-footnote text-fg">{t('No free time was found. Call the patient.')}</p>
                        ) : (
                            <label className={cn('flex min-h-11 cursor-pointer items-start gap-3 rounded-lg px-3 py-2.5', ticked(item) ? 'bg-accent-soft' : 'bg-surface-2')}>
                                <input
                                    type="checkbox"
                                    className="mt-0.5 size-5 shrink-0 accent-[var(--accent)]"
                                    checked={ticked(item)}
                                    onChange={(event) => setTicks({ ...ticks, [item.appointment.id]: event.target.checked })}
                                />
                                <span className="flex min-w-0 flex-col">
                                    <span className="text-callout font-semibold text-fg">
                                        {item.action === 'move' ? t('Same time with :doctor', { doctor: item.doctorName ?? '' }) : `${item.label} · ${item.doctorName}`}
                                    </span>
                                    <span className="text-footnote text-fg-2">{item.action === 'move' ? t('The time stays, only the doctor changes.') : t('New time. Tick after the patient agrees.')}</span>
                                </span>
                            </label>
                        )}

                        <PatientContact appointmentId={item.appointment.id} message={item.message} />
                    </li>
                ))}
            </ul>
            <div className="sticky bottom-0 -mx-1 bg-surface px-1 pt-2 pb-1">
                <Button size="lg" fullWidth loading={applying} disabled={chosen.length === 0} onClick={apply}>
                    {chosen.length === 0 ? t('Tick what to change') : t('Apply :count changes', { count: chosen.length })}
                </Button>
            </div>
        </div>
    );
}
