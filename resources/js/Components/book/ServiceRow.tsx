import { ChevronDown, Clock, Sparkles, Users } from 'lucide-react';
import { useState } from 'react';
import { durationText, priceText, type FreeSlot, type PublicClinic, type PublicDoctor, type PublicService } from '@/lib/book';
import { cn } from '@/lib/cn';
import { addDays, weekdayOf, WEEKDAYS } from '@/lib/clinic';
import { useLocale, useT } from '@/lib/i18n';
import { DayTimes } from './DayTimes';
import { DoctorFace } from './DoctorFace';

/** The first free time per doctor of one service ("any" is the earliest of all). */
export type Hints = { any: { date: string; time: string; doctorName: string } | null; doctors: Record<string, { date: string; time: string } | null> };

/** "Tomorrow 10:30", "Today 12:30" or "Tue, 12 03. 12:30". */
export function useWhen() {
    const t = useT();
    const locale = useLocale();

    return (today: string, hint: { date: string; time: string }) => {
        if (hint.date === today) {
            return `${t('Today')} ${hint.time}`;
        }

        if (hint.date === addDays(today, 1)) {
            return `${t('Tomorrow')} ${hint.time}`;
        }

        return `${WEEKDAYS[locale === 'ka' ? 'ka' : 'en'][weekdayOf(hint.date) - 1].slice(0, 3)}, ${Number(hint.date.slice(8))} ${hint.date.slice(5, 7)}. ${hint.time}`;
    };
}

interface Props {
    service: PublicService;
    open: boolean;
    onToggle: () => void;
    doctors: PublicDoctor[];
    hints: Hints | 'loading' | 'failed' | undefined;
    clinic: PublicClinic;
    today: string;
    daysAhead: number;
    version: number;
    availabilityUrl: string;
    preferredDoctor: number | null;
    selected: { doctorId: number | null; date: string; time: string } | null;
    onPick: (doctorId: number | null, date: string, slot: FreeSlot) => void;
    onUnavailable: (message: string) => void;
}

