import { Head } from '@inertiajs/react';
import { CalendarPlus, ChevronDown, Copy, Check, ExternalLink, MapPin, Phone, SearchX } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { BookingSheet } from '@/Components/book/BookingSheet';
import { CategoryChips, DoctorFilter, DoctorResults, SearchBar } from '@/Components/book/Browse';
import { TurnstileWidget } from '@/Components/book/TurnstileWidget';
import { VerificationPanel } from '@/Components/book/VerificationPanel';
import { Field, Reveal, prefersReducedMotion } from '@/Components/book/kit';
import { ServiceRow, type Hints } from '@/Components/book/ServiceRow';
import { Notice } from '@/Components/clinic/shared';
import { Spinner } from '@/Components/ui/Spinner';
import { call, matches, newKey, openStatus, priceText, shortDate, type FreeSlot, type PublicClinic, type PublicDoctor, type PublicService, type PublicVisit } from '@/lib/book';
import { cn } from '@/lib/cn';
import { useDebouncedSearch } from '@/lib/search';
import { WEEKDAYS, longDate } from '@/lib/clinic';
import { useLocale, useT } from '@/lib/i18n';

interface Props {
    clinic: PublicClinic;
    services: PublicService[];
    doctors: PublicDoctor[];
    rules: { daysAhead: number; confirmation: 'auto' | 'manual'; cancelNoticeHours: number };
    today: string;
    formToken: string;
    turnstile: { siteKey: string | null };
    links: { availability: string; nextFree: string; store: string; terms: string; privacy: string };
}

type Done = { visit: PublicVisit; manageUrl: string; icsUrl: string; needsConfirmation: boolean; awaitingVerification: boolean; links: { verify: string; resend: string } };
type Details = { name: string; phone: string; email: string; note: string; consent: boolean; website: string };
type Picked = { service: PublicService; doctorId: number | null; date: string; slot: FreeSlot };

const LANGUAGE_NAMES: Record<string, string> = { ka: 'ქართული georgian', en: 'english ინგლისური', ru: 'russian რუსული', de: 'german გერმანული', tr: 'turkish თურქული' };

/** The doctor words a search looks through. */
const doctorWords = (doctor: PublicDoctor): string[] => [doctor.name, doctor.specialty ?? '', ...doctor.languages.map((code) => LANGUAGE_NAMES[code] ?? code)];

/**
 * The public booking page: a hero with live facts, a search, category chips, services as inset groups that open in
 * place to doctor, day and time, an action bar once a time is chosen, and a sheet for the patient's details.
 */
