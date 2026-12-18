import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Notice } from '@/Components/clinic/shared';
import { Button } from '@/Components/ui/Button';
import { TextField } from '@/Components/ui/TextField';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { currencySymbol, formatMoney, parseMoney } from '@/lib/money';

export interface ClinicServiceChoice {
    id: number;
    name: string;
    category: string | null;
    price: number | null;
    priceFrom: boolean;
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
 * "My services": which of the clinic's services this doctor does, with their own time and note, and their own price when the
 * clinic lets doctors set prices. Services are made and removed by the clinic, never here.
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
            <div className="rounded-xl bg-accent-soft px-4 py-3 text-footnote text-pretty text-fg">
                <p className="font-semibold">{t('Put your rest into the time')}</p>
                <p className="mt-1 text-fg-2">{t('The time you enter is the whole slot kept in the calendar, so the next patient can only start after it. If you need a few minutes to prepare, add them to the time.')}</p>
                <ul className="mt-2 flex list-disc flex-col gap-1 pl-5 text-fg">
                    <li>{t('The treatment takes 80 min and you need 10 min to prepare: enter 90. A visit at 10:00 is booked until 11:30 and the next one can start at 11:30.')}</li>
                    <li>{t('A check-up takes 25 min and you need 5 min for notes: enter 30. Visits then follow at 10:00, 10:30, 11:00.')}</li>
                </ul>
            </div>
            <ul className="flex flex-col gap-3">
                {services.map((service) => {
                    const row = rows[service.id];

                    return (
                        <li key={service.id} className={cn('flex flex-col gap-3 rounded-xl p-4 shadow-[inset_0_0_0_1px_var(--line)]', row.on && 'bg-accent-soft/40')}>
                            <label className="flex min-h-11 cursor-pointer items-start gap-3">
                                <input type="checkbox" checked={row.on} onChange={(event) => set(service.id, { on: event.target.checked })} className="mt-1 size-5 shrink-0 accent-(--accent)" />
                                <span className="flex min-w-0 flex-1 flex-col">
                                    <span className="text-callout font-semibold text-fg">{service.name}</span>
                                    <span className="text-footnote text-fg-2">
                                        {[service.category, service.price === null ? t('Price on request') : (service.priceFrom ? t('from :price', { price: formatMoney(service.price, locale) }) : formatMoney(service.price, locale)), t(':count minutes', { count: service.duration })].filter(Boolean).join(' · ')}
                                    </span>
                                </span>
                            </label>
                            {row.on && (
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <TextField
                                        compact
                                        label={t('Your time, rest included (min)')}
                                        inputMode="numeric"
                                        value={row.duration}
                                        onChange={(event) => set(service.id, { duration: event.target.value.replace(/\D/g, '') })}
                                        placeholder={String(service.duration)}
                                        hint={t('Empty: the clinic’s :count min.', { count: service.duration })}
                                        error={errors[`services.${chosen.indexOf(service)}.duration_minutes`]}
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
                                            hint={t('Empty: the clinic’s price.')}
                                        />
                                    ) : (
                                        <p className="self-end pb-3 text-footnote text-fg-3">{t('The clinic sets the price. You see it here.')}</p>
                                    )}
                                    <TextField compact className="sm:col-span-2" label={t('Note for patients (optional)')} value={row.note} onChange={(event) => set(service.id, { note: event.target.value })} maxLength={200} hint={t('For example: includes X-ray.')} />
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