/** One row of an inset group; it opens in place to the doctors, the days and the free times. */
export function ServiceRow({ service, open, onToggle, doctors, hints, clinic, today, daysAhead, version, availabilityUrl, preferredDoctor, selected, onPick, onUnavailable }: Props) {
    const t = useT();
    const locale = useLocale();
    const when = useWhen();
    const [opened, setOpened] = useState(open);
    const initial = service.offers.length === 1 ? service.offers[0].doctorId : service.offers.some((offer) => offer.doctorId === preferredDoctor) ? (preferredDoctor as number) : 'any';
    const [choice, setChoice] = useState<number | 'any'>(selected ? (selected.doctorId ?? 'any') : initial);
    const [wantDate, setWantDate] = useState<string | null>(null);

    if (open && !opened) {
        setOpened(true);
    }

    const panel = `service-${service.id}`;
    const money = (value: number | null, from: boolean) => priceText(t, locale, value, from, clinic.currency);
    const prices = service.offers.map((entry) => entry.price);
    const differs = new Set(prices).size > 1;
    const lowest = prices.every((value) => value !== null) ? Math.min(...(prices as number[])) : null;
    const minutes = Math.min(...service.offers.map((entry) => entry.durationMinutes));
    const headline = differs && lowest !== null ? money(lowest, true) : money(prices[0], service.priceFrom && !differs);
    // The regular price behind the cheapest price on sale, crossed out next to it.
    const shownAmount = differs ? lowest : prices[0];
    const wasPrices = service.offers.filter((entry) => entry.price === shownAmount && entry.wasPrice !== null).map((entry) => entry.wasPrice as number);
    const was = wasPrices.length > 0 ? Math.min(...wasPrices) : null;
    const loaded = typeof hints === 'object' ? hints : null;
    const chosenDoctor = choice === 'any' ? null : choice;
    const earliest = loaded?.any ?? null;
    const choiceOffer = service.offers.find((entry) => entry.doctorId === chosenDoctor);

    return (
        <li className="border-t border-separator first:border-t-0">
            <h3>
                <button
                    type="button"
                    aria-expanded={open}
                    aria-controls={panel}
                    onClick={onToggle}
                    className="flex min-h-14 w-full items-center gap-3 px-4 py-3 text-left transition-[scale,background-color] duration-[160ms] ease-(--ease-out) active:scale-[0.985] active:bg-surface-2 motion-reduce:active:scale-100"
                >
                    <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                        <span className="text-[1rem] leading-snug font-semibold text-fg">
                            {service.name}
                            {was !== null && <span className="ml-2 inline-block rounded-full bg-success-soft px-2 py-0.5 align-[0.1em] text-[0.6875rem] font-bold text-success">{t('Sale')}</span>}
                        </span>
                        {service.includes.length > 0 && <span className="text-[0.8125rem] leading-snug text-pretty text-fg-2">{t('Includes: :services', { services: service.includes.join(', ') })}</span>}
                        <span className="flex items-center gap-1.5 text-[0.8125rem] text-fg-3">
                            <Clock className="size-3.5" aria-hidden="true" />
                            <span>{durationText(t, minutes)}</span>
                        </span>
                    </span>
                    <span className="flex flex-col items-end text-[0.9375rem] font-semibold whitespace-nowrap text-fg tabular-nums">
                        <span>{headline}</span>
                        {was !== null && <s className="text-[0.8125rem] font-medium text-fg-3">{money(was, false)}</s>}
                    </span>
                    <ChevronDown className={cn('size-5 shrink-0 text-fg-3 transition-[rotate] duration-200 ease-(--ease-out) motion-reduce:transition-none', open && 'rotate-180')} aria-hidden="true" />
                </button>
            </h3>

            <div
                id={panel}
                data-open={open}
                inert={!open}
                className="grid grid-rows-[0fr] opacity-0 transition-[grid-template-rows,opacity] duration-[160ms] ease-(--ease-out) data-[open=true]:grid-rows-[1fr] data-[open=true]:opacity-100 data-[open=true]:duration-[240ms] motion-reduce:transition-opacity motion-reduce:duration-[120ms]"
            >
                <div className="min-h-0 overflow-hidden">
                    {opened && (
                        <div className="flex flex-col gap-5 px-4 pt-1 pb-5">
                            {service.description && <p className="text-[0.9375rem] text-pretty text-fg-2">{service.description}</p>}

                            {earliest && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        const doctor = doctors.find((one) => one.name === earliest.doctorName && service.offers.some((entry) => entry.doctorId === one.id));

                                        setChoice(service.offers.length === 1 || !doctor ? initial : 'any');
                                        setWantDate(earliest.date);
                                    }}
                                    className="pressable flex min-h-11 items-center gap-2 self-start rounded-2xl bg-success-soft px-4 py-2 text-left text-[0.875rem] font-semibold text-success"
                                >
                                    <Sparkles className="size-4 shrink-0" aria-hidden="true" />
                                    <span>{t('Earliest: :when · :doctor', { when: when(today, earliest), doctor: earliest.doctorName })}</span>
                                </button>
                            )}

                            <div className="flex flex-col gap-2.5">
                                <h4 className="text-[0.8125rem] font-semibold text-fg-2">{service.offers.length > 1 ? t('Choose doctor') : t('Doctor')}</h4>
                                {service.offers.length === 1 ? (
                                    (() => {
                                        const only = doctors.find((one) => one.id === service.offers[0].doctorId);

                                        const next = only ? loaded?.doctors[String(only.id)] : undefined;

                                        return only ? (
                                            <div className="flex items-center gap-3 rounded-2xl bg-surface-2 p-2.5 pr-4">
                                                <DoctorFace doctor={only} className="size-10 text-[0.75rem]" />
                                                <span className="flex min-w-0 flex-col">
                                                    <span className="text-[0.9375rem] leading-tight font-semibold text-fg">{only.name}</span>
                                                    {(only.specialty || next) && <span className="text-[0.75rem] leading-tight text-fg-3">{only.specialty ?? (next ? when(today, next) : '')}</span>}
                                                </span>
                                            </div>
                                        ) : null;
                                    })()
                                ) : (
                                <div className="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden" role="group" aria-label={t('Choose doctor')}>
                                    {service.offers.length > 1 && (
                                        <DoctorChip
                                            active={choice === 'any'}
                                            onClick={() => setChoice('any')}
                                            face={<span aria-hidden="true" className="flex size-9 shrink-0 items-center justify-center rounded-full bg-accent-soft text-accent"><Users className="size-[1.125rem]" /></span>}
                                            name={t('Any doctor')}
                                            sub={earliest ? when(today, earliest) : null}
                                        />
                                    )}
                                    {service.offers.map((entry) => {
                                        const doctor = doctors.find((one) => one.id === entry.doctorId);
                                        const next = loaded?.doctors[String(entry.doctorId)];

                                        return doctor ? (
                                            <DoctorChip
                                                key={doctor.id}
                                                active={choice === doctor.id}
                                                onClick={() => setChoice(doctor.id)}
                                                face={<DoctorFace doctor={doctor} className="size-9 text-[0.75rem]" />}
                                                name={doctor.name}
                                                sub={differs ? money(entry.price, entry.priceFrom) : next ? when(today, next) : (doctor.specialty ?? null)}
                                            />
                                        ) : null;
                                    })}
                                </div>
                                )}
                                {choiceOffer && (choiceOffer.note || differs) && (
                                    <p className="text-[0.8125rem] text-fg-3">{choiceOffer.wasPrice !== null && <s className="mr-1.5">{money(choiceOffer.wasPrice, false)}</s>}{[money(choiceOffer.price, choiceOffer.priceFrom), durationText(t, choiceOffer.durationMinutes), choiceOffer.note].filter(Boolean).join(' · ')}</p>
                                )}
                            </div>

                            <DayTimes
                                key={`${service.id}-${choice}`}
                                url={(from, to) => `${availabilityUrl}?service_id=${service.id}${chosenDoctor ? `&doctor_id=${chosenDoctor}` : ''}&from=${from}&to=${to}`}
                                version={`${version}-${service.id}-${choice}`}
                                today={today}
                                lastDate={addDays(today, daysAhead)}
                                showDoctor={choice === 'any' && service.offers.length > 1}
                                selected={selected && (selected.doctorId ?? 'any') === choice ? selected : null}
                                wantDate={wantDate}
                                onPick={(date, slot) => onPick(chosenDoctor, date, slot)}
                                onUnavailable={onUnavailable}
                            />
                        </div>
                    )}
                </div>
            </div>
        </li>
    );
}

function DoctorChip({ active, onClick, face, name, sub }: { active: boolean; onClick: () => void; face: React.ReactNode; name: string; sub: string | null }) {
    return (
        <button
            type="button"
            aria-pressed={active}
            onClick={onClick}
            className={cn(
                'pressable flex min-h-14 shrink-0 items-center gap-2.5 rounded-2xl py-2 pr-4 pl-2.5 text-left',
                active ? 'bg-accent text-accent-fg [&>span:first-child]:bg-accent-fg/20 [&>span:first-child]:text-accent-fg' : 'bg-surface-2 text-fg [@media(hover:hover)and(pointer:fine)]:hover:bg-surface-3',
            )}
        >
            {face}
            <span className="flex min-w-0 flex-col">
                <span className="text-[0.9375rem] leading-tight font-semibold whitespace-nowrap">{name}</span>
                {sub && <span className={cn('text-[0.75rem] leading-tight whitespace-nowrap tabular-nums', active ? 'text-accent-fg/75' : 'text-fg-3')}>{sub}</span>}
            </span>
        </button>
    );
}
