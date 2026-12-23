import { Head, router, usePoll } from '@inertiajs/react';
import { Check, ExternalLink, History, Laptop, Rocket, Smartphone, X } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { AddressField, tidyAddress, useAddressAvailability } from '@/Components/clinic/AddressField';
import { ClinicPreview, type PreviewPatch } from '@/Components/clinic/studio/ClinicPreview';
import { ColorStep, DesignControls, Fact, SectionsStep, TypeShapeStep, WordsStep } from '@/Components/clinic/studio/Controls';
import { STUDIO_UPDATE_ROUTE, type ClinicLook, type StudioProps, type StudioValues } from '@/Components/clinic/studio/types';
import { Button } from '@/Components/ui/Button';
import { SegmentedControl } from '@/Components/ui/SegmentedControl';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { xsrfToken } from '@/lib/realtime';

type StepId = 'design' | 'colors' | 'type' | 'words' | 'sections' | 'publish';

const STEPS: { id: StepId; title: string; lead: string }[] = [
    { id: 'design', title: 'Design', lead: 'Pick the design closest to your clinic. Every later step changes it further.' },
    { id: 'colors', title: 'Colors', lead: 'A background, a text color and one accent.' },
    { id: 'type', title: 'Type and shape', lead: 'The fonts, their size, the corners and whether the page opens light or dark.' },
    { id: 'words', title: 'Words', lead: 'The headline, the line under it, a few words about the clinic and the button.' },
    { id: 'sections', title: 'Sections', lead: 'Choose which parts of the page are shown.' },
    { id: 'publish', title: 'Publish', lead: 'Save your changes and put the website online.' },
];

const DRAFT_DELAY = 1200;

/** Keeps the editor's unsaved changes on the server (keepalive: it still arrives while the tab closes). */
function sendDraft(data: StudioValues | null, keepalive = false): Promise<Response> {
    return fetch(route(data ? 'clinic-website.draft.save' : 'clinic-website.draft.discard'), {
        method: data ? 'POST' : 'DELETE',
        keepalive,
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrfToken() },
        body: data ? JSON.stringify(data) : undefined,
    });
}

const STATUS_TEXT: Record<string, string> = {
    draft: 'Not published yet',
    publishing: 'Publishing…',
    live: 'Live',
    failed: 'Last publish failed',
    offline: 'Offline',
};

/**
 * The clinic website editor, in its own tab: the real page fills the screen and follows each change as the owner works
 * through the steps. Changes are kept as a draft a moment after they are made, and go online only on Save.
 */
