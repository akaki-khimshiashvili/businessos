import { Link, router, usePage, usePoll } from '@inertiajs/react';
import { CopyCheck, Globe, Plus, Sparkles, Trash2, TriangleAlert } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { Button, LinkButton } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import { TextArea } from '@/Components/ui/TextArea';
import { TextField } from '@/Components/ui/TextField';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import { useIsResponder } from '@/lib/shop';

type DraftService = {
    name: string;
    category: string | null;
    price: string;
    price_from: boolean;
    description: string | null;
    /** Where the AI found it and the words that show it (only on drafted rows). */
    source?: 'website' | 'facebook' | 'instagram' | 'several';
    evidence?: string;
    /** The service or note the business already has that this repeats. */
    same_as?: string | null;
};

interface Draft {
    status: 'reading' | 'ready' | 'failed' | 'applied' | 'dismissed';
    error: string | null;
    sources: { provider: string; name: string | null; posts: number }[];
    summary: string | null;
    city: string | null;
    address: string | null;
    phone: string | null;
    aiIntro: string | null;
    services: DraftService[];
    /** For an AI responder the drafted services are in here too, with where they were found. */
    knowledge: { title: string; body: string; same_as?: string | null; source?: DraftService['source']; evidence?: string }[];
    faq: { question: string; answer: string }[];
}

interface Props {
    connections: { provider: string; name: string; isDemo: boolean }[];
    draft: Draft | null;
    websiteUrl: string | null;
    fetches: { left: number; limit: number };
    current: { city: string | null; address: string | null; phone: string | null; aiIntro: string | null };
    currency: string;
    canManage: boolean;
}

type Row<T> = T & { include: boolean };

/** Everything starts ticked, except what the business already has. */
const withInclude = <T extends object>(items: T[]): Row<T>[] => items.map((item) => ({ ...item, include: !('same_as' in item && item.same_as) }));

/** The AI's draft of the business's details, read from its Instagram, Facebook and website. Nothing is saved until the owner saves. */
export default function ProfileImport({ connections, draft, websiteUrl, fetches, current, currency, canManage }: Props) {
    const t = useT();
    const isResponder = useIsResponder();
    const usedUp = fetches.left === 0;
    const reading = draft?.status === 'reading';
    const { start, stop } = usePoll(3000, { only: ['draft'] }, { autoStart: false });

    useEffect(() => {
        if (reading) {
            start();
        } else {
            stop();
        }

        return stop;
    }, [reading, start, stop]);

    return (
        <Page narrow>
            <PageHeader
                back={{ href: route('knowledge.index'), label: t('AI knowledge') }}
                title={t('Fill my business from my accounts')}
                subtitle={isResponder ? t('The AI reads your Instagram, Facebook and website and drafts what it should know. You check it before anything is saved.') : t('The AI reads your Instagram, Facebook and website and drafts your services and what it should know. You check it before anything is saved.')}
            />

            <div className="flex flex-col gap-6">
                {canManage && <WebsiteCard websiteUrl={websiteUrl} busy={reading} usedUp={usedUp} />}

                {canManage && !reading && (
                    <p className="text-footnote text-fg-3 tabular-nums">{t(':left of :limit fetches left this month', { left: fetches.left, limit: fetches.limit })}</p>
                )}

                {draft === null && (
                    <Start connected={connections.length > 0} hasWebsite={websiteUrl !== null} canManage={canManage} usedUp={usedUp} />
                )}
                {reading && <Reading />}
                {draft?.status === 'failed' && <Failed error={draft.error} canManage={canManage} usedUp={usedUp} />}
                {draft?.status === 'ready' && <Review key={draft.sources.map((source) => source.provider).join() + draft.summary} draft={draft} current={current} currency={currency} canManage={canManage} />}
            </div>
        </Page>
    );
}

