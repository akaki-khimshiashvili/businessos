import { Head } from '@inertiajs/react';
import { CalendarPlus, CalendarClock, ChevronRight, MapPin, Phone, XCircle } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { BookingSheet } from '@/Components/book/BookingSheet';
import { DayTimes } from '@/Components/book/DayTimes';
import { Reveal } from '@/Components/book/kit';
import { VerificationPanel } from '@/Components/book/VerificationPanel';
import { Notice } from '@/Components/clinic/shared';
import { Spinner } from '@/Components/ui/Spinner';
import { call, priceText, startsWithinHours, type FreeSlot, type PublicClinic, type PublicVisit } from '@/lib/book';
import { cn } from '@/lib/cn';
import { addDays, longDate } from '@/lib/clinic';
import { useLocale, useT } from '@/lib/i18n';

interface Props {
    clinic: PublicClinic;
    visit: PublicVisit;
    today: string;
    rules: { daysAhead: number; confirmation: 'auto' | 'manual'; cancelNoticeHours: number };
    links: { availability: string; cancel: string; reschedule: string; ics: string; book: string; verify: string; resend: string };
}

type Sheet = 'move' | 'cancel' | null;
type Tone = 'success' | 'warning' | 'neutral' | 'accent';

const PILL: Record<Tone, string> = {
    success: 'bg-success-soft text-success',
    warning: 'bg-warning-soft text-warning',
    accent: 'bg-accent-soft text-accent',
    neutral: 'bg-surface-3 text-fg-2',
};

