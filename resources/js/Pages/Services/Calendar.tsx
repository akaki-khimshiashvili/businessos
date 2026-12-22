import { useLiveVisits } from '@/lib/liveVisits';
import { router } from '@inertiajs/react';
import { CalendarSearch, ChevronLeft, ChevronRight, Clock, Sparkles } from 'lucide-react';
import { useState } from 'react';
import { AppointmentFormSheet, type AppointmentDraft } from '@/Components/clinic/AppointmentForm';
import { chipClasses, DoctorAvatar, DoctorIcon } from '@/Components/clinic/shared';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { Button, LinkButton } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import type { Day } from '@/lib/clinic';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { formatDuration } from '@/lib/duration';
import { formatMoney } from '@/lib/money';

interface ServiceDoctor {
    id: number;
    name: string;
    specialty: string | null;
    color: string;
    duration: number;
    cells: { date: string; free: number; booked: number; load: number; working: boolean }[];
}

interface Props {
    service: { id: number; name: string; price: number | null; wasPrice: number | null; priceFrom: boolean; duration: number };
    today: string;
    page: number;
    pages: number;
    windowDays: number;
    days: Day[];
    doctors: ServiceDoctor[];
    best: (Day & { doctorId: number; time: string })[];
    selected: (Day & { doctorId: number; slots: { time: string; touching: boolean }[] }) | null;
}