function WebsiteCard({ websiteUrl, busy, usedUp }: { websiteUrl: string | null; busy: boolean; usedUp: boolean }) {
    const t = useT();
    const [value, setValue] = useState(websiteUrl ?? '');
    const [saving, setSaving] = useState(false);
    const error = usePage().props.errors?.website_url;
    const submit = (read: boolean, url = value) =>
        router.put(route('profile-import.website'), { website_url: url, read }, { preserveScroll: true, onStart: () => setSaving(true), onFinish: () => setSaving(false) });

    return (
        <section className="flex flex-col gap-3 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            <div className="flex items-center gap-2">
                <Globe className="size-5 text-accent" aria-hidden="true" />
                <h2 className="text-headline text-fg">{t('Your website')}</h2>
            </div>
            <p className="text-footnote text-fg-2">{t('The AI also reads a few pages of your website (about, services, prices, contacts). The assistant may point customers to this address when it helps.')}</p>
            <TextField label={t('Website address')} type="url" inputMode="url" placeholder="https://" value={value} onChange={(event) => setValue(event.target.value)} error={error} maxLength={255} />
            <div className="flex flex-wrap gap-2">
                <Button size="sm" loading={saving} disabled={busy || usedUp || value.trim() === ''} onClick={() => submit(true)}>
                    {t('Save and read it')}
                </Button>
                <Button size="sm" variant="secondary" disabled={busy || saving || value === (websiteUrl ?? '')} onClick={() => submit(false)}>
                    {t('Save address')}
                </Button>
                {websiteUrl !== null && (
                    <Button
                        size="sm"
                        variant="ghost"
                        disabled={busy || saving}
                        onClick={() => {
                            setValue('');
                            submit(false, '');
                        }}
                    >
                        {t('Remove')}
                    </Button>
                )}
            </div>
        </section>
    );
}

function Start({ connected, hasWebsite, canManage, usedUp }: { connected: boolean; hasWebsite: boolean; canManage: boolean; usedUp: boolean }) {
    const t = useT();
    const isResponder = useIsResponder();
    const [starting, setStarting] = useState(false);

    return (
        <EmptyState
            icon={<Sparkles />}
            title={connected || hasWebsite ? t('Ready to read your accounts') : t('Connect an account first')}
            description={
                connected || hasWebsite
                    ? t('The AI drafts your details from what is public on your accounts. You review everything before it is saved.')
                    : isResponder
                      ? t('Connect your Instagram or Facebook, or enter your website above, and the AI drafts what it should know for you to check.')
                      : t('Connect your Instagram or Facebook, or enter your website above, and the AI drafts your services and answers for you to check.')
            }
            action={
                canManage && (
                    <div className="flex flex-wrap justify-center gap-2">
                        {(connected || hasWebsite) && (
                            <Button loading={starting} disabled={usedUp} onClick={() => router.post(route('profile-import.start'), {}, { onStart: () => setStarting(true), onFinish: () => setStarting(false) })}>
                                {t('Read my accounts')}
                            </Button>
                        )}
                        {!connected && (
                            <LinkButton href={route('settings.channels')} variant="secondary">
                                {t('Connected accounts')}
                            </LinkButton>
                        )}
                    </div>
                )
            }
        />
    );
}

function Reading() {
    const t = useT();

    return (
        <section className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6" aria-live="polite" aria-busy="true">
            <p className="text-headline text-fg">{t('Reading your accounts. This takes a minute.')}</p>
            {[0, 1, 2, 3].map((index) => (
                <div key={index} className="flex animate-pulse flex-col gap-2" aria-hidden="true">
                    <div className="h-4 w-1/3 rounded bg-surface-2" />
                    <div className="h-10 rounded-lg bg-surface-2" />
                </div>
            ))}
        </section>
    );
}

function Failed({ error, canManage, usedUp }: { error: string | null; canManage: boolean; usedUp: boolean }) {
    const t = useT();
    const [starting, setStarting] = useState(false);

    return (
        <section className="flex flex-col gap-3 rounded-xl bg-danger-soft p-5 sm:p-6" role="alert">
            <p className="flex items-center gap-2 text-headline text-danger">
                <TriangleAlert className="size-5" aria-hidden="true" />
                {t('We could not read your accounts')}
            </p>
            {error && <p className="text-callout text-fg-2">{t(error)}</p>}
            {canManage && (
                <div>
                    <Button loading={starting} disabled={usedUp} onClick={() => router.post(route('profile-import.start'), {}, { onStart: () => setStarting(true), onFinish: () => setStarting(false) })}>
                        {t('Try again')}
                    </Button>
                </div>
            )}
        </section>
    );
}

