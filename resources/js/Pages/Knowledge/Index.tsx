import { confirmDialog } from '@/Components/ui/Dialogs';
import { router, usePage } from '@inertiajs/react';
import { BookOpen, Pencil, Plus, Store, Trash2 } from 'lucide-react';
import { KnowledgeOverview, type Overview } from '@/Components/profile/KnowledgeOverview';
import { KnowledgeTabs } from '@/Components/profile/KnowledgeTabs';
import { useState, type FormEvent } from 'react';
import { Page } from '@/Components/Page';
import { AutofillPrompt } from '@/Components/profile/AutofillPrompt';
import { ProfileDraftBanner } from '@/Components/profile/ProfileDraftBanner';
import { PageHeader } from '@/Components/PageHeader';
import { Button, LinkButton } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import { Sheet } from '@/Components/ui/Sheet';
import { TextArea } from '@/Components/ui/TextArea';
import { TextField } from '@/Components/ui/TextField';
import { Toggle } from '@/Components/ui/Toggle';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import { useIsResponder } from '@/lib/shop';

interface Entry {
    id: number;
    title: string;
    body: string;
    isActive: boolean;
}

interface Props {
    entries: Entry[];
    limits: { entries: number; characters: number; title: number; body: number };
    usedCharacters: number;
    canManage: boolean;
    profileDraft?: { status: string } | null;
    /** An AI responder's contact details and first message; null for a clinic. */
    overview: Overview | null;
    unansweredTopics: number;
}

type Editing = { id: number | null; title: string; body: string; isActive: boolean; hint: string };

/** Questions patients ask that a price list does not answer. Each one prefills the form. */
const STARTERS: { title: string; hint: string }[] = [
    { title: 'Parking and how to find us', hint: 'Where the entrance is, where to park, a landmark nearby.' },
    { title: 'Preparing for a visit', hint: 'What to bring and what to do before the visit.' },
    { title: 'Insurance', hint: 'Which insurance companies you work with and what patients need to bring.' },
    { title: 'Children', hint: 'From what age you see children and who has to come with them.' },
    { title: 'Cancellation rules', hint: 'How early to tell you about cancelling or moving a visit.' },
    { title: 'Payment', hint: 'Cash, card, bank transfer, paying in parts.' },
];

/** The same for an AI responder: general questions about the business, no visits. */
const RESPONDER_STARTERS: { title: string; hint: string }[] = [
    { title: 'Opening hours and how to find us', hint: 'When you are open, the address, where to park, a landmark nearby.' },
    { title: 'How to order or get started', hint: 'The steps a customer takes to use your service.' },
    { title: 'Prices and payment', hint: 'What affects the price, and whether customers pay by cash, card or bank transfer.' },
    { title: 'Cancellation and refund rules', hint: 'How early to tell you about a change and what happens to the payment.' },
    { title: 'Contact and who to ask', hint: 'Which phone number or person to contact for what.' },
];