export default function Show({ clinic, services, doctors, rules, today, formToken, turnstile, links }: Props) {
    const t = useT();
    const locale = useLocale();
    const [openService, setOpenService] = useState<number | null>(null);
    const [picked, setPicked] = useState<Picked | null>(null);
    const lastPicked = useRef<Picked | null>(null);
    const [sheet, setSheet] = useState(false);
    const [details, setDetails] = useState<Details>({ name: '', phone: '', email: '', note: '', consent: false, website: '' });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [message, setMessage] = useState<string | null>(null);
    const [version, setVersion] = useState(0);
    const [sending, setSending] = useState(false);
    const [done, setDone] = useState<Done | null>(null);
    const [hints, setHints] = useState<Record<number, Hints | 'loading' | 'failed'>>({});
    const search = useDebouncedSearch();
    const query = search.applied;
    const setQuery = search.commit;
    const [doctorFilter, setDoctorFilter] = useState<PublicDoctor | null>(null);
    const [activeCategory, setActiveCategory] = useState<string | null>(null);
    const [hoursOpen, setHoursOpen] = useState(false);
    const key = useRef(newKey());
    const [captchaToken, setCaptchaToken] = useState<string | null>(null);
    const [captchaReset, setCaptchaReset] = useState(0);
    const chipsBar = useRef<HTMLDivElement>(null);
    const [stuck, setStuck] = useState(false);

    if (picked) {
        lastPicked.current = picked;
    }

    const price = (value: number | null, from: boolean) => priceText(t, locale, value, from, clinic.currency);

    // The "next free" hints of a service load when it is opened, and again after a refusal.
    useEffect(() => {
        if (openService === null) {
            return;
        }

        const id = openService;
        setHints((current) => ({ ...current, [id]: 'loading' }));
        call<Hints>('GET', `${links.nextFree}?service_id=${id}`).then((reply) => setHints((current) => ({ ...current, [id]: reply.ok && reply.data ? reply.data : 'failed' })));
    }, [openService, version, links.nextFree]);

    const offeringDoctors = useMemo(() => doctors.filter((doctor) => services.some((service) => service.offers.some((offer) => offer.doctorId === doctor.id))), [doctors, services]);

    const searching = query.trim() !== '' || doctorFilter !== null;

    const doctorHits = useMemo(() => (query.trim() === '' ? [] : doctors.filter((doctor) => matches(query, ...doctorWords(doctor)))), [doctors, query]);

    const visible = useMemo(
        () =>
            services.filter((service) => {
                const people = service.offers.map((offer) => doctors.find((one) => one.id === offer.doctorId)).filter((one): one is PublicDoctor => Boolean(one));

                if (doctorFilter && !service.offers.some((offer) => offer.doctorId === doctorFilter.id)) {
                    return false;
                }

                return matches(query, service.name, service.includes.join(' '), service.description, service.category, ...people.flatMap(doctorWords));
            }),
        [services, doctors, query, doctorFilter],
    );

    const grouped = useMemo(() => {
        const groups = new Map<string, PublicService[]>();

        for (const one of visible) {
            groups.set(one.category ?? '', [...(groups.get(one.category ?? '') ?? []), one]);
        }

        return [...groups.entries()].map(([category, list], index) => ({ id: `cat-${index}`, category, list }));
    }, [visible]);

    const chips = useMemo(() => {
        const all = new Map<string, number>();

        for (const one of services) {
            all.set(one.category ?? '', (all.get(one.category ?? '') ?? 0) + 1);
        }

        return [...all.keys()].map((category, index) => ({ id: `cat-${index}`, label: category }));
    }, [services]);

    // A service that the filter hides closes with it.
    useEffect(() => {
        if (openService !== null && !visible.some((service) => service.id === openService)) {
            setOpenService(null);
        }
    }, [visible, openService]);

    // Scroll-spy for the chips, and the border of the sticky bar.
    useEffect(() => {
        let frame = 0;

        const read = () => {
            const bar = chipsBar.current;

            if (!bar) {
                return;
            }

            const line = bar.getBoundingClientRect().bottom + 24;
            let current: string | null = null;

            for (const chip of chips) {
                const section = document.getElementById(chip.id);

                if (section && section.getBoundingClientRect().top <= line) {
                    current = chip.id;
                }
            }

            setActiveCategory(current ?? chips[0]?.id ?? null);
            setStuck(bar.getBoundingClientRect().top <= (parseFloat(getComputedStyle(bar).top) || 0) + 1);
        };
        const onScroll = () => {
            window.cancelAnimationFrame(frame);
            frame = window.requestAnimationFrame(read);
        };

        read();
        window.addEventListener('scroll', onScroll, { passive: true });
        window.addEventListener('resize', onScroll);

        return () => {
            window.cancelAnimationFrame(frame);
            window.removeEventListener('scroll', onScroll);
            window.removeEventListener('resize', onScroll);
        };
    }, [chips, searching]);

    const jumpTo = (id: string) => {
        setActiveCategory(id);
        document.getElementById(id)?.scrollIntoView({ behavior: prefersReducedMotion() ? 'auto' : 'smooth', block: 'start' });
    };

    const toggleService = (service: PublicService) => setOpenService(openService === service.id ? null : service.id);

    const closeSheet = () => {
        setSheet(false);
        setErrors({});

        if (done) {
            // A finished booking: start fresh, and the taken time disappears from the lists.
            setDone(null);
            setPicked(null);
            setOpenService(null);
            setVersion((current) => current + 1);
            key.current = newKey();
        }
    };

    const submit = async (event: FormEvent) => {
        event.preventDefault();

        if (!picked || sending || (turnstile.siteKey !== null && captchaToken === null)) {
            return;
        }

        const missing: Record<string, string> = {};

        if (!details.name.trim()) {
            missing.name = t('Please enter your name.');
        }

        if (!details.phone.trim()) {
            missing.phone = t('Please enter your mobile number.');
        }

        if (!details.consent) {
            missing.consent = t('Please agree to continue.');
        }

        if (Object.keys(missing).length > 0) {
            setErrors(missing);

            return;
        }

        setSending(true);
        setErrors({});
        setMessage(null);

        const reply = await call<Done>('POST', links.store, {
            service_id: picked.service.id,
            doctor_id: picked.doctorId,
            date: picked.date,
            time: picked.slot.time,
            name: details.name,
            phone: details.phone,
            email: details.email || null,
            note: details.note || null,
            consent: details.consent,
            website: details.website,
            form_token: formToken,
            idempotency_key: key.current,
            ...(turnstile.siteKey !== null ? { cf_turnstile_response: captchaToken } : {}),
        });

        setSending(false);

        if (reply.ok && reply.data) {
            setDone(reply.data);

            return;
        }

        // A check works once: a failed send needs a new one.
        setCaptchaReset((current) => current + 1);

        if (reply.status === 422 && reply.data?.errors) {
            setErrors(Object.fromEntries(Object.entries(reply.data.errors).map(([field, list]) => [field, list[0]])));
            setMessage(reply.data.errors.form_token?.[0] ?? reply.data.errors.idempotency_key?.[0] ?? null);

            return;
        }

        const text = reply.data?.message ?? t('Something went wrong. Please try again.');

        if (reply.data?.refresh) {
            // The time was taken, or something changed: back to the lists with fresh times.
            setPicked(null);
            setSheet(false);
            setVersion((current) => current + 1);

            if (reply.data.reason === 'service_gone') {
                setOpenService(null);
            }
        }

        setMessage(text);
    };

    const set = <K extends keyof Details>(field: K, value: Details[K]) => setDetails((current) => ({ ...current, [field]: value }));
    const description = [clinic.name, clinic.address, clinic.city].filter(Boolean).join(', ');
    const jsonLd = JSON.stringify({ '@context': 'https://schema.org', '@type': clinic.businessType === 'appointments' ? 'LocalBusiness' : 'MedicalBusiness', name: clinic.name, telephone: clinic.phone ?? undefined, address: clinic.address ? { '@type': 'PostalAddress', streetAddress: clinic.address, addressLocality: clinic.city ?? undefined } : undefined, url: clinic.url }).replaceAll('<', '\\u003c');
    const shown = picked ?? lastPicked.current;
    const shownOffer = shown?.service.offers.find((entry) => entry.doctorId === shown.slot.doctorId);
    const shownPrice = shown ? (shownOffer ? price(shownOffer.price, shownOffer.priceFrom) : price(shown.service.price, shown.service.priceFrom)) : '';
    const shownWas = shown ? (shownOffer ? shownOffer.wasPrice : shown.service.wasPrice) : null;
    const resultCount = searching ? visible.length + (doctorFilter ? 0 : doctorHits.length) : null;
    const address = [clinic.address, clinic.city].filter(Boolean).join(', ');

    return (
        <div className={cn('flex flex-col gap-6', shown && 'pb-28')}>
            <Head title={t(':clinic: book a visit online', { clinic: clinic.name })}>
                <meta head-key="description" name="description" content={t('Choose a service and a doctor, pick a free time and book online. :place', { place: description })} />
                <meta head-key="og:title" property="og:title" content={clinic.name} />
                <meta head-key="og:description" property="og:description" content={t('Book a visit online. :place', { place: description })} />
                <meta head-key="og:type" property="og:type" content="website" />
                <meta head-key="og:url" property="og:url" content={clinic.url} />
                <script head-key="ld" type="application/ld+json">{jsonLd}</script>
            </Head>

            <section className="flex flex-col gap-5" data-book-hero>
                <div className="flex flex-col gap-2">
                    <Reveal index={0}>
                        <h1 className="text-[2rem] leading-[1.08] font-bold tracking-[-0.02em] text-balance text-fg sm:text-[2.5rem]">{clinic.name}</h1>
                    </Reveal>
                    <Reveal index={1}>
                        <p className="text-[1.0625rem] text-pretty text-fg-2">{t('Book a visit in under a minute')}</p>
                    </Reveal>
                </div>
                <Reveal index={2}>
                    <div className="overflow-hidden rounded-3xl bg-surface shadow-card">
                        {clinic.hours.length > 0 && (
                            <>
                                <StatusRow clinic={clinic} open={hoursOpen} onToggle={() => setHoursOpen((current) => !current)} />
                                <div id="clinic-hours" data-open={hoursOpen} inert={!hoursOpen} className="grid grid-rows-[0fr] opacity-0 transition-[grid-template-rows,opacity] duration-[160ms] ease-(--ease-out) data-[open=true]:grid-rows-[1fr] data-[open=true]:opacity-100 data-[open=true]:duration-[240ms] motion-reduce:transition-opacity motion-reduce:duration-[120ms]">
                                    <div className="min-h-0 overflow-hidden">
                                        <HoursTable clinic={clinic} />
                                    </div>
                                </div>
                            </>
                        )}
                        {clinic.phone && (
                            <a href={`tel:${clinic.phone.replace(/\s+/g, '')}`} className={factRow}>
                                <Phone className="size-[1.125rem] shrink-0 text-fg-3" aria-hidden="true" />
                                <span className="min-w-0 flex-1 tabular-nums">{clinic.phone}</span>
                            </a>
                        )}
                        {address && (
                            <a href={`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent([clinic.name, address].join(' '))}`} target="_blank" rel="noopener noreferrer" className={factRow}>
                                <MapPin className="size-[1.125rem] shrink-0 text-fg-3" aria-hidden="true" />
                                <span className="min-w-0 flex-1 text-pretty">{address}</span>
                                <ExternalLink className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                            </a>
                        )}
                    </div>
                </Reveal>
                {services.length > 0 && (
                <Reveal index={3}>
                    <SearchBar value={search.typed} onChange={search.type} onSubmit={() => search.commit()} count={resultCount} />
                </Reveal>
                )}
                {offeringDoctors.length > 1 && (
                    <Reveal index={4}>
                        <div className="mt-3">
                            <DoctorFilter doctors={offeringDoctors} active={doctorFilter?.id ?? null} onPick={setDoctorFilter} />
                        </div>
                    </Reveal>
                )}
            </section>

            {message && !sheet && <Notice tone="danger">{message}</Notice>}

            {!searching && chips.length > 1 && (
                <div
                    ref={chipsBar}
                    data-stuck={stuck}
                    className="material sticky top-[calc(3.5rem+var(--safe-top))] z-30 -mx-4 border-b border-transparent transition-[border-color] duration-200 data-[stuck=true]:border-separator sm:mx-0 sm:rounded-2xl sm:border sm:data-[stuck=true]:shadow-[0_8px_24px_-12px_rgb(16_20_28/0.18)]"
                >
                    <CategoryChips categories={chips.map((chip) => ({ ...chip, label: chip.label || t('Services') }))} active={activeCategory} onPick={jumpTo} />
                </div>
            )}

            <div className="flex flex-col gap-8" role="region" aria-label={t('Services')}>
                {services.length === 0 && (
                    <div className="flex flex-col gap-1.5 rounded-3xl bg-surface p-6 text-center shadow-card">
                        <h2 className="text-[1.25rem] font-semibold text-fg">{t('Booking opens soon')}</h2>
                        <p className="text-[0.9375rem] text-pretty text-fg-2">
                            {t('There is nothing to book online right now.')}
                            {clinic.phone ? ` ${t('Call :phone.', { phone: clinic.phone })}` : ''}
                        </p>
                    </div>
                )}

                {query.trim() !== '' && !doctorFilter && doctorHits.length > 0 && (
                    <DoctorResults
                        doctors={doctorHits}
                        onPick={(doctor) => {
                            setDoctorFilter(doctor);
                            setQuery('');
                        }}
                    />
                )}

                {searching && visible.length === 0 && doctorHits.length === 0 && (
                    <div className="flex flex-col items-center gap-3 rounded-3xl bg-surface px-6 py-10 text-center shadow-card">
                        <SearchX className="size-8 text-fg-3" aria-hidden="true" />
                        <p className="text-[1rem] font-semibold text-pretty text-fg">{t('Nothing found for “:query”', { query: query.trim() || (doctorFilter?.name ?? '') })}</p>
                        <button type="button" onClick={() => { setQuery(''); setDoctorFilter(null); }} className="pressable h-11 rounded-full bg-surface-2 px-5 text-[0.9375rem] font-semibold text-fg">
                            {t('Clear')}
                        </button>
                    </div>
                )}

                {grouped.map(({ id, category, list }) => (
                    <section key={id} id={id} aria-labelledby={`${id}-title`} className="scroll-mt-[calc(8.5rem+var(--safe-top))]">
                        {(category !== '' || grouped.length > 1) && (
                            <h2 id={`${id}-title`} className="mb-2 px-1 text-[1.25rem] font-semibold tracking-[-0.01em] text-fg">{category || t('Services')}</h2>
                        )}
                        <ul className="overflow-hidden rounded-3xl bg-surface shadow-card">
                            {list.map((service) => (
                                <ServiceRow
                                    key={service.id}
                                    service={service}
                                    open={openService === service.id}
                                    onToggle={() => toggleService(service)}
                                    doctors={doctors}
                                    hints={hints[service.id]}
                                    clinic={clinic}
                                    today={today}
                                    daysAhead={rules.daysAhead}
                                    version={version}
                                    availabilityUrl={links.availability}
                                    preferredDoctor={doctorFilter?.id ?? null}
                                    selected={picked && picked.service.id === service.id ? { doctorId: picked.doctorId, date: picked.date, time: picked.slot.time } : null}
                                    onPick={(doctorId, date, slot) => {
                                        setMessage(null);
                                        setPicked({ service, doctorId, date, slot });
                                    }}
                                    onUnavailable={setMessage}
                                />
                            ))}
                        </ul>
                    </section>
                ))}
            </div>

            {services.length > 0 && (
            <div
                data-shown={picked !== null && !sheet}
                inert={picked === null || sheet}
                className={cn(
                    'material fixed inset-x-0 bottom-0 z-50 border-t border-separator pt-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] transition-[translate] duration-[280ms] ease-(--ease-drawer)',
                    'translate-y-full data-[shown=true]:translate-y-0 sm:translate-y-[calc(100%+2rem)]',
                    'sm:inset-x-auto sm:bottom-6 sm:left-1/2 sm:w-[min(36rem,calc(100%-3rem))] sm:-translate-x-1/2 sm:rounded-full sm:border sm:py-2.5 sm:pb-2.5 sm:shadow-[var(--shadow-raised)]',
                    'motion-reduce:translate-y-0 motion-reduce:opacity-0 motion-reduce:transition-opacity motion-reduce:duration-[120ms] motion-reduce:data-[shown=true]:opacity-100',
                )}
            >
                <div className="mx-auto flex max-w-[45rem] items-center gap-3 px-4 sm:px-3 sm:pl-6">
                    <div className="flex min-w-0 flex-1 flex-col">
                        <span className="truncate text-[1rem] leading-tight font-semibold text-fg tabular-nums">{shown ? `${shortDate(shown.date, locale)} · ${shown.slot.time}` : ''}</span>
                        <span className="truncate text-[0.8125rem] text-fg-3">{shown ? [shown.slot.doctorName, shown.service.name].join(' · ') : ''}</span>
                    </div>
                    <button type="button" onClick={() => setSheet(true)} className="pressable sheen h-12 shrink-0 rounded-full bg-accent px-7 text-[1rem] font-semibold text-accent-fg [@media(hover:hover)and(pointer:fine)]:hover:bg-accent-hover">
                        {t('Continue')}
                    </button>
                </div>
            </div>
            )}

            <BookingSheet open={sheet} onClose={closeSheet} label={done ? t('Your visit is booked') : t('Your details')}>
                {done ? (
                    <Confirmation done={done} clinic={clinic} onClose={closeSheet} />
                ) : (
                    shown && (
                        <form onSubmit={submit} noValidate className="flex flex-col gap-5" aria-label={t('Your details')}>
                            <h2 className="text-[1.5rem] leading-tight font-bold tracking-[-0.02em] text-fg">{t('Your details')}</h2>
                            <div className="flex items-start gap-3 rounded-2xl bg-surface-2 p-4">
                                <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                                    <p className="text-[1rem] font-semibold text-fg">{shown.service.name}</p>
                                    {shown.service.includes.length > 0 && <p className="text-[0.8125rem] text-pretty text-fg-3">{t('Includes: :services', { services: shown.service.includes.join(', ') })}</p>}
                                    <p className="text-[0.875rem] text-fg-2">{shown.slot.doctorName}</p>
                                    <p className="text-[0.875rem] text-fg-2 tabular-nums">{longDate(shown.date, locale)} · {shown.slot.time}–{shown.slot.endTime}</p>
                                </div>
                                <div className="flex shrink-0 flex-col items-end gap-1">
                                    <span className="text-[0.9375rem] font-semibold text-fg tabular-nums">{shownPrice}</span>
                                    {shownWas !== null && <s className="text-[0.8125rem] text-fg-3 tabular-nums">{price(shownWas, false)}</s>}
                                    <button type="button" onClick={closeSheet} className="text-[0.8125rem] font-semibold text-accent underline-offset-2 hover:underline">{t('Change')}</button>
                                </div>
                            </div>

                            {message && <Notice tone="danger">{message}</Notice>}

                            <Field label={t('Your name')} error={errors.name}>
                                {(props) => <input {...props} value={details.name} onChange={(event) => set('name', event.target.value)} autoComplete="name" autoCapitalize="words" maxLength={120} required className={cn(props.className, 'h-[3.25rem]')} />}
                            </Field>
                            <Field label={t('Mobile number')} error={errors.phone}>
                                {(props) => <input {...props} value={details.phone} onChange={(event) => set('phone', event.target.value)} type="tel" inputMode="tel" autoComplete="tel" placeholder="555 12 34 56" required className={cn(props.className, 'h-[3.25rem]')} />}
                            </Field>
                            <Field label={t('Email (optional)')} error={errors.email} hint={t('We email you a confirmation and a link to change the visit.')}>
                                {(props) => <input {...props} value={details.email} onChange={(event) => set('email', event.target.value)} type="email" inputMode="email" autoComplete="email" autoCapitalize="none" maxLength={160} className={cn(props.className, 'h-[3.25rem]')} />}
                            </Field>
                            <Field label={t('Note for the clinic (optional)')} error={errors.note}>
                                {(props) => <textarea {...props} value={details.note} onChange={(event) => set('note', event.target.value)} maxLength={100} rows={3} className={cn(props.className, 'resize-none py-3')} />}
                            </Field>
                            {/* Honeypot: people never see it; bots fill it. */}
                            <div aria-hidden="true" className="absolute -left-[9999px] h-0 w-0 overflow-hidden">
                                <label>
                                    Website
                                    <input type="text" name="website" tabIndex={-1} autoComplete="off" value={details.website} onChange={(event) => set('website', event.target.value)} />
                                </label>
                            </div>
                            <div className="flex flex-col gap-1.5">
                                <label className="flex items-start gap-3 text-[0.875rem] text-fg-2">
                                    <input type="checkbox" checked={details.consent} onChange={(event) => set('consent', event.target.checked)} className="mt-0.5 size-5 shrink-0 accent-(--accent)" />
                                    <span>
                                        {t('I agree that the clinic uses my details to arrange this visit.')}{' '}
                                        <a href={links.terms} target="_blank" rel="noopener noreferrer" className="text-accent underline underline-offset-2">{t('Terms')}</a>
                                        {' · '}
                                        <a href={links.privacy} target="_blank" rel="noopener noreferrer" className="text-accent underline underline-offset-2">{t('Privacy')}</a>
                                    </span>
                                </label>
                                {errors.consent && <p className="px-1 text-[0.8125rem] text-danger" role="alert">{errors.consent}</p>}
                                {clinic.businessType === 'clinic' && <p className="pl-8 text-[0.8125rem] text-fg-3">{t('After the visit, the clinic keeps the service, date and doctor in your history. You can ask it to delete this at any time.')}</p>}
                            </div>
                            {turnstile.siteKey !== null && <TurnstileWidget siteKey={turnstile.siteKey} onToken={setCaptchaToken} resetKey={captchaReset} />}
                            <p className="text-[0.8125rem] text-fg-3">{rules.confirmation === 'manual' ? t('The clinic confirms your visit after you send this.') : t('Your visit is confirmed at once.')}</p>
                            <button type="submit" disabled={sending || (turnstile.siteKey !== null && captchaToken === null)} aria-busy={sending} className="pressable sheen relative flex h-14 w-full items-center justify-center rounded-full bg-accent text-[1.0625rem] font-semibold text-accent-fg disabled:opacity-70">
                                <span className={cn('transition-opacity duration-150', sending && 'opacity-0')}>{rules.confirmation === 'manual' ? t('Send booking request') : t('Confirm booking')}</span>
                                {sending && (
                                    <span className="absolute inset-0 flex items-center justify-center gap-2.5">
                                        <Spinner />
                                        {t('Checking the time…')}
                                    </span>
                                )}
                            </button>
                            <p className="sr-only" role="status" aria-live="polite">{sending ? t('Checking that the time is still free and booking it. Please wait.') : ''}</p>
                        </form>
                    )
                )}
            </BookingSheet>
        </div>
    );
}