function Review({ draft, current, currency, canManage }: { draft: Draft; current: Props['current']; currency: string; canManage: boolean }) {
    const t = useT();
    const { shop } = usePage().props;
    const isResponder = useIsResponder();
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const [summary, setSummary] = useState({ include: draft.summary !== null, text: draft.summary ?? '' });
    const [contact, setContact] = useState({ include: true, city: draft.city ?? '', address: draft.address ?? '', phone: draft.phone ?? '' });
    const [services, setServices] = useState<Row<DraftService>[]>(() => withInclude(draft.services));
    const [knowledge, setKnowledge] = useState(() => withInclude(draft.knowledge));
    const [faq, setFaq] = useState(() => withInclude(draft.faq));
    const [intro, setIntro] = useState({ include: false, text: '' });
    const [saving, setSaving] = useState(false);

    const update = <T,>(rows: Row<T>[], set: (rows: Row<T>[]) => void, index: number, patch: Partial<Row<T>>) => set(rows.map((row, at) => (at === index ? { ...row, ...patch } : row)));
    const remove = <T,>(rows: Row<T>[], set: (rows: Row<T>[]) => void, index: number) => set(rows.filter((_, at) => at !== index));

    const save = () =>
        router.post(
            route('profile-import.apply'),
            {
                summary_include: summary.include,
                summary: summary.text,
                contact_include: contact.include,
                city: contact.city,
                address: contact.address,
                phone: contact.phone,
                ai_intro_include: intro.include,
                ai_intro: intro.text,
                services,
                knowledge,
                faq,
            },
            { preserveScroll: true, onStart: () => setSaving(true), onFinish: () => setSaving(false) },
        );

    const sourceLine = draft.sources
        .map((source) => (source.provider === 'website' ? t(':count website pages', { count: source.posts }) : `${source.provider === 'instagram' ? 'Instagram' : 'Facebook'}: ${t(':count posts', { count: source.posts })}`))
        .join(' · ');
    const filled = [current.city && t('city'), current.address && t('address'), current.phone && t('phone')].filter(Boolean).join(', ');

    return (
        <div className="flex flex-col gap-6">
            <section className="flex flex-col gap-1 rounded-xl bg-warning-soft p-4 sm:p-5">
                <p className="flex items-center gap-2 text-callout font-semibold text-fg">
                    <TriangleAlert className="size-4.5 text-warning" aria-hidden="true" />
                    {t('Nothing is saved until you press Save.')}
                </p>
                <p className="text-footnote text-fg-2">{t('The AI can be wrong. Please check prices, opening hours and addresses, and untick or delete anything that is not right.')}</p>
                {sourceLine !== '' && <p className="text-footnote text-fg-3">{t('Read from')}: {sourceLine}</p>}
            </section>

            <Section title={t('Summary')} include={summary.include} onInclude={(include) => setSummary({ ...summary, include })} hint={t('Saved as the knowledge entry “About the business”.')}>
                <TextArea label={t('What your business does')} rows={4} value={summary.text} onChange={(event) => setSummary({ ...summary, text: event.target.value })} error={errors.summary} />
            </Section>

            <Section
                title={t('Contact')}
                include={contact.include}
                onInclude={(include) => setContact({ ...contact, include })}
                hint={filled !== '' ? t('Already filled in and kept as they are: :fields.', { fields: filled }) : undefined}
            >
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <TextField label={t('City')} value={contact.city} onChange={(event) => setContact({ ...contact, city: event.target.value })} error={errors.city} />
                    <TextField label={t('Address')} value={contact.address} onChange={(event) => setContact({ ...contact, address: event.target.value })} error={errors.address} />
                    <TextField label={t('Phone')} value={contact.phone} onChange={(event) => setContact({ ...contact, phone: event.target.value })} error={errors.phone} />
                </div>
            </Section>

            {!isResponder && (
            <ListSection title={t('Services')} count={services.length} onAdd={() => setServices([...services, { include: true, name: '', category: null, price: '', price_from: false, description: null }])} addLabel={t('Add service')}>
                {services.map((service, index) => (
                    <Item key={index} sameAs={service.same_as} include={service.include} onInclude={(include) => update(services, setServices, index, { include })} onRemove={() => remove(services, setServices, index)}>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <TextField label={t('Name')} value={service.name} onChange={(event) => update(services, setServices, index, { name: event.target.value })} error={errors[`services.${index}.name`]} />
                            <TextField label={t('Category')} value={service.category ?? ''} onChange={(event) => update(services, setServices, index, { category: event.target.value })} />
                            <TextField
                                label={t('Price')}
                                inputMode="decimal"
                                prefix={currency}
                                value={service.price}
                                onChange={(event) => update(services, setServices, index, { price: event.target.value })}
                                error={errors[`services.${index}.price`]}
                            />
                            <label className="flex min-h-11 items-center gap-2 self-end text-callout text-fg">
                                <input type="checkbox" className="size-5 accent-[var(--accent)]" checked={service.price_from} onChange={(event) => update(services, setServices, index, { price_from: event.target.checked })} />
                                {t('Price starts from')}
                            </label>
                        </div>
                        <TextArea label={t('Description')} rows={2} maxLength={1000} value={service.description ?? ''} onChange={(event) => update(services, setServices, index, { description: event.target.value })} />
                        <Evidence source={service.source} evidence={service.evidence} />
                    </Item>
                ))}
            </ListSection>
            )}

            <ListSection title={t('What the AI should know')} count={knowledge.length} onAdd={() => setKnowledge([...knowledge, { include: true, title: '', body: '' }])} addLabel={t('Add')}>
                {knowledge.map((entry, index) => (
                    <Item key={index} sameAs={entry.same_as} include={entry.include} onInclude={(include) => update(knowledge, setKnowledge, index, { include })} onRemove={() => remove(knowledge, setKnowledge, index)}>
                        <TextField label={t('Title')} value={entry.title} onChange={(event) => update(knowledge, setKnowledge, index, { title: event.target.value })} error={errors[`knowledge.${index}.title`]} />
                        <TextArea label={t('Text')} rows={3} value={entry.body} onChange={(event) => update(knowledge, setKnowledge, index, { body: event.target.value })} error={errors[`knowledge.${index}.body`]} />
                        <Evidence source={entry.source} evidence={entry.evidence} />
                    </Item>
                ))}
            </ListSection>

            {!isResponder && (
            <ListSection title={t('Common questions')} count={faq.length} onAdd={() => setFaq([...faq, { include: true, question: '', answer: '' }])} addLabel={t('Add')}>
                {faq.map((item, index) => (
                    <Item key={index} include={item.include} onInclude={(include) => update(faq, setFaq, index, { include })} onRemove={() => remove(faq, setFaq, index)}>
                        <TextField label={t('Question')} value={item.question} onChange={(event) => update(faq, setFaq, index, { question: event.target.value })} error={errors[`faq.${index}.question`]} />
                        <TextArea label={t('Answer')} rows={2} value={item.answer} onChange={(event) => update(faq, setFaq, index, { answer: event.target.value })} error={errors[`faq.${index}.answer`]} />
                    </Item>
                ))}
            </ListSection>
            )}

            {/* A clinic's first message is fixed: it asks patients for their consent. */}
            {shop?.businessType !== 'clinic' && (
            <Section
                title={t('First message')}
                include={intro.include}
                onInclude={(include) => setIntro({ ...intro, include })}
                hint={current.aiIntro !== null ? t('You already wrote a first message: it stays as it is.') : t('What the assistant says first to a new customer.')}
            >
                <TextArea label={t('First message')} rows={2} value={intro.text} onChange={(event) => setIntro({ ...intro, text: event.target.value })} error={errors.ai_intro} />
            </Section>
            )}

            {canManage && (
                <div className="sticky bottom-4 z-10 flex flex-wrap items-center justify-end gap-2 rounded-xl bg-surface/90 p-3 shadow-card backdrop-blur">
                    <Button variant="ghost" onClick={() => router.delete(route('profile-import.dismiss'))}>
                        {t('Not now')}
                    </Button>
                    <Button loading={saving} onClick={save}>
                        {t('Save to my business')}
                    </Button>
                </div>
            )}
            <p className="text-center text-footnote text-fg-3">
                <Link href={route('knowledge.index')} className="hover:text-fg">
                    {t('Back to AI knowledge')}
                </Link>
            </p>
        </div>
    );
}

