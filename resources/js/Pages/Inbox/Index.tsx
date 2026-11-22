import { InfiniteScroll, Link, router } from '@inertiajs/react';
import { Check, ChevronRight, CircleCheck, ClipboardPaste, Copy, MessagesSquare, SearchX, TriangleAlert } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import {
    ChannelLabel,
    INTENTS,
    IntentBadge,
    PasteChatSheet,
    SECTIONS,
    intentMeta,
    type ChatChannel,
    type ChatIntent,
    type InboxSection,
    type SampleChat,
} from '@/Components/inbox/shared';
import { PageHeader } from '@/Components/PageHeader';
import { SearchField } from '@/Components/SearchField';
import { Button } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import { GlossIcon, ToneDot, type GlossTone } from '@/Components/ui/Glass';
import { Spinner } from '@/Components/ui/Spinner';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { formatGel } from '@/lib/money';

type MissingField = 'product' | 'size' | 'color' | 'phone' | 'address';
type QuestionTopic = Exclude<ChatIntent, 'order' | 'return'>;

interface ChatCardData {
    id: number;
    channel: ChatChannel;
    status: 'open' | 'done';
    intent: ChatIntent;
    section: Exclude<InboxSection, 'done'>;
    tags: ChatIntent[];
    buyerName: string | null;
    preview: string;
    summary: string;
    itemsCount: number;
    hasContact: boolean;
    isRisky: boolean;
    createdAt: string;
    /** Open orders: what is still needed before sending (empty = ready). */
    missing: MissingField[] | null;
    total: number | null;
    /** Open questions: the answer, ready to copy. */
    reply: string | null;
}

interface Props {
    conversations: { data: ChatCardData[] };
    filters: { section: InboxSection; topic: QuestionTopic | null; q: string };
    /** Set while searching: matches across all sections. */
    resultCount: number | null;
    counts: Record<InboxSection, number> & { topics: Partial<Record<QuestionTopic, number>> };
    openCount: number;
    hasAnyChats: boolean;
    samples: SampleChat[];
}

const MISSING_LABELS: Record<MissingField, string> = {
    product: 'Which item',
    size: 'Size',
    color: 'Color',
    phone: 'Phone number',
    address: 'Delivery address',
};

/**
 * Props a filter visit must refresh. `reset` alone turns a visit into a partial reload of just the list,
 * which would leave the selected section and the counts stale.
 */
const INBOX_PROPS = ['conversations', 'filters', 'counts', 'openCount', 'hasAnyChats', 'resultCount'];

const QUESTION_TOPICS = INTENTS.filter((intent) => intent.value !== 'order' && intent.value !== 'return');