const factRow = 'flex min-h-12 w-full items-center gap-3 border-t border-separator px-4 py-3 text-left text-[0.9375rem] font-medium text-fg transition-[background-color] duration-150 first:border-t-0 [@media(hover:hover)and(pointer:fine)]:hover:bg-surface-2';

/** "Open now · until 19:00" or "Closed · opens Mon 10:00", from the opening hours and the clinic's own clock; it opens the week's hours. */
function StatusRow({ clinic, open, onToggle }: { clinic: PublicClinic; open: boolean; onToggle: () => void }) {
    const t = useT();
    const locale = useLocale();
    const [status, setStatus] = useState<ReturnType<typeof openStatus> | null>(null);

    useEffect(() => {
        const read = () => setStatus(openStatus(clinic.hours, clinic.timezone));

        read();
        const timer = window.setInterval(read, 60_000);

        return () => window.clearInterval(timer);
    }, [clinic.hours, clinic.timezone]);

    const name = !status || status.open || status.weekday === null ? '' : WEEKDAYS[locale === 'ka' ? 'ka' : 'en'][status.weekday - 1].slice(0, 3);
    const text = !status
        ? t('Hours')
        : status.open
          ? t('Open now · until :time', { time: status.until })
          : status.weekday === null || status.time === null
            ? t('Closed')
            : status.today
              ? t('Closed · opens :time', { time: status.time })
              : t('Closed · opens :day :time', { day: name, time: status.time });

    return (
        <button type="button" aria-expanded={open} aria-controls="clinic-hours" onClick={onToggle} className={factRow}>
            <span className="flex size-[1.125rem] shrink-0 items-center justify-center" aria-hidden="true">
                <span className={cn('size-2.5 rounded-full', status?.open ? 'bg-success shadow-[0_0_0_3px_var(--success-soft)]' : 'bg-fg-3')} />
            </span>
            <span className="min-w-0 flex-1 tabular-nums">{text}</span>
            <span className="text-[0.8125rem] font-normal text-fg-3">{t('Hours')}</span>
            <ChevronDown className={cn('size-4 shrink-0 text-fg-3 transition-[rotate] duration-200 ease-(--ease-out) motion-reduce:transition-none', open && 'rotate-180')} aria-hidden="true" />
        </button>
    );
}