export default function ServiceCalendar({ service, today, page, pages, windowDays, days, doctors, best, selected }: Props) {
    const t = useT();
    // Times taken by a booking made anywhere disappear from the lists at once.
    useLiveVisits();
    const locale = useLocale();
    const [draft, setDraft] = useState<AppointmentDraft | null>(null);
    const [loading, setLoading] = useState(false);
    const nameOf = (id: number) => doctors.find((doctor) => doctor.id === id);

    const amount = service.price === null ? null : service.price === 0 ? t('Free') : formatMoney(service.price, locale);
    const price = amount === null ? t('Price on request') : service.priceFrom && service.price !== 0 ? t('from :price', { price: amount }) : amount;

    const visit = (query: { page?: number; doctor?: number; date?: string }) => {
        router.get(route('services.calendar', service.id), { page, ...query }, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onStart: () => setLoading(true),
            onFinish: () => setLoading(false),
        });
    };

    const book = (doctorId: number, date: string, time: string) => setDraft({ key: `${doctorId}-${date}-${time}`, doctorId, serviceId: service.id, date, time });

    return (
        <Page>
            <PageHeader
                title={service.name}
                subtitle={
                    <span className="tabular-nums">
                        {price}
                        {service.wasPrice !== null && (
                            <>
                                {' '}
                                <s>{formatMoney(service.wasPrice, locale)}</s> · {t('Sale')}
                            </>
                        )}{' '}
                        · {formatDuration(t, service.duration)} · {windowDays === 1 ? t('patients can book today only') : t('patients can book :count days ahead, today included', { count: windowDays })}
                    </span>
                }
                back={{ href: route('services.index'), label: t('Services') }}
            />

            {doctors.length === 0 ? (
                <EmptyState
                    icon={<CalendarSearch />}
                    title={t('No doctor does this service yet')}
                    description={t('Choose who does it, and their free times appear here.')}
                    action={<LinkButton href={route('doctors.index')}>{t('Doctors')}</LinkButton>}
                />
            ) : (
                <div className="flex flex-col gap-8">
                    <section className="flex flex-col gap-3" aria-labelledby="best-title">
                        <h2 id="best-title" className="flex items-center gap-2 px-1 text-headline text-fg">
                            <Sparkles className="size-4.5 text-accent" aria-hidden="true" />
                            {t('Best times')}
                        </h2>
                        {best.length === 0 ? (
                            <p className="rounded-xl bg-surface p-5 text-callout text-fg-2 shadow-card">{t('No free time in the booking window. Add working hours or open more days.')}</p>
                        ) : (
                            <ul className="grid grid-cols-2 gap-2.5 sm:grid-cols-3 xl:grid-cols-6">
                                {best.map((slot) => (
                                    <li key={`${slot.doctorId}-${slot.date}-${slot.time}`} className="flex">
                                        <button
                                            type="button"
                                            onClick={() => book(slot.doctorId, slot.date, slot.time)}
                                            className="lift flex min-w-0 flex-1 flex-col items-start gap-0.5 rounded-xl bg-surface p-4 text-left shadow-card"
                                        >
                                            <span className="text-footnote text-fg-2">{slot.date === today ? t('Today') : `${slot.weekday}, ${slot.label}`}</span>
                                            <span className="text-title text-fg tabular-nums">{slot.time}</span>
                                            <span className="flex max-w-full items-center gap-1.5 text-footnote text-fg-3">
                                                <DoctorIcon />
                                                <span className="truncate">{nameOf(slot.doctorId)?.name}</span>
                                            </span>
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>

                    <section className="flex flex-col gap-3" aria-labelledby="free-title">
                        <div className="flex flex-wrap items-center justify-between gap-3 px-1">
                            <h2 id="free-title" className="text-headline text-fg">
                                {t('Free times by day')}
                            </h2>
                            {pages > 1 && (
                                <div className="flex items-center gap-2">
                                    <Button size="sm" variant="secondary" onClick={() => visit({ page: page - 1 })} disabled={page <= 1} aria-label={t('Earlier days')} icon={<ChevronLeft className="size-4.5" />} />
                                    <span className="text-footnote text-fg-2 tabular-nums">
                                        {days[0].label} – {days[days.length - 1].label}
                                    </span>
                                    <Button size="sm" variant="secondary" onClick={() => visit({ page: page + 1 })} disabled={page >= pages} aria-label={t('Later days')} icon={<ChevronRight className="size-4.5" />} />
                                </div>
                            )}
                        </div>

                        <div className={cn('rounded-xl bg-surface shadow-card transition-opacity duration-150 motion-reduce:transition-none', loading && 'opacity-55')} aria-busy={loading || undefined}>
                            <div className="hidden grid-cols-[13rem_minmax(0,1fr)] border-b border-separator md:grid">
                                <span />
                                <div className="grid grid-cols-7 gap-1.5 p-2">
                                    {days.map((day) => (
                                        <span key={day.date} className={cn('flex flex-col items-center text-caption', day.date === today ? 'text-accent' : 'text-fg-3')}>
                                            {day.weekday}
                                            <span className="text-callout font-semibold tabular-nums">{day.day}</span>
                                        </span>
                                    ))}
                                </div>
                            </div>
                            <ul className="divide-y divide-separator">
                                {doctors.map((doctor) => (
                                    <li key={doctor.id} className="grid gap-x-0 md:grid-cols-[13rem_minmax(0,1fr)] md:items-center">
                                        <div className="flex min-w-0 items-center gap-2.5 px-3 pt-3 md:py-3">
                                            <DoctorAvatar name={doctor.name} color={doctor.color} />
                                            <span className="flex min-w-0 flex-col">
                                                <span className="truncate text-callout font-semibold text-fg">{doctor.name}</span>
                                                <span className="flex items-center gap-1 text-footnote text-fg-3">
                                                    <Clock className="size-3.5" aria-hidden="true" />
                                                    {formatDuration(t, doctor.duration)}
                                                </span>
                                            </span>
                                        </div>
                                        <div className="grid grid-cols-7 gap-1 p-2 md:gap-1.5">
                                            {doctor.cells.map((cell, index) => {
                                                const isSelected = selected?.doctorId === doctor.id && selected.date === cell.date;
                                                const day = days[index];

                                                return (
                                                    <button
                                                        key={cell.date}
                                                        type="button"
                                                        aria-pressed={isSelected}
                                                        aria-label={`${doctor.name}, ${day.label}: ${cell.working ? t(':count free times', { count: cell.free }) : t('Day off')}`}
                                                        disabled={!cell.working && cell.booked === 0}
                                                        onClick={() => visit({ doctor: doctor.id, date: cell.date })}
                                                        className={cn(
                                                            'pressable flex min-h-16 min-w-0 flex-col items-center justify-center rounded-lg text-center disabled:cursor-default',
                                                            isSelected ? 'ring-2 ring-accent ring-inset' : 'enabled:hover:ring-1 enabled:hover:ring-accent enabled:hover:ring-inset',
                                                            !cell.working && 'bg-surface-2/60',
                                                        )}
                                                        // The fuller the day, the deeper the tint.
                                                        style={cell.working ? { background: `color-mix(in oklab, var(--accent) ${Math.round(6 + cell.load * 30)}%, var(--surface))` } : undefined}
                                                    >
                                                        <span className="text-caption text-fg-3 md:hidden">{day.day}</span>
                                                        {cell.working ? (
                                                            <>
                                                                <span className={cn('text-headline tabular-nums', cell.free === 0 ? 'text-danger' : 'text-fg')}>{cell.free}</span>
                                                                <span className="text-caption text-fg-2 max-sm:sr-only">{t('free')}</span>
                                                            </>
                                                        ) : (
                                                            <span className="text-callout text-fg-3">–</span>
                                                        )}
                                                    </button>
                                                );
                                            })}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </div>
                        <p className="px-1 text-footnote text-fg-3">{t('The number is how many times are still free; a deeper colour means a fuller day.')}</p>
                    </section>

                    {selected && (
                        <section className="enter-fade flex flex-col gap-3 rounded-xl bg-surface p-5 shadow-card" aria-live="polite">
                            <h2 className="flex flex-wrap items-center gap-2 text-headline text-fg">
                                <DoctorIcon />
                                {nameOf(selected.doctorId)?.name} · {selected.weekday}, {selected.label}
                            </h2>
                            {selected.slots.length === 0 ? (
                                <p className="text-callout text-fg-2">{t('No free times with this doctor on this day.')}</p>
                            ) : (
                                <div className="flex flex-wrap gap-2">
                                    {selected.slots.map((slot) => (
                                        <button key={slot.time} type="button" onClick={() => book(selected.doctorId, selected.date, slot.time)} className={chipClasses(false)}>
                                            {slot.time}
                                        </button>
                                    ))}
                                </div>
                            )}
                        </section>
                    )}
                </div>
            )}

            <AppointmentFormSheet
                draft={draft}
                services={[{ id: service.id, name: service.name, category: null, price: service.price, duration: service.duration, doctors: doctors.map((doctor) => ({ id: doctor.id, duration: doctor.duration })) }]}
                doctors={doctors}
                onClose={() => setDraft(null)}
            />
        </Page>
    );
}