/** A patient's own visit, opened with the private link: a ticket, then what they can do with it. */
export default function Visit({ clinic, visit: first, today, rules, links }: Props) {
    const t = useT();
    const locale = useLocale();
    const [visit, setVisit] = useState(first);
    const [sheet, setSheet] = useState<Sheet>(null);
    const lastSheet = useRef<Sheet>(null);
    const [picked, setPicked] = useState<{ date: string; slot: FreeSlot } | null>(null);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState<string | null>(null);
    const [version, setVersion] = useState(0);
    const [notice, setNotice] = useState<string | null>(null);
    const [lapsed, setLapsed] = useState(false);
    const waiting = visit.verification !== null && visit.status === 'pending';
    const cancelled = visit.status === 'cancelled';
    const over = cancelled || visit.isPast || visit.status === 'completed' || visit.status === 'no_show';

    if (sheet) {
        lastSheet.current = sheet;
    }

    const status = ((): { label: string; tone: Tone } => {
        if (cancelled) {
            return { label: t('Cancelled'), tone: 'neutral' };
        }

        if (visit.status === 'no_show') {
            return { label: t('Did not come'), tone: 'neutral' };
        }

        if (visit.isPast || visit.status === 'completed') {
            return { label: t('Past visit'), tone: 'neutral' };
        }

        if (waiting) {
            return { label: t('Waiting for verification'), tone: 'warning' };
        }

        return visit.status === 'pending' ? { label: t('Waiting for confirmation'), tone: 'warning' } : { label: t('Confirmed'), tone: 'success' };
    })();

    const close = () => {
        setSheet(null);
        setPicked(null);
        setMessage(null);
    };

    const act = async (url: string, body?: Record<string, unknown>) => {
        setBusy(true);
        setMessage(null);
        const reply = await call<{ visit: PublicVisit }>('POST', url, body);
        setBusy(false);

        if (reply.ok && reply.data) {
            setVisit(reply.data.visit);
            setSheet(null);
            setPicked(null);
            setNotice(reply.data.visit.status === 'cancelled' ? t('Your visit is cancelled.') : reply.data.visit.status === 'pending' ? t('Moved. The clinic will confirm the new time.') : t('Your visit was moved.'));

            return;
        }

        setMessage(reply.data?.message ?? t('Something went wrong. Please try again.'));

        if (reply.data?.refresh) {
            setPicked(null);
            setVersion((current) => current + 1);
        }
    };

    const phone = clinic.phone?.replace(/\s+/g, '');
    const address = [clinic.address, clinic.city].filter(Boolean).join(', ');
    const initials = (visit.doctor?.name ?? '')
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((word) => word[0])
        .join('');
    const shownSheet = sheet ?? lastSheet.current;

    return (
        <div className="flex flex-col gap-6" data-book-hero>
            <Head title={t('Your visit at :clinic', { clinic: clinic.name })}>
                <meta head-key="robots" name="robots" content="noindex, nofollow" />
            </Head>

            <Reveal index={0}>
                <div className="flex flex-col gap-1">
                    <p className="text-[0.9375rem] font-medium text-fg-3">{clinic.name}</p>
                    <h1 className="text-[2rem] leading-[1.08] font-bold tracking-[-0.02em] text-balance text-fg sm:text-[2.5rem]">{t('Your visit')}</h1>
                </div>
            </Reveal>

            {notice && <StatusBanner text={notice} />}

            <Reveal index={1}>
                <section aria-label={t('Your visit')} className={cn('overflow-hidden rounded-3xl bg-surface shadow-card', over && 'opacity-90')}>
                    <div className="flex flex-col gap-5 p-5 sm:p-6">
                        <div className="flex items-start justify-between gap-3">
                            <div className="min-w-0">
                                <h2 className={cn('text-[1.25rem] leading-tight font-semibold tracking-[-0.01em] text-balance text-fg', cancelled && 'line-through decoration-fg-3')}>{visit.serviceName}</h2>
                                <p className="mt-0.5 text-[0.875rem] text-fg-2">{priceText(t, locale, visit.price, false, clinic.currency)}</p>
                            </div>
                            <span className={cn('inline-flex h-8 shrink-0 items-center rounded-full px-3 text-[0.8125rem] font-semibold', PILL[status.tone])}>{status.label}</span>
                        </div>

                        <div className={cn('flex flex-col gap-1', cancelled && 'text-fg-3')}>
                            <span className="text-[0.8125rem] font-medium text-fg-3">{longDate(visit.date, locale)}</span>
                            <div className="flex items-baseline gap-2">
                                <span className={cn('text-[2.75rem] leading-none font-bold tracking-[-0.03em] tabular-nums', cancelled ? 'text-fg-3 line-through' : 'text-fg')}>{visit.time}</span>
                                <span className="text-[1.125rem] font-medium text-fg-3 tabular-nums">– {visit.endTime}</span>
                            </div>
                        </div>

                        {visit.doctor && (
                            <div className="flex items-center gap-3">
                                <span aria-hidden="true" className="flex size-11 shrink-0 items-center justify-center rounded-full bg-accent-soft text-[0.9375rem] font-semibold text-accent">{initials}</span>
                                <div className="flex min-w-0 flex-col">
                                    <span className="truncate text-[1rem] font-semibold text-fg">{visit.doctor.name}</span>
                                    {visit.doctor.specialty && <span className="truncate text-[0.8125rem] text-fg-3">{visit.doctor.specialty}</span>}
                                </div>
                            </div>
                        )}

                        {visit.status === 'pending' && !over && !waiting && <p className="text-[0.875rem] text-fg-2">{t('Waiting for the clinic to confirm.')}</p>}
                    </div>

                    {waiting && visit.verification && (
                        <div className="px-5 pb-5 sm:px-6 sm:pb-6">
                            <VerificationPanel
                                verification={visit.verification}
                                verifyUrl={links.verify}
                                resendUrl={links.resend}
                                bookUrl={links.book}
                                onChange={(next: PublicVisit) => setVisit(next)}
                                onExpired={() => {
                                    setLapsed(true);
                                    setVisit((current) => ({ ...current, status: 'cancelled', verification: null }));
                                }}
                            />
                        </div>
                    )}

                    {(address || phone) && (
                        <div className="flex flex-col border-t border-separator">
                            {address && (
                                <a href={`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent([clinic.name, address].join(' '))}`} target="_blank" rel="noopener noreferrer" className={cn(rowClass, 'px-5 sm:px-6')}>
                                    <MapPin className="size-5 shrink-0 text-fg-3" aria-hidden="true" />
                                    <span className="min-w-0 flex-1 text-[0.9375rem] text-fg">{address}</span>
                                    <ChevronRight className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                                </a>
                            )}
                            {phone && (
                                <a href={`tel:${phone}`} className={cn(rowClass, 'px-5 sm:px-6', address && 'border-t border-separator')}>
                                    <Phone className="size-5 shrink-0 text-fg-3" aria-hidden="true" />
                                    <span className="min-w-0 flex-1 text-[0.9375rem] text-fg tabular-nums">{clinic.phone}</span>
                                    <ChevronRight className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                                </a>
                            )}
                        </div>
                    )}
                </section>
            </Reveal>

            <Reveal index={2}>
                <div className="flex flex-col gap-3">
                    {!over && !waiting && (
                        <ul className="overflow-hidden rounded-3xl bg-surface shadow-card">
                            <li>
                                <a href={links.ics} className={cn(rowClass, 'px-5')}>
                                    <CalendarPlus className="size-5 shrink-0 text-accent" aria-hidden="true" />
                                    <span className="flex-1 text-[1rem] font-medium text-fg">{t('Add to calendar')}</span>
                                    <ChevronRight className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                                </a>
                            </li>
                            {visit.canChange && (
                                <>
                                    <li className="border-t border-separator">
                                        <button type="button" onClick={() => setSheet('move')} className={cn(rowClass, 'w-full px-5 text-left')}>
                                            <CalendarClock className="size-5 shrink-0 text-accent" aria-hidden="true" />
                                            <span className="flex-1 text-[1rem] font-medium text-fg">{t('Reschedule')}</span>
                                            <ChevronRight className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                                        </button>
                                    </li>
                                    <li className="border-t border-separator">
                                        <button type="button" onClick={() => setSheet('cancel')} className={cn(rowClass, 'w-full px-5 text-left')}>
                                            <XCircle className="size-5 shrink-0 text-danger" aria-hidden="true" />
                                            <span className="flex-1 text-[1rem] font-medium text-danger">{t('Cancel visit')}</span>
                                        </button>
                                    </li>
                                </>
                            )}
                        </ul>
                    )}

                    {!over && !waiting && !visit.canChange && (
                        <p className="px-2 text-[0.875rem] text-pretty text-fg-2">
                            {t('It is too close to the visit to change it online. Please call the clinic.')}
                            {phone && (
                                <>
                                    {' '}
                                    <a href={`tel:${phone}`} className="font-semibold whitespace-nowrap text-accent">{clinic.phone}</a>
                                </>
                            )}
                        </p>
                    )}

                    {over && (
                        <>
                            <p className="px-2 text-[0.9375rem] text-pretty text-fg-2">{lapsed ? t('The code was not entered in time, so the booking was cancelled.') : cancelled ? t('This visit was cancelled.') : t('This visit is over.')}</p>
                            <a href={links.book} className="pressable sheen flex h-14 w-full items-center justify-center rounded-full bg-accent text-[1.0625rem] font-semibold text-accent-fg">{t('Book another visit')}</a>
                        </>
                    )}
                </div>
            </Reveal>

            <BookingSheet open={sheet !== null} onClose={close} label={shownSheet === 'cancel' ? t('Cancel this visit?') : t('Reschedule')}>
                {shownSheet === 'move' && (
                    <div className="flex flex-col gap-5">
                        <h2 className="text-[1.5rem] leading-tight font-bold tracking-[-0.02em] text-fg">{t('Choose another time')}</h2>
                        {message && <Notice tone="danger">{message}</Notice>}
                        <DayTimes
                            url={(from, to) => `${links.availability}?from=${from}&to=${to}`}
                            version={version}
                            today={today}
                            lastDate={addDays(today, rules.daysAhead)}
                            showDoctor={false}
                            selected={picked ? { date: picked.date, time: picked.slot.time } : null}
                            onPick={(date, slot) => {
                                setMessage(null);
                                setPicked({ date, slot });
                            }}
                            onUnavailable={setMessage}
                        />
                        {picked && startsWithinHours(clinic.timezone, picked.date, picked.slot.time, rules.cancelNoticeHours) && (
                            <Notice tone="warning">{t('You will not be able to change this booking online after that. To change it again, please call us.')}</Notice>
                        )}
                        <button
                            type="button"
                            disabled={!picked || busy}
                            aria-busy={busy}
                            onClick={() => picked && act(links.reschedule, { date: picked.date, time: picked.slot.time })}
                            className="pressable sheen relative flex h-14 w-full items-center justify-center rounded-full bg-accent text-[1.0625rem] font-semibold text-accent-fg disabled:opacity-40"
                        >
                            <span className={cn('transition-opacity duration-150', busy && 'opacity-0')}>
                                {picked ? `${t('Reschedule')} · ${picked.slot.time}` : t('Choose another time')}
                            </span>
                            {busy && <Spinner className="absolute" />}
                        </button>
                    </div>
                )}
                {shownSheet === 'cancel' && (
                    <div className="flex flex-col gap-5">
                        <div className="flex flex-col gap-1.5">
                            <h2 className="text-[1.5rem] leading-tight font-bold tracking-[-0.02em] text-fg">{t('Cancel this visit?')}</h2>
                            <p className="text-[0.9375rem] text-pretty text-fg-2">
                                {visit.serviceName} · {longDate(visit.date, locale)}, {visit.time}
                            </p>
                            <p className="text-[0.875rem] text-pretty text-fg-3">{t('The time is freed for other patients.')}</p>
                        </div>
                        {message && <Notice tone="danger">{message}</Notice>}
                        <div className="flex flex-col gap-2">
                            <button type="button" onClick={close} data-autofocus className="pressable sheen h-14 w-full rounded-full bg-accent text-[1.0625rem] font-semibold text-accent-fg">{t('Keep visit')}</button>
                            <button
                                type="button"
                                disabled={busy}
                                aria-busy={busy}
                                onClick={() => act(links.cancel)}
                                className="pressable relative flex h-12 w-full items-center justify-center rounded-full bg-danger-soft text-[1rem] font-semibold text-danger disabled:opacity-60"
                            >
                                <span className={cn('transition-opacity duration-150', busy && 'opacity-0')}>{t('Cancel visit')}</span>
                                {busy && <Spinner className="absolute" />}
                            </button>
                        </div>
                    </div>
                )}
            </BookingSheet>
        </div>
    );
}