function Evidence({ source, evidence }: { source: DraftService['source']; evidence?: string }) {
    const t = useT();

    if (!evidence) {
        return null;
    }

    return (
        <p className="text-footnote text-pretty text-fg-3">
            {source === 'website' ? t('Found on your website') : source === 'facebook' ? t('Found on Facebook') : source === 'instagram' ? t('Found on Instagram') : t('Found in several places')}: “{evidence}”
        </p>
    );
}

function IncludeBox({ checked, onChange, label }: { checked: boolean; onChange: (checked: boolean) => void; label: string }) {
    return (
        <label className="inline-flex min-h-11 cursor-pointer items-center gap-2 text-footnote font-semibold text-fg-2">
            <input type="checkbox" className="size-5 accent-[var(--accent)]" checked={checked} onChange={(event) => onChange(event.target.checked)} />
            {label}
        </label>
    );
}

function Section({ title, include, onInclude, hint, children }: { title: string; include: boolean; onInclude: (include: boolean) => void; hint?: string; children: React.ReactNode }) {
    const t = useT();

    return (
        <section className={cn('flex flex-col gap-3 rounded-xl bg-surface p-5 shadow-card sm:p-6', !include && 'opacity-60')}>
            <div className="flex items-center justify-between gap-3">
                <h2 className="text-headline text-fg">{title}</h2>
                <IncludeBox checked={include} onChange={onInclude} label={t('Save')} />
            </div>
            {hint && <p className="text-footnote text-fg-3">{hint}</p>}
            {children}
        </section>
    );
}

