import { router } from '@inertiajs/react';
import { ChevronDown, Lightbulb } from 'lucide-react';
import { useState } from 'react';
import { Notice } from '@/Components/clinic/shared';
import { Button } from '@/Components/ui/Button';
import { TextField } from '@/Components/ui/TextField';
import { Toggle } from '@/Components/ui/Toggle';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { formatDuration } from '@/lib/duration';
import { toTime } from '@/lib/clinic';
import { currencySymbol, formatMoney, parseMoney } from '@/lib/money';

export interface ClinicServiceChoice {
    id: number;
    name: string;
    category: string | null;
    price: number | null;
    priceFrom: boolean;
    onSale?: boolean;
    duration: number;
}

export interface DoctorServiceLink {
    id: number;
    note: string | null;
    ownPrice: number | null;
    ownDuration: number | null;
}

type Row = { on: boolean; duration: string; price: string; note: string };

/**
 * "My services": which of the clinic's services this doctor does, with their own time and note, and their own price for the
 * owner or front desk (a doctor never sets prices). Services are made and removed by the clinic, never here.
 */
export function DoctorServices({ doctorId, services, links, canSetPrices }: { doctorId: number; services: ClinicServiceChoice[]; links: DoctorServiceLink[]; canSetPrices: boolean }) {
    const t = useT();
    const locale = useLocale();
    const [rows, setRows] = useState<Record<number, Row>>(() =>
        Object.fromEntries(
            services.map((service) => {
                const link = links.find((one) => one.id === service.id);

                return [service.id, { on: link !== undefined, duration: link?.ownDuration ? String(link.ownDuration) : '', price: link?.ownPrice != null ? String(link.ownPrice / 100) : '', note: link?.note ?? '' }];
            }),
        ),
    );
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const set = (id: number, part: Partial<Row>) => setRows((current) => ({ ...current, [id]: { ...current[id], ...part } }));
    const chosen = services.filter((service) => rows[service.id]?.on);

    const save = (confirm = false) => {
        router.put(
            route('doctors.services', doctorId),
            {
                services: chosen.map((service) => {
                    const row = rows[service.id];

                    return { id: service.id, duration_minutes: row.duration === '' ? null : Number(row.duration), price: canSetPrices && row.price !== '' ? parseMoney(row.price) : null, note: row.note.trim() === '' ? null : row.note.trim() };
                }),
                confirm,
            },
            { preserveScroll: true, preserveState: true, onStart: () => setSaving(true), onFinish: () => setSaving(false), onSuccess: () => setErrors({}), onError: setErrors },
        );
    };

    if (services.length === 0) {
        return <p className="text-footnote text-fg-2">{t('The clinic has no services yet. The owner adds them on the Services page.')}</p>;
    }

    return (
        <div className="flex flex-col gap-4">
            <RestTip />
            <ul className="grid items-start gap-3 lg:grid-cols-2">
                {services.map((service) => {
                    const row = rows[service.id];
                    const index = chosen.indexOf(service);

                    return (
                        <li key={service.id} className={cn('rounded-2xl px-4 shadow-[inset_0_0_0_1px_var(--line)] transition-colors', row.on && 'bg-accent-soft/30')}>
                            <Toggle
                                checked={row.on}
                                onChange={(on) => set(service.id, { on })}
                                label={service.name}
                                description={[service.category, service.onSale ? t('Sale') : null, service.price === null ? t('Price on request') : service.price === 0 ? t('Free') : service.priceFrom ? t('from :price', { price: formatMoney(service.price, locale) }) : formatMoney(service.price, locale), formatDuration(t, service.duration)].filter(Boolean).join(' · ')}
                                className="py-3"
                            />
                            {row.on && (
                                <div className={cn('grid gap-3 border-t border-separator pt-3 pb-4', canSetPrices && 'sm:grid-cols-2')}>
                                    <TextField
                                        compact
                                        label={t('Time per patient, rest included (min)')}
                                        inputMode="numeric"
                                        value={row.duration}
                                        onChange={(event) => set(service.id, { duration: event.target.value.replace(/\D/g, '') })}
                                        placeholder={String(service.duration)}
                                        hint={t('A visit at 10:00 keeps you busy until :end. The next patient can start then.', { end: toTime(600 + (Number(row.duration) || service.duration)) })}
                                        error={errors[`services.${index}.duration_minutes`]}
                                    />
                                    {canSetPrices ? (
                                        <TextField
                                            compact
                                            label={t('Your price')}
                                            inputMode="decimal"
                                            value={row.price}
                                            onChange={(event) => set(service.id, { price: event.target.value.replace(/[^\d.,]/g, '') })}
                                            prefix={currencySymbol()}
                                            placeholder={service.price === null ? '' : String(service.price / 100)}
                                        />
                                    ) : null}
                                    <TextField compact className={canSetPrices ? 'sm:col-span-2' : undefined} label={t('Note for patients (optional)')} value={row.note} onChange={(event) => set(service.id, { note: event.target.value })} maxLength={200} placeholder={t('For example: includes X-ray.')} />
                                </div>
                            )}
                        </li>
                    );
                })}
            </ul>
            {chosen.length === 0 && <Notice>{t('With no services nobody can book you.')}</Notice>}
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
            {errors.services && <Notice tone="danger">{errors.services}</Notice>}
            <Button variant="secondary" loading={saving} onClick={() => save(false)} className="self-start">
                {t('Save my services')}
            </Button>
        </div>
    );
}

/** How to count the rest between patients: one small line until opened. */
function RestTip() {
    const t = useT();
    const [open, setOpen] = useState(false);

    return (
        <div className="rounded-2xl bg-accent-soft/60 text-footnote text-pretty">
            <button type="button" aria-expanded={open} onClick={() => setOpen((value) => !value)} className="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left font-semibold text-fg">
                <Lightbulb className="size-4 shrink-0 text-accent" aria-hidden="true" />
                <span className="flex-1">{t('Put your rest into the time')}</span>
                <ChevronDown className={cn('size-4 shrink-0 text-fg-3 transition-transform', open && 'rotate-180')} aria-hidden="true" />
            </button>
            {open && (
                <div className="flex flex-col gap-2 px-4 pb-3.5 text-fg-2">
                    <p>{t('The time you enter is the whole slot kept in the calendar, so the next patient can only start after it. If you need a few minutes to prepare, add them to the time.')}</p>
                    <ul className="flex list-disc flex-col gap-1 pl-5 text-fg">
                        <li>{t('The treatment takes 80 min and you need 10 min to prepare: enter 90. A visit at 10:00 is booked until 11:30 and the next one can start at 11:30.')}</li>
                        <li>{t('A check-up takes 25 min and you need 5 min for notes: enter 30. Visits then follow at 10:00, 10:30, 11:00.')}</li>
                    </ul>
                </div>
            )}
        </div>
    );
}