const rowClass = 'pressable flex min-h-14 items-center gap-3 py-3 [@media(hover:hover)and(pointer:fine)]:hover:bg-surface-2';

/** A calm banner for the result of a change: a check that draws itself, no confetti. */
function StatusBanner({ text }: { text: ReactNode }) {
    const [drawn, setDrawn] = useState(false);

    useEffect(() => {
        const frame = window.requestAnimationFrame(() => setDrawn(true));

        return () => window.cancelAnimationFrame(frame);
    }, []);

    return (
        <div role="status" className={cn('flex items-center gap-3 rounded-2xl bg-success-soft px-4 py-3.5 transition-[opacity,transform] duration-300 ease-(--ease-out) motion-reduce:transition-opacity', drawn ? 'translate-y-0 opacity-100' : '-translate-y-1 opacity-0')}>
            <svg viewBox="0 0 24 24" className="size-6 shrink-0 text-success" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                <circle cx="12" cy="12" r="10" pathLength={1} strokeDasharray={1} strokeDashoffset={drawn ? 0 : 1} style={{ transition: 'stroke-dashoffset 400ms var(--ease-out)' }} className="motion-reduce:!transition-none" />
                <path d="M7.5 12.5 L10.5 15.5 L16.5 9" pathLength={1} strokeDasharray={1} strokeDashoffset={drawn ? 0 : 1} style={{ transition: 'stroke-dashoffset 360ms var(--ease-out) 140ms' }} className="motion-reduce:!transition-none" />
            </svg>
            <p className="text-[0.9375rem] font-medium text-fg">{text}</p>
        </div>
    );
}