export default function ClinicStudio(props: StudioProps) {
    const t = useT();
    const locale = useLocale();
    const { website, designs, options, limits, canManage, previewUrl, clinic } = props;
    const exists = website.exists;
    const [step, setStep] = useState(0);
    const [device, setDevice] = useState<'computer' | 'phone'>(() => (window.matchMedia('(min-width: 1024px)').matches ? 'computer' : 'phone'));
    const [values, setValues] = useState<StudioValues>(props.values);
    const [baseline, setBaseline] = useState<StudioValues>(props.saved);
    const [processing, setProcessing] = useState(false);
    const [justSaved, setJustSaved] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [restored, setRestored] = useState<string | null>(null);
    const [draftState, setDraftState] = useState<'idle' | 'saving' | 'saved'>('idle');

    // The server's copy changed (after a save or a publish): the editor follows it.
    useEffect(() => setBaseline(props.saved), [props.saved]);

    const valuesJson = JSON.stringify(values);
    const dirty = valuesJson !== JSON.stringify(baseline);
    const latest = useRef({ values, json: valuesJson, dirty });
    latest.current = { values, json: valuesJson, dirty };

    // What the server holds as the draft (null: none), so nothing is sent twice.
    const sent = useRef<string | null>(null);

    useEffect(() => {
        if (exists && website.draftSavedAt && JSON.stringify(props.values) !== JSON.stringify(props.saved)) {
            sent.current = JSON.stringify(props.values);
            setRestored(website.draftSavedAt);
        }
        // Once, on opening.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const syncDraft = (keepalive = false) => {
        if (!exists || !canManage) {
            return;
        }

        const { values: data, json, dirty: isDirty } = latest.current;

        if (isDirty && sent.current !== json) {
            sent.current = json;
            setDraftState('saving');
            sendDraft(data, keepalive)
                .then((response) => setDraftState(response.ok ? 'saved' : 'idle'))
                .catch(() => {
                    sent.current = null;
                    setDraftState('idle');
                });
        } else if (!isDirty && sent.current !== null) {
            sent.current = null;
            setDraftState('idle');
            sendDraft(null, keepalive).catch(() => undefined);
        }
    };

    useEffect(() => {
        if (processing) {
            return;
        }

        const timer = window.setTimeout(() => syncDraft(), DRAFT_DELAY);

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [valuesJson, dirty, processing]);

    useEffect(() => {
        const flush = () => document.visibilityState === 'hidden' && syncDraft(true);
        const onPageHide = () => syncDraft(true);
        document.addEventListener('visibilitychange', flush);
        window.addEventListener('pagehide', onPageHide);

        return () => {
            document.removeEventListener('visibilitychange', flush);
            window.removeEventListener('pagehide', onPageHide);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => {
        if (!dirty || draftState === 'saved') {
            return;
        }

        const warn = (event: BeforeUnloadEvent) => {
            syncDraft(true);
            event.preventDefault();
        };
        window.addEventListener('beforeunload', warn);

        return () => window.removeEventListener('beforeunload', warn);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [dirty, draftState]);

    useEffect(() => {
        if (sent.current !== valuesJson && draftState === 'saved') {
            setDraftState('idle');
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [valuesJson]);

    const change = (patch: Partial<StudioValues>) => {
        setJustSaved(false);
        setValues((current) => ({ ...current, ...patch }));
    };
    const setLook = (patch: Partial<ClinicLook>) => change({ look: { ...values.look, ...patch } });

    const discardDraft = () => {
        sent.current = null;
        setDraftState('idle');
        setRestored(null);
        setValues(baseline);
        sendDraft(null).catch(() => undefined);
    };

    const publishing = website.status === 'publishing';
    const { start, stop } = usePoll(2500, { only: ['website'] }, { autoStart: false });

    useEffect(() => {
        if (publishing) {
            start();
        } else {
            stop();
        }
    }, [publishing, start, stop]);

    const finished = (extra?: () => void) => ({
        preserveScroll: true,
        preserveState: true,
        onStart: () => {
            setProcessing(true);
            setErrors({});
        },
        onFinish: () => setProcessing(false),
        onError: (bag: Record<string, string>) => setErrors(bag),
        onSuccess: () => {
            setBaseline(latest.current.values);
            sent.current = null;
            setDraftState('idle');
            setRestored(null);
            setJustSaved(true);
            extra?.();
        },
    });

    const save = () => router.put(route(STUDIO_UPDATE_ROUTE), values, finished());

    const [address, setAddress] = useState(() => tidyAddress(website.subdomain ?? props.suggestion ?? clinic.name));
    const name = address.replace(/^-+|-+$/g, '');
    const { availability, alternatives } = useAddressAvailability(name, false);

    const deploy = () => router.post(route('clinic-website.publish'), { subdomain: name, ...values }, finished());

    const close = () => {
        if (window.opener) {
            window.close();
        } else {
            router.visit(route('clinic-website.index'));
        }
    };

    const patch: PreviewPatch = useMemo(() => ({ look: values.look, words: values.words, sections: values.sections }), [values.look, values.words, values.sections]);
    const design = designs.find((item) => item.value === values.template) ?? designs[0];
    const current = STEPS[step];
    const siteUrl = website.url ?? '';
    const live = website.isPublic && !publishing;

    return (
        <div className="fixed inset-0 flex flex-col bg-canvas text-fg">
            <Head title={t('Customize your website')} />

            <header className="flex h-14 shrink-0 items-center gap-2 border-b border-separator bg-surface px-2 sm:gap-3 sm:px-4">
                <button type="button" onClick={close} className="pressable flex size-11 shrink-0 items-center justify-center rounded-full text-fg-2 hover:bg-surface-2 hover:text-fg" aria-label={t('Close the editor')} title={t('Close the editor')}>
                    <X className="size-5" />
                </button>
                <div className="min-w-0 flex-1">
                    <p className="truncate text-callout font-semibold">{t('Customize your website')}</p>
                    <p className="truncate text-caption text-fg-3">{siteUrl ? siteUrl.replace(/^https?:\/\//, '') : clinic.name}</p>
                </div>

                <SegmentedControl
                    label={t('Preview')}
                    value={device}
                    onChange={setDevice}
                    className="hidden sm:flex"
                    options={[
                        { value: 'computer', label: <Laptop className="size-4" />, ariaLabel: t('Computer') },
                        { value: 'phone', label: <Smartphone className="size-4" />, ariaLabel: t('Phone') },
                    ]}
                />

                {live && siteUrl && (
                    <a href={siteUrl} target="_blank" rel="noopener" className="pressable hidden h-11 items-center gap-1.5 rounded-lg px-3 text-footnote font-semibold text-fg-2 hover:bg-surface-2 hover:text-fg md:inline-flex">
                        <ExternalLink className="size-4" />
                        {t('Open the website')}
                    </a>
                )}

                {exists && dirty && (
                    <span className="hidden text-caption text-fg-3 lg:block" aria-live="polite">
                        {draftState === 'saved' ? t('Draft kept') : draftState === 'saving' ? t('Keeping a draft…') : t('Not saved')}
                    </span>
                )}

                {exists && canManage && (
                    <Button size="sm" variant={dirty ? 'primary' : 'secondary'} disabled={!dirty} loading={processing} icon={dirty ? undefined : <Check className="size-4" />} onClick={save}>
                        {dirty ? t('Save') : t('Saved')}
                    </Button>
                )}
            </header>

            <div className="flex min-h-0 flex-1 flex-col lg:flex-row">
                <aside className="order-2 flex min-h-0 flex-1 flex-col border-separator bg-surface lg:order-1 lg:w-[26rem] lg:flex-none lg:border-r">
                    <nav aria-label={t('Steps')} className="shrink-0 border-b border-separator px-5 pt-3 pb-2 sm:px-6">
                        <ol className="flex gap-1.5">
                            {STEPS.map((item, index) => (
                                <li key={item.id} className="min-w-0 flex-1">
                                    <button type="button" onClick={() => setStep(index)} aria-current={index === step ? 'step' : undefined} aria-label={`${index + 1}. ${t(item.title)}`} title={t(item.title)} className="group flex h-6 w-full items-center outline-offset-2">
                                        <span className={cn('h-1 w-full rounded-full transition-colors duration-200', index <= step ? 'bg-accent' : 'bg-surface-3 group-hover:bg-fg/20')} />
                                    </button>
                                </li>
                            ))}
                        </ol>
                    </nav>

                    {restored && dirty && (
                        <div className="flex shrink-0 items-start gap-3 border-b border-separator bg-accent-soft px-5 py-3 sm:px-6">
                            <History className="mt-0.5 size-4 shrink-0 text-accent" />
                            <p className="min-w-0 flex-1 text-footnote text-pretty text-fg">{t('Your unsaved changes from :time are back. Save them, or start again from the saved website.', { time: draftTime(restored, locale) })}</p>
                            <button type="button" onClick={discardDraft} className="pressable -my-1 min-h-11 shrink-0 rounded-lg px-2 text-footnote font-semibold text-accent hover:bg-accent/10">
                                {t('Discard')}
                            </button>
                        </div>
                    )}

                    <div className="scroll-area min-h-0 flex-1 overflow-y-auto px-5 pt-5 pb-8 sm:px-6">
                        <div key={current.id} className="enter-fade flex flex-col gap-5">
                            <div className="flex flex-col gap-1.5">
                                <p className="text-footnote text-fg-3 tabular-nums">{t('Step :step of :total', { step: step + 1, total: STEPS.length })}</p>
                                <h1 className="text-title text-balance">{t(current.title)}</h1>
                                <p className="text-callout text-pretty text-fg-2">{t(current.lead)}</p>
                            </div>

                            {current.id === 'design' && <DesignControls designs={designs} value={values.template} onChange={(template) => change({ template })} />}
                            {current.id === 'colors' && <ColorStep look={values.look} defaults={design.defaults} accents={options.accents} onChange={setLook} />}
                            {current.id === 'type' && <TypeShapeStep look={values.look} defaults={design.defaults} options={options} onChange={setLook} />}
                            {current.id === 'words' && (
                                <WordsStep
                                    words={values.words}
                                    limits={limits}
                                    clinicName={clinic.name}
                                    defaultTagline={clinic.defaultTagline ?? null}
                                    errors={{ headline: errors['words.headline'], tagline: errors['words.tagline'], about: errors['words.about'], ctaLabel: errors['words.ctaLabel'] }}
                                    onChange={(key, value) => change({ words: { ...values.words, [key]: value } })}
                                />
                            )}
                            {current.id === 'sections' && <SectionsStep sections={values.sections} onChange={(key, value) => change({ sections: { ...values.sections, [key]: value } })} />}
                            {current.id === 'publish' && (
                                <div className="flex flex-col gap-5">
                                    <dl className="flex flex-col divide-y divide-separator rounded-xl bg-surface-2">
                                        <Fact label={t('Design')}>{t(design.label)}</Fact>
                                        <Fact label={t('Status')}>
                                            {exists ? t(STATUS_TEXT[website.status ?? 'draft']) : t('Not published yet')}
                                            {exists && (
                                                <span className={cn('block text-footnote font-normal', dirty ? 'text-warning' : 'text-fg-3')}>
                                                    {dirty ? t('Unsaved changes') : live ? t('Everything is online') : t('Saved')}
                                                </span>
                                            )}
                                        </Fact>
                                        {siteUrl && (
                                            <Fact label={t('Address')}>
                                                <span className="break-all">{siteUrl.replace(/^https?:\/\//, '')}</span>
                                            </Fact>
                                        )}
                                    </dl>

                                    {website.status === 'failed' && website.error && <p className="rounded-xl bg-danger-soft px-4 py-3 text-footnote text-pretty text-danger">{website.error}</p>}

                                    {justSaved && !dirty && (
                                        <div className="flex flex-col gap-2 rounded-xl bg-success-soft px-4 py-3" role="status">
                                            <p className="flex items-center gap-2 text-callout font-semibold text-success">
                                                <Check className="size-4" strokeWidth={3} />
                                                {live || publishing ? t('Saved and online') : t('Saved')}
                                            </p>
                                            {live && siteUrl && (
                                                <a href={siteUrl} target="_blank" rel="noopener" className="pressable inline-flex h-11 items-center gap-1.5 self-start rounded-lg bg-surface px-3.5 text-footnote font-semibold text-fg shadow-[inset_0_0_0_1px_var(--line)]">
                                                    <ExternalLink className="size-4" />
                                                    {t('Open site')}
                                                </a>
                                            )}
                                        </div>
                                    )}

                                    {!canManage ? (
                                        <p className="text-footnote text-fg-3">{t('Only the owner can change the website.')}</p>
                                    ) : exists ? (
                                        <>
                                            <Button size="lg" fullWidth loading={processing || publishing} disabled={!dirty} onClick={save}>
                                                {website.isPublic ? t('Save and publish') : t('Save')}
                                            </Button>
                                            <p className="text-footnote text-pretty text-fg-3">{t('Services, prices and doctors on the website follow your calendar by themselves.')}</p>
                                            {live && siteUrl && !justSaved && (
                                                <a href={siteUrl} target="_blank" rel="noopener" className="pressable flex h-11 items-center justify-center gap-2 rounded-xl bg-surface-2 text-footnote font-semibold hover:bg-surface-3">
                                                    <ExternalLink className="size-4" />
                                                    {t('Open site')}
                                                </a>
                                            )}
                                        </>
                                    ) : (
                                        <div className="flex flex-col gap-3">
                                            <AddressField
                                                value={address}
                                                onChange={setAddress}
                                                suffix={props.host ? (props.host.pattern.split('{name}')[1] ?? '') : ''}
                                                showSuffix={props.host?.key === 'netlify'}
                                                availability={availability}
                                                alternatives={alternatives}
                                                error={errors.subdomain}
                                            />
                                            <Button size="lg" fullWidth loading={processing} disabled={name.length < 3 || availability === 'taken'} icon={<Rocket className="size-4.5" />} onClick={deploy}>
                                                {t('Deploy website')}
                                            </Button>
                                            <p className="text-footnote text-pretty text-fg-3">{t('People book right on your website, and booking links in chats lead there. Services, prices and doctors follow your calendar by themselves.')}</p>
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>
                    </div>

                    <footer className="flex shrink-0 items-center gap-2 border-t border-separator px-4 py-3 pb-[max(0.75rem,var(--safe-bottom))] sm:px-6">
                        <Button variant="ghost" disabled={step === 0} onClick={() => setStep(step - 1)}>
                            {t('Back')}
                        </Button>
                        <span className="flex-1" />
                        {step < STEPS.length - 1 && <Button onClick={() => setStep(step + 1)}>{t('Next: :step', { step: t(STEPS[step + 1].title) })}</Button>}
                    </footer>
                </aside>

                <main className="order-1 flex h-[42dvh] shrink-0 flex-col bg-surface-2 p-3 sm:p-5 lg:order-2 lg:h-auto lg:min-w-0 lg:flex-1 lg:p-8">
                    <ClinicPreview baseUrl={previewUrl} template={values.template} patch={patch} stateInUrl={!exists} device={device} />
                </main>
            </div>
        </div>
    );
}

/**
 * The time a draft was kept, in the page's language (the server sends an ISO timestamp).
 */
function draftTime(iso: string, locale: string): string {
    const date = new Date(iso);

    return Number.isNaN(date.getTime()) ? iso : date.toLocaleString(locale, { day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' });
}