function ListSection({ title, count, onAdd, addLabel, children }: { title: string; count: number; onAdd: () => void; addLabel: string; children: React.ReactNode }) {
    return (
        <section className="flex flex-col gap-3">
            <div className="flex items-center justify-between gap-3">
                <h2 className="text-headline text-fg">
                    {title} <span className="text-fg-3 tabular-nums">{count}</span>
                </h2>
                <Button size="sm" variant="secondary" icon={<Plus className="size-4" />} onClick={onAdd}>
                    {addLabel}
                </Button>
            </div>
            <div className="flex flex-col gap-3">{children}</div>
        </section>
    );
}

function Item({ include, sameAs, onInclude, onRemove, children }: { include: boolean; sameAs?: string | null; onInclude: (include: boolean) => void; onRemove: () => void; children: React.ReactNode }) {
    const t = useT();

    return (
        <div className={cn('flex flex-col gap-3 rounded-xl bg-surface p-4 shadow-card sm:p-5', !include && !sameAs && 'opacity-60')}>
            {sameAs && (
                <p className="flex items-start gap-2 rounded-lg bg-warning-soft px-3 py-2.5 text-footnote text-pretty text-warning">
                    <CopyCheck className="mt-px size-4 shrink-0" aria-hidden="true" />
                    <span className="min-w-0 break-words">{t('You already have this as “:name”, so it will not be added. Tick Save if it is something different.', { name: sameAs })}</span>
                </p>
            )}
            <div className="flex items-center justify-between gap-2">
                <IncludeBox checked={include} onChange={onInclude} label={t('Save')} />
                <button type="button" onClick={onRemove} aria-label={t('Delete')} className="pressable inline-flex size-10 items-center justify-center rounded-lg text-danger hover:bg-danger-soft">
                    <Trash2 className="size-4.5" aria-hidden="true" />
                </button>
            </div>
            {children}
        </div>
    );
}