export default function KnowledgeIndex({ entries, limits, usedCharacters, canManage, profileDraft, overview, unansweredTopics }: Props) {
    const t = useT();
    const isResponder = useIsResponder();
    const [editing, setEditing] = useState<Editing | null>(null);
    const full = entries.length >= limits.entries;
    const starters = (isResponder ? RESPONDER_STARTERS : STARTERS).filter((starter) => !entries.some((entry) => entry.title === t(starter.title)));
    const missingDetails = overview ? [overview.name, overview.phone, overview.city, overview.address, overview.websiteUrl].filter((value) => !value).length : 0;
    // Switching an entry on can go over the text limit: the server says so here.
    const toggleError = usePage().props.errors?.is_active;

    const add = (title = '', hint = '') => setEditing({ id: null, title, body: '', isActive: true, hint });

    return (
        <Page>
            <PageHeader
                title={isResponder ? t('What the AI knows') : t('AI knowledge')}
                subtitle={isResponder ? t('Write in your own words what your AI should know about your business. It answers customers from it.') : t('Write in your own words what patients should be told. The AI assistant answers from it.')}
                actions={
                    (canManage || overview?.canEdit) && (
                        <>
                            {canManage && (
                                <Button onClick={() => add()} disabled={full} icon={<Plus className="size-4.5" />}>
                                    {t('Add')}
                                </Button>
                            )}
                            {overview?.canEdit && (
                                <LinkButton href={`${route('settings.shop')}#about`} prefetch={false} variant="secondary" icon={<Store className="size-4.5" aria-hidden="true" />}>
                                    {t('Business info')}
                                    {missingDetails > 0 && (
                                        <span className="min-w-6 rounded-full bg-warning-soft px-1.5 py-0.5 text-center text-caption text-warning tabular-nums">
                                            <span aria-hidden="true">{missingDetails}</span>
                                            <span className="sr-only">{t(':count not filled in', { count: missingDetails })}</span>
                                        </span>
                                    )}
                                </LinkButton>
                            )}
                        </>
                    )
                }
            />

            {canManage && <KnowledgeTabs current="knowledge" count={unansweredTopics} />}

            <ProfileDraftBanner draft={profileDraft} />
            {entries.length === 0 && !profileDraft && <AutofillPrompt />}

            <div className="flex flex-col gap-6">
                {overview && (
                    <>
                        <KnowledgeOverview overview={overview} />
                        <h2 className="-mb-3 mt-2 text-title text-fg">{t('Notes for the AI')}</h2>
                    </>
                )}

                <section className="flex flex-col gap-2 rounded-xl bg-surface p-4 shadow-card sm:p-5">
                    <p className="flex flex-wrap justify-between gap-x-4 text-footnote text-fg-2 tabular-nums">
                        <span>{t(':used of :limit entries', { used: entries.length, limit: limits.entries })}</span>
                        <span>{t(':used of :limit characters in use', { used: usedCharacters, limit: limits.characters })}</span>
                    </p>
                    <div className="h-1.5 overflow-hidden rounded-full bg-surface-2" aria-hidden="true">
                        <div className="h-full rounded-full bg-accent" style={{ width: `${Math.min(100, (usedCharacters / limits.characters) * 100)}%` }} />
                    </div>
                </section>

                {toggleError && (
                    <p role="alert" className="rounded-xl bg-danger-soft px-4 py-3 text-footnote text-danger">
                        {toggleError}
                    </p>
                )}

                {canManage && !full && starters.length > 0 && (
                    <section className="flex flex-col gap-2">
                        <h2 className="text-headline text-fg">{t('Suggested topics')}</h2>
                        <div className="flex flex-wrap gap-2">
                            {starters.map((starter) => (
                                <button
                                    key={starter.title}
                                    type="button"
                                    onClick={() => add(t(starter.title), t(starter.hint))}
                                    className="pressable inline-flex min-h-10 items-center gap-1.5 rounded-full bg-surface px-4 py-2 text-footnote font-semibold text-fg-2 shadow-card hover:text-fg"
                                >
                                    <Plus className="size-4" aria-hidden="true" />
                                    {t(starter.title)}
                                </button>
                            ))}
                        </div>
                    </section>
                )}

                {entries.length === 0 ? (
                    <EmptyState
                        icon={<BookOpen />}
                        title={t('Nothing written yet')}
                        description={isResponder ? t('Opening hours, how to find you, how to get started: whatever you answer again and again.') : t('Opening hours, how to find you, how to prepare for a visit: whatever you answer again and again.')}
                    />
                ) : (
                    <ul className="grid grid-cols-1 gap-3 md:grid-cols-2 2xl:grid-cols-3">
                        {entries.map((entry) => (
                            <li key={entry.id} className="flex min-w-0 flex-col gap-3 rounded-xl bg-surface p-5 shadow-card">
                                <div className={cn('flex flex-col gap-1.5', !entry.isActive && 'opacity-55')}>
                                    <h3 className="text-headline text-pretty break-words text-fg">{entry.title}</h3>
                                    <p className="line-clamp-5 text-footnote whitespace-pre-line break-words text-fg-2">{entry.body}</p>
                                </div>
                                {canManage && (
                                    <div className="mt-auto flex items-center justify-between gap-2 border-t border-separator pt-3">
                                        <Toggle
                                            checked={entry.isActive}
                                            onChange={(active) => router.patch(route('knowledge.toggle', entry.id), { is_active: active }, { preserveScroll: true })}
                                            label={<span className="sr-only">{t('Use “:name”', { name: entry.title })}</span>}
                                            className="gap-0"
                                        />
                                        <button
                                            type="button"
                                            onClick={() => setEditing({ ...entry, hint: '' })}
                                            className="pressable inline-flex h-9 items-center gap-1.5 rounded-lg px-3 text-footnote font-semibold text-accent hover:bg-accent-soft"
                                        >
                                            <Pencil className="size-4" aria-hidden="true" />
                                            {t('Edit')}
                                        </button>
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            <EntrySheet editing={editing} onChange={setEditing} limits={limits} />
        </Page>
    );
}

function EntrySheet({ editing, onChange, limits }: { editing: Editing | null; onChange: (editing: Editing | null) => void; limits: Props['limits'] }) {
    const t = useT();
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    const close = () => {
        onChange(null);
        setErrors({});
    };

    const save = (event: FormEvent) => {
        event.preventDefault();

        if (editing === null) {
            return;
        }

        const data = { title: editing.title, body: editing.body, is_active: editing.isActive };
        const options = {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setSaving(true),
            onFinish: () => setSaving(false),
            onSuccess: close,
            onError: (next: Record<string, string>) => setErrors(next),
        };

        if (editing.id === null) {
            router.post(route('knowledge.store'), data, options);
        } else {
            router.put(route('knowledge.update', editing.id), data, options);
        }
    };

    const remove = async () => {
        if (editing?.id && (await confirmDialog({ message: t('Delete “:name”?', { name: editing.title }), confirmLabel: t('Delete') }))) {
            router.delete(route('knowledge.destroy', editing.id), { preserveScroll: true, preserveState: true, onSuccess: close });
        }
    };

    return (
        <Sheet open={editing !== null} onOpenChange={(open) => !open && close()} title={editing?.id ? t('Edit') : t('Add to AI knowledge')}>
            {editing !== null && (
                <form onSubmit={save} className="flex flex-col gap-4" noValidate>
                    <TextField
                        label={t('Title')}
                        value={editing.title}
                        onChange={(e) => onChange({ ...editing, title: e.target.value })}
                        error={errors.title}
                        maxLength={limits.title}
                        autoFocus={editing.id === null && editing.title === ''}
                    />
                    <TextArea
                        label={t('Text')}
                        rows={8}
                        value={editing.body}
                        onChange={(e) => onChange({ ...editing, body: e.target.value })}
                        error={errors.body}
                        hint={editing.hint || undefined}
                        maxLength={limits.body}
                    />
                    <Toggle checked={editing.isActive} onChange={(isActive) => onChange({ ...editing, isActive })} label={t('The assistant uses this')} />
                    <div className="flex gap-2">
                        {editing.id !== null && <Button variant="danger-soft" onClick={remove} aria-label={t('Delete')} icon={<Trash2 className="size-4.5" />} />}
                        <Button type="submit" loading={saving} className="flex-1">
                            {t('Save')}
                        </Button>
                    </div>
                </form>
            )}
        </Sheet>
    );
}