export default function InboxIndex({ conversations, filters, counts, openCount, hasAnyChats, samples, resultCount }: Props) {
    const t = useT();
    const [pasteOpen, setPasteOpen] = useState(false);

    // "Paste the chat" on the New order screen links here with ?paste=1.
    useEffect(() => {
        if (new URLSearchParams(window.location.search).get('paste') === '1') {
            setPasteOpen(true);
            window.history.replaceState(window.history.state, '', route('inbox.index'));
        }
    }, []);

    const searching = filters.q !== '';

    // Picking a section leaves search; typing a search looks through every section.
    const visit = (section: InboxSection, topic: QuestionTopic | null = null, q = '') => {
        router.get(
            route('inbox.index'),
            { section, ...(topic ? { topic } : {}), ...(q ? { q } : {}) },
            { preserveState: true, preserveScroll: true, replace: true, only: INBOX_PROPS, reset: ['conversations'] },
        );
    };

    const sheet = <PasteChatSheet open={pasteOpen} onOpenChange={setPasteOpen} samples={samples} />;

    if (!hasAnyChats) {
        return (
            <>
                <PageHeader back={{ href: route('more'), label: t('More'), mobileOnly: true }} title={t('Chats')} />
                <EmptyState
                    icon={<MessagesSquare />}
                    title={t('Sort buyer chats in one place')}
                    description={t('Paste a chat from Instagram, Facebook or WhatsApp. We find out what the buyer wants, pull out the order details and write a reply.')}
                    action={
                        <Button onClick={() => setPasteOpen(true)} icon={<ClipboardPaste className="size-4.5" />}>
                            {t('Paste a chat')}
                        </Button>
                    }
                />
                {sheet}
            </>
        );
    }

    return (
        <>
            <PageHeader
                back={{ href: route('more'), label: t('More'), mobileOnly: true }}
                title={t('Chats')}
                subtitle={openCount > 0 ? t(':count waiting for a reply', { count: openCount }) : t('All caught up')}
                actions={
                    <Button size="sm" onClick={() => setPasteOpen(true)} icon={<ClipboardPaste className="size-4" />}>
                        {t('Paste a chat')}
                    </Button>
                }
            />

            <div className="flex flex-col gap-5 lg:grid lg:grid-cols-[16rem_minmax(0,1fr)] lg:items-start lg:gap-6 xl:grid-cols-[18rem_minmax(0,1fr)]">
                <SectionNav current={searching ? null : filters.section} counts={counts} onSelect={(section) => visit(section)} />

                <div className="flex min-w-0 flex-col gap-4">
                    <SearchField
                        key={searching ? 'searching' : filters.section}
                        value={filters.q}
                        onSearch={(q) => visit(filters.section, searching ? null : filters.topic, q)}
                        placeholder={t('Search by name, phone or message')}
                    />

                    {searching && (
                        <p className="px-1 text-footnote text-fg-2" aria-live="polite">
                            {t(':count results in all chats', { count: resultCount ?? 0 })}
                        </p>
                    )}

                    {!searching && filters.section === 'questions' && (counts.questions > 0 || filters.topic) && (
                        <TopicFilter current={filters.topic} counts={counts.topics} total={counts.questions} onSelect={(topic) => visit('questions', topic)} />
                    )}

                    {conversations.data.length === 0 ? (
                        searching ? (
                            <EmptyState icon={<SearchX />} title={t('Nothing found')} description={t('No chats match “:q”.', { q: filters.q })} />
                        ) : (
                            <SectionEmpty section={filters.section} onPaste={() => setPasteOpen(true)} />
                        )
                    ) : (
                        <InfiniteScroll
                            data="conversations"
                            buffer={400}
                            itemsElement="#chat-cards"
                            loading={() => (
                                <div className="flex justify-center py-4 text-fg-3">
                                    <Spinner />
                                </div>
                            )}
                        >
                            <ul id="chat-cards" className={cn('grid grid-cols-1 gap-3', filters.section === 'done' ? 'md:grid-cols-2 2xl:grid-cols-3' : 'xl:grid-cols-2')}>
                                {conversations.data.map((conversation) => (
                                    <li key={conversation.id} className="enter-fade">
                                        {conversation.status === 'done' ? (
                                            <HandledCard conversation={conversation} />
                                        ) : conversation.section === 'orders' ? (
                                            <OrderCard conversation={conversation} />
                                        ) : conversation.section === 'questions' ? (
                                            <QuestionCard conversation={conversation} />
                                        ) : (
                                            <ReturnCard conversation={conversation} />
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </InfiniteScroll>
                    )}
                </div>
            </div>

            {sheet}
        </>
    );
}

/** The four piles: a scrolling chip row on phones, a glass side widget with hints on desktop. */
function SectionNav({ current, counts, onSelect }: { current: InboxSection | null; counts: Props['counts']; onSelect: (section: InboxSection) => void }) {
    const t = useT();

    return (
        <nav aria-label={t('Sections')} className="no-scrollbar -mx-4 overflow-x-auto px-4 sm:-mx-6 sm:px-6 lg:glass lg:sticky lg:top-6 lg:mx-0 lg:overflow-visible lg:rounded-[28px] lg:p-2">
            <ul className="flex gap-2 lg:flex-col lg:gap-1">
                {SECTIONS.map((section) => {
                    const active = current === section.value;
                    const count = counts[section.value];
                    // "Handled" is history, not work: its count is shown quietly.
                    const isWork = section.value !== 'done';

                    return (
                        <li key={section.value} className={cn('shrink-0', section.value === 'done' && 'lg:mt-2 lg:border-t lg:border-separator lg:pt-2')}>
                            <button
                                type="button"
                                onClick={() => onSelect(section.value)}
                                aria-current={active ? 'page' : undefined}
                                className={cn(
                                    'group pressable flex h-10 w-full items-center gap-2 rounded-full px-3.5 text-footnote font-semibold whitespace-nowrap transition-[background-color,color,box-shadow] duration-150',
                                    'lg:h-auto lg:gap-2.5 lg:rounded-2xl lg:px-2 lg:py-2 lg:text-left lg:whitespace-normal',
                                    active
                                        ? 'bg-fg text-canvas lg:bg-surface/85 lg:text-fg lg:shadow-[0_1px_2px_rgb(0_0_0/0.05),inset_0_0_0_1px_var(--glass-well-edge)] lg:dark:bg-white/7'
                                        : 'bg-surface text-fg-2 shadow-card hover:text-fg lg:bg-transparent lg:shadow-none lg:hover:bg-fg/4.5',
                                )}
                            >
                                <ToneDot tone={section.tone} className="lg:hidden" />
                                <GlossIcon tone={section.tone} size="md" active={active} interactive className="hidden lg:flex">
                                    <section.icon strokeWidth={active ? 2.2 : 1.8} />
                                </GlossIcon>
                                <span className="flex min-w-0 flex-col lg:flex-1">
                                    <span className="lg:text-callout lg:font-semibold">{t(section.label)}</span>
                                    <span className="hidden truncate text-footnote font-normal text-fg-3 lg:block">{t(section.hint)}</span>
                                </span>
                                {count > 0 && (
                                    <span
                                        className={cn(
                                            'min-w-5 rounded-full px-1.5 text-center text-caption font-semibold tabular-nums lg:min-w-6 lg:py-0.5',
                                            active && !isWork && 'bg-canvas/20 lg:bg-surface-2 lg:text-fg-2',
                                            active && isWork && 'bg-canvas/20 lg:bg-accent lg:text-accent-fg',
                                            !active && (isWork ? 'bg-accent text-accent-fg' : 'bg-surface-2 text-fg-3'),
                                        )}
                                    >
                                        {count}
                                    </span>
                                )}
                            </button>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}

/** Question topics as light filters inside the one Questions pile. */
function TopicFilter({ current, counts, total, onSelect }: { current: QuestionTopic | null; counts: Partial<Record<QuestionTopic, number>>; total: number; onSelect: (topic: QuestionTopic | null) => void }) {
    const t = useT();
    const chips: { value: QuestionTopic | null; label: string; count: number; tone?: GlossTone }[] = [
        { value: null, label: t('All questions'), count: total },
        ...QUESTION_TOPICS.map((topic) => ({ value: topic.value as QuestionTopic, label: t(topic.tab), count: counts[topic.value as QuestionTopic] ?? 0, tone: topic.tone })),
    ];

    return (
        <div role="group" aria-label={t('Question topic')} className="no-scrollbar -mx-4 flex gap-1.5 overflow-x-auto px-4 sm:-mx-6 sm:px-6 lg:mx-0 lg:flex-wrap lg:px-0">
            {chips
                .filter((chip) => chip.value === null || chip.count > 0 || chip.value === current)
                .map((chip) => {
                    const active = current === chip.value;

                    return (
                        <button
                            key={chip.value ?? 'all'}
                            type="button"
                            onClick={() => onSelect(chip.value)}
                            aria-pressed={active}
                            className={cn(
                                'pressable inline-flex h-8 shrink-0 items-center gap-1.5 rounded-full px-3 text-footnote font-semibold ring-1 transition-[background-color,color,box-shadow] duration-150 ring-inset',
                                active ? 'bg-fg text-canvas ring-transparent' : 'text-fg-2 ring-separator hover:bg-fg/4.5 hover:text-fg',
                            )}
                        >
                            {chip.tone && <ToneDot tone={chip.tone} className="size-1.5" />}
                            {chip.label}
                            <span className="tabular-nums opacity-70">{chip.count}</span>
                        </button>
                    );
                })}
        </div>
    );
}

function CardShell({ conversation, children, footer }: { conversation: ChatCardData; children: ReactNode; footer?: ReactNode }) {
    const t = useT();

    return (
        <article className="flex h-full flex-col rounded-3xl bg-surface shadow-card">
            <Link href={route('inbox.show', conversation.id)} className="group flex flex-1 flex-col gap-3 rounded-t-3xl p-4 transition-colors duration-100 last:rounded-b-3xl hover:bg-surface-2/50 sm:p-5">
                <div className="flex items-center gap-2 text-footnote">
                    <span className="min-w-0 truncate font-semibold text-fg">{conversation.buyerName ?? t('Buyer')}</span>
                    <ChannelLabel channel={conversation.channel} className="shrink-0" compact />
                    <span className="ml-auto shrink-0 text-fg-3">{conversation.createdAt}</span>
                    <ChevronRight className="size-4 shrink-0 text-fg-3 transition-transform duration-150 group-hover:translate-x-0.5" aria-hidden="true" />
                </div>
                {children}
            </Link>
            {footer && <div className="flex flex-wrap items-center gap-2 border-t border-separator px-4 py-3 sm:px-5">{footer}</div>}
        </article>
    );
}

function Quote({ text }: { text: string }) {
    return text ? <p className="line-clamp-2 border-l-2 border-separator pl-3 text-footnote text-fg-2">{text}</p> : null;
}

function RiskNote() {
    const t = useT();

    return (
        <span className="inline-flex items-center gap-1 text-footnote font-semibold text-warning">
            <TriangleAlert className="size-3.5" aria-hidden="true" />
            {t('Often refuses')}
        </span>
    );
}

/** Orders: is it ready to send, or what is still missing. */
function OrderCard({ conversation }: { conversation: ChatCardData }) {
    const t = useT();
    const locale = useLocale();
    const missing = conversation.missing ?? [];

    return (
        <CardShell
            conversation={conversation}
            footer={
                <>
                    {missing.length === 0 ? (
                        <span className="inline-flex items-center gap-1.5 text-footnote font-semibold text-success">
                            <CircleCheck className="size-4" aria-hidden="true" />
                            {t('Ready to send')}
                        </span>
                    ) : (
                        <span className="text-footnote text-warning">
                            <span className="font-semibold">{t('Still needed')}:</span> {missing.map((field) => t(MISSING_LABELS[field])).join(', ')}
                        </span>
                    )}
                    {conversation.isRisky && <RiskNote />}
                    {conversation.total !== null && <span className="ml-auto text-callout font-semibold text-fg tabular-nums">{formatGel(conversation.total, locale)}</span>}
                </>
            }
        >
            <p className="text-callout font-semibold text-fg">{conversation.summary}</p>
            <Quote text={conversation.preview} />
        </CardShell>
    );
}

/** Questions: the answer is already on the card, so most can be handled without opening the chat. */
function QuestionCard({ conversation }: { conversation: ChatCardData }) {
    const t = useT();
    const [copied, setCopied] = useState(false);

    useEffect(() => {
        if (!copied) {
            return;
        }

        const timer = window.setTimeout(() => setCopied(false), 2000);

        return () => window.clearTimeout(timer);
    }, [copied]);

    const copy = async () => {
        if (!conversation.reply) {
            return;
        }

        try {
            await navigator.clipboard.writeText(conversation.reply);
            setCopied(true);
        } catch {
            window.prompt(t('Copy the reply'), conversation.reply);
        }
    };

    return (
        <CardShell
            conversation={conversation}
            footer={
                <>
                    {conversation.reply && (
                        <Button size="sm" variant="secondary" onClick={copy} icon={copied ? <Check className="size-4" /> : <Copy className="size-4" />}>
                            {copied ? t('Copied') : t('Copy reply')}
                        </Button>
                    )}
                    <MarkDoneButton id={conversation.id} />
                    {conversation.isRisky && <RiskNote />}
                </>
            }
        >
            <div className="flex flex-wrap items-center gap-2">
                <IntentBadge intent={conversation.intent} size="sm" />
                {conversation.tags
                    .filter((tag) => tag !== 'order' && tag !== 'return')
                    .map((tag) => (
                        <span key={tag} className="rounded-full bg-surface-2 px-2 py-0.5 text-caption font-semibold text-fg-2">
                            + {t(intentMeta(tag).tab)}
                        </span>
                    ))}
            </div>
            <Quote text={conversation.preview} />
            {conversation.reply && (
                <div className="rounded-2xl bg-accent-soft/60 px-3.5 py-3">
                    <p className="mb-1 text-caption font-semibold text-accent">{t('Suggested reply')}</p>
                    <p className="line-clamp-4 text-footnote whitespace-pre-line text-fg">{conversation.reply}</p>
                </div>
            )}
        </CardShell>
    );
}

/** Returns: problems need a look at the whole chat, so the card leads there. */
function ReturnCard({ conversation }: { conversation: ChatCardData }) {
    const t = useT();

    return (
        <CardShell
            conversation={conversation}
            footer={
                <>
                    <Link href={route('inbox.show', conversation.id)} className="inline-flex h-9 items-center rounded-[10px] bg-accent px-3.5 text-footnote font-semibold text-accent-fg hover:bg-accent-hover">
                        {t('Open the chat')}
                    </Link>
                    <MarkDoneButton id={conversation.id} />
                    {conversation.isRisky && <RiskNote />}
                </>
            }
        >
            <p className="text-callout font-semibold text-fg">{conversation.summary}</p>
            <Quote text={conversation.preview} />
        </CardShell>
    );
}

function HandledCard({ conversation }: { conversation: ChatCardData }) {
    return (
        <CardShell conversation={conversation}>
            <IntentBadge intent={conversation.intent} size="sm" />
            <p className="line-clamp-2 text-footnote text-fg-2">{conversation.summary}</p>
        </CardShell>
    );
}

function MarkDoneButton({ id }: { id: number }) {
    const t = useT();
    const [busy, setBusy] = useState(false);

    return (
        <Button
            size="sm"
            variant="ghost"
            loading={busy}
            onClick={() => {
                setBusy(true);
                router.patch(route('inbox.update', id), { status: 'done' }, { preserveScroll: true, only: INBOX_PROPS, reset: ['conversations'], onFinish: () => setBusy(false) });
            }}
            icon={<CircleCheck className="size-4" />}
        >
            {t('Mark as done')}
        </Button>
    );
}

function SectionEmpty({ section, onPaste }: { section: InboxSection; onPaste: () => void }) {
    const t = useT();
    const meta = SECTIONS.find((entry) => entry.value === section) ?? SECTIONS[0];

    const copy: Record<InboxSection, { title: string; description: string }> = {
        orders: { title: t('No orders waiting'), description: t('Chats where a buyer wants to buy show up here, with what is still missing.') },
        questions: { title: t('No questions waiting'), description: t('Questions about sizes, prices, stock and delivery land here with a reply ready to copy.') },
        returns: { title: t('No returns or problems'), description: t('Exchange requests and complaints are kept here so they never get lost.') },
        done: { title: t('Nothing handled yet'), description: t('Chats you mark as done move here.') },
    };

    return (
        <EmptyState
            icon={<meta.icon />}
            title={copy[section].title}
            description={copy[section].description}
            action={
                section !== 'done' && (
                    <Button variant="secondary" onClick={onPaste} icon={<ClipboardPaste className="size-4.5" />}>
                        {t('Paste a chat')}
                    </Button>
                )
            }
        />
    );
}
