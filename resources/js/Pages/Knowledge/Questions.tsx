import { confirmDialog } from '@/Components/ui/Dialogs';
import { Link, router } from '@inertiajs/react';
import { ChevronDown, GraduationCap, MessageCircle, MessageCircleQuestion, X } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { KnowledgeTabs } from '@/Components/profile/KnowledgeTabs';
import { Button } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import { Sheet } from '@/Components/ui/Sheet';
import { TextArea } from '@/Components/ui/TextArea';
import { TextField } from '@/Components/ui/TextField';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

interface Topic {
    id: number;
    title: string;
    count: number;
    lastAsked: string;
    examples: { id: number; text: string; chatId: number | null; date: string }[];
}

interface Props {
    topics: Topic[];
    limits: { title: number; body: number };
}

/** What customers asked that the AI could not answer, most asked first. Answering one saves it as AI knowledge. */
export default function UnansweredTopics({ topics, limits }: Props) {
    const t = useT();
    const [teaching, setTeaching] = useState<Topic | null>(null);
    const most = Math.max(1, ...topics.map((topic) => topic.count));

    return (
        <Page>
            <PageHeader title={t('What it could not answer')} subtitle={t('Questions your AI passed to you because it did not know the answer, grouped by topic. Answer a topic once and the AI answers it from then on.')} />
            <KnowledgeTabs current="questions" count={topics.length} />

            {topics.length === 0 ? (
                <EmptyState icon={<MessageCircleQuestion />} title={t('Nothing here yet')} description={t('When a customer asks something your AI does not know, the question shows up here.')} />
            ) : (
                <ul className="grid grid-cols-1 items-start gap-3 lg:grid-cols-2 2xl:grid-cols-3">
                    {topics.map((topic) => (
                        <TopicCard key={topic.id} topic={topic} share={topic.count / most} onTeach={() => setTeaching(topic)} />
                    ))}
                </ul>
            )}

            <TeachSheet key={teaching?.id ?? 'closed'} topic={teaching} limits={limits} onClose={() => setTeaching(null)} />
        </Page>
    );
}

function TopicCard({ topic, share, onTeach }: { topic: Topic; share: number; onTeach: () => void }) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const dismiss = async () => {
        if (await confirmDialog({ message: t('Remove “:name” from the list?', { name: topic.title }), confirmLabel: t('Remove') })) {
            router.delete(route('knowledge.questions.destroy', topic.id), { preserveScroll: true });
        }
    };

    return (
        <li className="flex min-w-0 flex-col gap-4 rounded-xl bg-surface p-4 shadow-card sm:p-5">
            <div className="flex items-start gap-3">
                <div className="flex size-14 shrink-0 flex-col items-center justify-center rounded-xl bg-warning-soft text-warning">
                    <span className="text-title leading-none tabular-nums">{topic.count > 99 ? '99+' : topic.count}</span>
                </div>
                <div className="min-w-0 flex-1">
                    <h2 className="text-headline text-pretty break-words text-fg">{topic.title}</h2>
                    <p className="mt-0.5 text-footnote text-fg-3">{t('Last asked :date', { date: topic.lastAsked })}</p>
                </div>
                <button type="button" onClick={dismiss} aria-label={t('Remove “:name” from the list', { name: topic.title })} className="pressable -mt-1 -mr-1 flex size-10 shrink-0 items-center justify-center rounded-lg text-fg-3 hover:bg-danger-soft hover:text-danger">
                    <X className="size-4.5" aria-hidden="true" />
                </button>
            </div>

            <div className="h-1.5 overflow-hidden rounded-full bg-surface-2" aria-hidden="true">
                <div className="h-full rounded-full bg-warning" style={{ width: `${share * 100}%` }} />
            </div>

            <div>
                <button type="button" onClick={() => setOpen(!open)} aria-expanded={open} className="pressable flex min-h-10 w-full items-center justify-between gap-2 rounded-lg px-1 text-footnote font-semibold text-fg-2 hover:text-fg">
                    {t('What customers wrote')}
                    <ChevronDown className={cn('size-4 transition-transform duration-200 motion-reduce:transition-none', open && 'rotate-180')} aria-hidden="true" />
                </button>
                {open && (
                    <ul className="enter-fade mt-1 flex flex-col gap-2">
                        {topic.examples.slice(0, 3).map((example) => (
                            <li key={example.id} className="glass-well flex flex-col gap-1.5 rounded-xl px-4 py-3">
                                <p className="line-clamp-3 text-footnote whitespace-pre-line break-words text-fg">{example.text}</p>
                                <div className="flex items-center justify-between gap-2 text-caption text-fg-3">
                                    <span>{example.date}</span>
                                    {example.chatId !== null && (
                                        <Link href={route('inbox.show', example.chatId)} className="hit-area inline-flex items-center gap-1 font-semibold text-accent hover:underline">
                                            <MessageCircle className="size-3.5" aria-hidden="true" />
                                            {t('Open chat')}
                                        </Link>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            <Button onClick={onTeach} fullWidth icon={<GraduationCap className="size-4.5" />}>
                {t('Teach the AI')}
            </Button>
        </li>
    );
}

function TeachSheet({ topic, limits, onClose }: { topic: Topic | null; limits: Props['limits']; onClose: () => void }) {
    const t = useT();
    const [title, setTitle] = useState(topic?.title ?? '');
    const [body, setBody] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    const save = (event: FormEvent) => {
        event.preventDefault();

        if (topic === null) {
            return;
        }

        router.post(
            route('knowledge.questions.answer', topic.id),
            { title, body },
            { preserveScroll: true, preserveState: true, onStart: () => setSaving(true), onFinish: () => setSaving(false), onSuccess: onClose, onError: setErrors },
        );
    };

    return (
        <Sheet open={topic !== null} onOpenChange={(open) => !open && onClose()} title={t('Teach the AI')} description={t('Write the answer the way you would tell a customer. It is saved to your AI knowledge.')}>
            {topic !== null && (
                <form onSubmit={save} className="flex flex-col gap-4 pt-2" noValidate>
                    <div className="glass-well flex flex-col gap-1.5 rounded-xl px-4 py-3">
                        {topic.examples.slice(0, 3).map((example) => (
                            <p key={example.id} className="line-clamp-2 text-footnote break-words text-fg-2">„{example.text}“</p>
                        ))}
                    </div>
                    <TextField label={t('Title')} value={title} onChange={(event) => setTitle(event.target.value)} error={errors.title} maxLength={limits.title} />
                    <TextArea label={t('Your answer')} rows={6} value={body} onChange={(event) => setBody(event.target.value)} error={errors.body} maxLength={limits.body} autoFocus />
                    <Button type="submit" fullWidth loading={saving} disabled={title.trim() === '' || body.trim() === ''}>
                        {t('Save')}
                    </Button>
                </form>
            )}
        </Sheet>
    );
}