function HoursTable({ clinic }: { clinic: PublicClinic }) {
    const t = useT();
    const locale = useLocale();
    const names = WEEKDAYS[locale === 'ka' ? 'ka' : 'en'];

    return (
        <dl className="grid grid-cols-[auto_1fr] gap-x-6 gap-y-1.5 border-t border-separator bg-surface-2/60 px-4 py-3 pl-11 text-[0.875rem]">
            {names.map((name, index) => {
                const ranges = clinic.hours
                    .filter((row) => row.weekday === index + 1)
                    .sort((a, b) => a.start.localeCompare(b.start))
                    .map((row) => `${row.start}–${row.end}`)
                    .join(', ');

                return (
                    <div key={name} className="col-span-2 grid grid-cols-subgrid">
                        <dt className="text-fg-2">{name}</dt>
                        <dd className="text-right font-medium text-fg tabular-nums">{ranges || t('closed')}</dd>
                    </div>
                );
            })}
        </dl>
    );
}

/** The sheet after a booking: a check that draws itself, the summary and the links. */
function Confirmation({ done, clinic, onClose }: { done: Done; clinic: PublicClinic; onClose: () => void }) {
    const t = useT();
    const locale = useLocale();
    const [copied, setCopied] = useState(false);
    const [drawn, setDrawn] = useState(false);
    const [visit, setVisit] = useState(done.visit);
    const waiting = visit.verification !== null && visit.status === 'pending';
    const needsConfirmation = visit.status === 'pending' && !waiting;

    useEffect(() => {
        const frame = window.requestAnimationFrame(() => setDrawn(true));

        return () => window.cancelAnimationFrame(frame);
    }, []);

    const copy = async () => {
        await navigator.clipboard?.writeText(done.manageUrl).catch(() => undefined);
        setCopied(true);
        window.setTimeout(() => setCopied(false), 1800);
    };

    return (
        <section className="flex flex-col items-center gap-5 pt-2 text-center" aria-live="polite">
            {!waiting && <svg viewBox="0 0 64 64" className={cn('size-16 text-success transition-transform duration-300 ease-(--ease-out)', drawn ? 'scale-100' : 'scale-90')} fill="none" stroke="currentColor" strokeWidth="3.5" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                <circle cx="32" cy="32" r="28" pathLength={1} strokeDasharray={1} strokeDashoffset={drawn ? 0 : 1} style={{ transition: 'stroke-dashoffset 400ms var(--ease-out)' }} className="motion-reduce:!transition-none" />
                <path d="M20 33 L28.5 41.5 L44.5 24" pathLength={1} strokeDasharray={1} strokeDashoffset={drawn ? 0 : 1} style={{ transition: 'stroke-dashoffset 400ms var(--ease-out) 160ms' }} className="motion-reduce:!transition-none" />
            </svg>}
            <div className="flex flex-col gap-1">
                <h2 className="text-[1.75rem] leading-tight font-bold tracking-[-0.02em] text-fg">{waiting ? t('One more step') : needsConfirmation ? t('Request sent') : t('You’re booked')}</h2>
                <p className="text-[0.9375rem] text-pretty text-fg-2">{waiting ? t('Your time is held for :minutes minutes. Enter the code to finish booking.', { minutes: visit.verification?.minutes ?? 5 }) : needsConfirmation ? t('The clinic will confirm your visit soon. Keep the link below to see or change it.') : t('We look forward to seeing you.')}</p>
            </div>
            <dl className="grid w-full gap-3 rounded-2xl bg-surface-2 p-4 text-left text-[0.9375rem]">
                <Row label={t('Service')}>{visit.serviceName}</Row>
                <Row label={t('Doctor')}>{visit.doctor?.name}</Row>
                <Row label={t('When')}>{longDate(visit.date, locale)}, {visit.time}–{visit.endTime}</Row>
                <Row label={t('Price')}>{priceText(t, locale, visit.price, false, clinic.currency)}</Row>
                <Row label={t('Where')}>{[clinic.name, clinic.address, clinic.city].filter(Boolean).join(', ')}</Row>
            </dl>
            {waiting && visit.verification && (
                <VerificationPanel verification={visit.verification} verifyUrl={done.links.verify} resendUrl={done.links.resend} bookUrl={clinic.url} onChange={(next: PublicVisit) => setVisit(next)} />
            )}
            {!waiting && (<>
            <div className="flex w-full flex-col gap-2">
                <a href={done.icsUrl} className={actionClass}><CalendarPlus className="size-5" aria-hidden="true" />{t('Add to calendar')}</a>
                <a href={done.manageUrl} className={actionClass}><ExternalLink className="size-5" aria-hidden="true" />{t('Manage your visit')}</a>
                <button type="button" onClick={copy} className={cn(actionClass, 'text-fg-2')}>
                    {copied ? <Check className="size-5" aria-hidden="true" /> : <Copy className="size-5" aria-hidden="true" />}
                    {copied ? t('Copied') : t('Copy link')}
                </button>
            </div>
            <p className="text-[0.75rem] text-fg-3">{t('Your link to see, move or cancel the visit. Keep it private.')}</p>
            </>)}
            <button type="button" onClick={onClose} data-autofocus className="pressable h-12 w-full rounded-full bg-accent text-[1rem] font-semibold text-accent-fg">{t('Done')}</button>
        </section>
    );
}

const actionClass = 'pressable flex h-12 w-full items-center justify-center gap-2 rounded-2xl bg-surface-2 text-[0.9375rem] font-semibold text-fg';

function Row({ label, children }: { label: string; children: ReactNode }) {
    return children ? (
        <div className="flex flex-col">
            <dt className="text-[0.75rem] text-fg-3">{label}</dt>
            <dd className="text-fg">{children}</dd>
        </div>
    ) : null;
}
