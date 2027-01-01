import { InfiniteScroll, Link, router, usePage } from '@inertiajs/react';
import { Ban, Bot, ChevronRight, CircleCheck, Download, Hand, LifeBuoy, MessagesSquare, Plug, SearchX, TriangleAlert, UserCheck } from 'lucide-react';
import { useEffect, useRef, useState, type CSSProperties, type ReactNode } from 'react';
import {
    ChannelLabel,
    INTENTS,
    SECTIONS,
    intentMeta,
    type ChatChannel,
    type ChatClaim,
    type ChatIntent,
    type InboxSection,
} from '@/Components/inbox/shared';
import { NOTIFICATION_EVENT } from '@/Components/notifications/useLiveNotifications';
import { ImportChatSheet } from '@/Components/inbox/ImportChatSheet';
import { LeadStatusBadge, type LeadStatus } from '@/Components/inbox/leads';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { SearchField } from '@/Components/SearchField';
import { SetupCard, type SetupProgress } from '@/Components/setup/SetupCard';
import { Button, LinkButton } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import { GLOSS, GlossIcon, ToneDot, type GlossTone } from '@/Components/ui/Glass';
import { Spinner } from '@/Components/ui/Spinner';
import { cn } from '@/lib/cn';
import { useCatalog } from '@/lib/catalog';
import { useLocale, useT } from '@/lib/i18n';
import { useHasBookings, useIsResponder, usePersonLabel } from '@/lib/shop';
import { formatMoney } from '@/lib/money';
import type { NotificationBroadcast } from '@/types/global';

type MissingField = 'product' | 'size' | 'color' | 'phone' | 'address';
type QuestionTopic = Exclude<ChatIntent, 'order' | 'return'>;
type LeadFilterValue = 'hot' | 'warm';
/** When handled chats were finished. */
type DonePeriod = 'today' | 'yesterday' | 'week' | 'month' | 'all';

const DONE_PERIODS: { value: DonePeriod; label: string }[] = [
    { value: 'today', label: 'Today' },
    { value: 'yesterday', label: 'Yesterday' },
    { value: 'week', label: 'Last 7 days' },
    { value: 'month', label: 'Last 30 days' },
    { value: 'all', label: 'All' },
];

interface ChatCardData {
    id: number;
    channel: ChatChannel;
    status: 'open' | 'done';
    intent: ChatIntent;
    section: InboxSection;
    tags: ChatIntent[];
    buyerName: string | null;
    preview: string;
    summary: string;
    itemsCount: number;
    hasContact: boolean;
    isRisky: boolean;
    /** A hot or warm lead, or already a client. */
    leadStatus: LeadStatus | null;
    createdAt: string;
    isImported: boolean;
    /** Who answers it now: the AI assistant, or a person. */
    handler: 'ai' | 'person';
    /** Why the assistant passed it to a person. */
    handoff: { reason: string; label: string; at: string | null } | null;
    /** Who from the team is answering it. */
    claim: ChatClaim;
    /** The owner blocked this buyer from AI replies. */
    blocked: boolean;
    /** A long AI chat the owner may want to check ("Might need help"). */
    needsReview: boolean;
    /** Replies the assistant sent in this chat session. */
    aiReplies: number;
    /** Open orders: what is still needed before sending (empty = ready). */
    missing: MissingField[] | null;
    total: number | null;
}

interface Props {
    /** An AI responder's owner: the first steps still to do. */
    setup?: SetupProgress | null;
    conversations: { data: ChatCardData[] };
    filters: { section: InboxSection; topic: QuestionTopic | null; q: string; period: DonePeriod | null; lead: LeadFilterValue | null };
    /** Hot and warm leads among the chats in view. */
    leadCounts: Record<LeadFilterValue, number>;
    /** Handled chats per period (only on the handled pile). */
    periodCounts: Record<DonePeriod, number> | null;
    /** Set while searching: matches across all sections. */
    resultCount: number | null;
    counts: Record<InboxSection, number> & { topics: Partial<Record<QuestionTopic, number>> };
    openCount: number;
    /** More than one person answers chats here. */
    hasTeam: boolean;
    hasAnyChats: boolean;
    /** Whether Instagram / Facebook are connected (messages then arrive by themselves). */
    hasConnections: boolean;
    /** Whether the AI assistant answers buyers (the owner's switch). */
    aiEnabled: boolean;
    /** The plan has AI answers but the owner has not switched them on (owners only). */
    assistantSwitchedOff?: boolean;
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
const INBOX_PROPS = ['conversations', 'filters', 'leadCounts', 'periodCounts', 'counts', 'openCount', 'hasAnyChats', 'resultCount', 'aiEnabled'];

const QUESTION_TOPICS = INTENTS.filter((intent) => intent.value !== 'order' && intent.value !== 'return');

export default function InboxIndex({ conversations, filters, leadCounts, periodCounts, counts, openCount, hasAnyChats, resultCount, hasConnections, aiEnabled, assistantSwitchedOff = false, setup = null }: Props) {
    const t = useT();
    const [importOpen, setImportOpen] = useState(false);
    const { can } = usePage().props;
    const isClinic = useHasBookings();
    const isResponder = useIsResponder();
    const reloadTimer = useRef<number | undefined>(undefined);

    // Any chat changing (a new message on Instagram / Messenger, a reply sent by a teammate) refreshes the list.
    // A burst of messages is one refresh. The subscription is the live `openCount` prop's: never add a `useEcho` for
    // this channel, leaving it on unmount would cut off the chat page that opens next.
    useEffect(() => {
        const stop = router.on('live', (event) => {
            if (event.detail.event !== 'chat.updated') {
                return;
            }

            // The list needs more than the one live prop, and its pages reset.
            event.preventDefault();
            window.clearTimeout(reloadTimer.current);
            reloadTimer.current = window.setTimeout(() => router.reload({ only: INBOX_PROPS, reset: ['conversations'] }), 400);
        });

        return () => {
            stop();
            window.clearTimeout(reloadTimer.current);
        };
    }, []);

    const connectNudge = !setup && !hasConnections && can.manageShop && (
        <Link prefetch
            href={route('settings.channels')}
            className="group lift flex items-center gap-3.5 rounded-xl bg-surface p-4 shadow-card sm:p-5"
        >
            <span className="icon-tile flex size-10 shrink-0 items-center justify-center rounded-lg" aria-hidden="true">
                <Plug className="size-5" />
            </span>
            <span className="flex min-w-0 flex-1 flex-col">
                <span className="text-callout font-semibold text-fg">{t('Connect Instagram and Facebook')}</span>
                <span className="text-footnote text-fg-2">{t('New messages arrive here by themselves, already sorted. No more pasting.')}</span>
            </span>
            <ChevronRight className="size-5 shrink-0 text-fg-3" aria-hidden="true" />
        </Link>
    );

    // Links can open the import picker straight away with ?import=1.
    useEffect(() => {
        if (new URLSearchParams(window.location.search).get('import') === '1') {
            setImportOpen(true);
            window.history.replaceState(window.history.state, '', route('inbox.index'));
        }
    }, []);

    // A chat that arrives while the list is open appears in it straight away.
    useEffect(() => {
        const onNotification = (event: Event) => {
            if (['chat', 'handoff'].includes((event as CustomEvent<NotificationBroadcast>).detail.item.kind)) {
                router.reload({ only: INBOX_PROPS, reset: ['conversations'] });
            }
        };

        window.addEventListener(NOTIFICATION_EVENT, onNotification);

        return () => window.removeEventListener(NOTIFICATION_EVENT, onNotification);
    }, []);

    const searching = filters.q !== '';

    // Picking a section leaves search; typing a search looks through every section. Handled chats open on today's.
    const visit = (section: InboxSection, topic: QuestionTopic | null = null, q = '', period: DonePeriod | null = null, lead: LeadFilterValue | null = null) => {
        router.get(
            route('inbox.index'),
            { section, ...(topic ? { topic } : {}), ...(q ? { q } : {}), ...(period && period !== 'today' ? { period } : {}), ...(lead ? { lead } : {}) },
            { preserveState: true, preserveScroll: true, replace: true, only: INBOX_PROPS, reset: ['conversations'] },
        );
    };

    const sheet = <ImportChatSheet open={importOpen} onOpenChange={setImportOpen} />;

    if (!hasAnyChats) {
        return (
            <Page>
                <PageHeader back={isClinic || isResponder ? undefined : { href: route('more'), label: t('More'), mobileOnly: true }} title={t('Chats')} />
                {setup && <SetupCard setup={setup} />}
                <EmptyState
                    icon={<MessagesSquare />}
                    title={isClinic ? t('Patient chats in one place') : isResponder ? t('Customer chats in one place') : t('Sort buyer chats in one place')}
                    description={
                        hasConnections && isResponder
                            ? t('New Instagram and Facebook messages from customers will appear here by themselves.')
                            : hasConnections && isClinic
                            ? t('New Instagram and Facebook messages from patients will appear here by themselves.')
                            : hasConnections
                              ? t('New Instagram and Facebook messages will appear here by themselves, sorted by what the buyer wants.')
                            : t('Connect Instagram and Facebook and new messages arrive here by themselves, already sorted.')
                    }
                    action={
                        <div className="flex flex-col gap-2.5 sm:flex-row">
                            {!hasConnections && can.manageShop && (
                                <LinkButton href={route('settings.channels')} icon={<Plug className="size-4.5" />}>
                                    {t('Connect accounts')}
                                </LinkButton>
                            )}
                            <Button variant={!hasConnections && can.manageShop ? 'secondary' : 'primary'} onClick={() => setImportOpen(true)} icon={<Download className="size-4.5" />}>
                                {t('Import a chat')}
                            </Button>
                        </div>
                    }
                />
                {sheet}
            </Page>
        );
    }

    return (
        <Page>
            <PageHeader
                back={isClinic || isResponder ? undefined : { href: route('more'), label: t('More'), mobileOnly: true }}
                title={t('Chats')}
                subtitle={openCount > 0 ? t(':count waiting for a reply', { count: openCount }) : t('All caught up')}
                actions={
                    <Button size="sm" variant={hasConnections ? 'secondary' : 'primary'} onClick={() => setImportOpen(true)} icon={<Download className="size-4" />}>
                        {t('Import a chat')}
                    </Button>
                }
            />

            {setup && <SetupCard setup={setup} />}

            {assistantSwitchedOff && hasConnections && <AssistantOffNote />}

            <div className="flex flex-col gap-6 lg:grid lg:grid-cols-[16rem_minmax(0,1fr)] lg:items-start lg:gap-8 xl:grid-cols-[18rem_minmax(0,1fr)]">
                <SectionNav current={searching ? null : filters.section} counts={counts} aiEnabled={aiEnabled} onSelect={(section) => visit(section)} />

                <div className="flex min-w-0 flex-col gap-4">
                    {connectNudge}
                    <SearchField
                        key={searching ? 'searching' : filters.section}
                        value={filters.q}
                        onSearch={(q) => visit(filters.section, searching ? null : filters.topic, q)}
                        placeholder={t('Search by name, phone or message')}
                        className="lg:max-w-md"
                    />

                    {searching && (
                        <p className="px-1 text-footnote text-fg-2" aria-live="polite">
                            {t(':count results in all chats', { count: resultCount ?? 0 })}
                        </p>
                    )}

                    {!searching && filters.section === 'questions' && (counts.questions > 0 || filters.topic) && (
                        <TopicFilter current={filters.topic} counts={counts.topics} total={counts.questions} onSelect={(topic) => visit('questions', topic)} />
                    )}

                    {!searching && filters.section === 'done' && periodCounts && (
                        <PeriodFilter current={filters.period ?? 'today'} counts={periodCounts} onSelect={(period) => visit('done', null, '', period)} />
                    )}

                    {(filters.lead !== null || leadCounts.hot + leadCounts.warm > 0) && (
                        <LeadFilter current={filters.lead} counts={leadCounts} onSelect={(lead) => visit(filters.section, filters.topic, filters.q, filters.period, lead)} />
                    )}

                    {conversations.data.length === 0 ? (
                        filters.lead !== null ? (
                            <EmptyState icon={<SearchX />} title={t('No leads here')} description={t('No chats in this list match the lead filter.')} />
                        ) : searching ? (
                            <EmptyState icon={<SearchX />} title={t('Nothing found')} description={t('No chats match “:q”.', { q: filters.q })} />
                        ) : filters.section === 'done' && filters.period !== 'all' && counts.done > 0 ? (
                            <EmptyState
                                icon={<CircleCheck />}
                                title={filters.period === 'yesterday' ? t('No chats finished yesterday') : filters.period === 'today' ? t('No chats finished today') : t('No chats finished in this period')}
                                description={t('Pick a longer period above to see earlier ones.')}
                            />
                        ) : (
                            <SectionEmpty section={filters.section} onImport={() => setImportOpen(true)} />
                        )
                    ) : (
                        <InfiniteScroll
                            data="conversations"
                            buffer={400}
                            itemsElement="#chat-cards"
                            // Handled chats are history: the next page loads with a button, not by scrolling.
                            manual={!searching && filters.section === 'done'}
                            next={({ fetch, loading, hasMore, manualMode }) =>
                                manualMode &&
                                hasMore && (
                                    <div className="flex justify-center pt-4">
                                        <Button variant="secondary" loading={loading} onClick={fetch}>
                                            {t('Show more')}
                                        </Button>
                                    </div>
                                )
                            }
                            loading={({ manualMode }) =>
                                !manualMode && (
                                    <div className="flex justify-center py-4 text-fg-3">
                                        <Spinner />
                                    </div>
                                )
                            }
                        >
                            <ul id="chat-cards" className={cn('grid grid-cols-1 gap-2.5', filters.section === 'done' ? 'md:grid-cols-2 xl:grid-cols-3' : 'md:grid-cols-2 2xl:grid-cols-3')}>
                                {conversations.data.map((conversation) => (
                                    <li key={conversation.id} className="enter-fade">
                                        {conversation.status === 'done' ? (
                                            <HandledCard conversation={conversation} />
                                        ) : conversation.intent === 'order' ? (
                                            // The topic picks the card, whichever pile it is in (a handed-over order is still an order).
                                            <OrderCard conversation={conversation} />
                                        ) : conversation.intent !== 'return' ? (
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
        </Page>
    );
}

/** The four piles: a 2×2 grid of pills on phones (all visible, nothing scrolls off screen), a glass side widget on desktop. */
function SectionNav({ current, counts, aiEnabled, onSelect }: { current: InboxSection | null; counts: Props['counts']; aiEnabled: boolean; onSelect: (section: InboxSection) => void }) {
    const t = useT();
    const isClinic = useHasBookings();
    const isResponder = useIsResponder();
    // The assistant's piles show while it is on, or while something is still in them.
    // A clinic takes no orders and no returns, so it has no piles for them.
    const sections = SECTIONS.filter((section) => !(isClinic || isResponder) || (section.value !== 'orders' && section.value !== 'returns')).filter((section) =>
        section.onlyWhenFilled ? counts[section.value] > 0 || current === section.value : !section.assistant || aiEnabled || counts[section.value] > 0,
    );

    // A chat that just landed in another pile (e.g. the assistant handed it to a person) makes that pile's count glow for
    // a moment, so it is clear where it went.
    const previousCounts = useRef(counts);
    const [arrived, setArrived] = useState<InboxSection[]>([]);

    useEffect(() => {
        const grew = SECTIONS.map((section) => section.value).filter(
            (value) => value !== current && value !== 'done' && value !== 'mine' && counts[value] > previousCounts.current[value],
        );
        previousCounts.current = counts;

        if (grew.length === 0) {
            return;
        }

        setArrived(grew);
        const timer = window.setTimeout(() => setArrived([]), 4000);

        return () => window.clearTimeout(timer);
    }, [counts, current]);

    return (
        <nav aria-label={t('Sections')} className="lg:glass lg:sticky lg:top-6 lg:rounded-xl lg:p-2">
            <ul className={cn('grid auto-rows-fr grid-cols-2 gap-2.5 lg:flex lg:flex-col lg:gap-1.5', sections.length > 4 ? 'sm:grid-cols-3' : 'sm:grid-cols-4')}>
                {sections.map((section) => {
                    const active = current === section.value;
                    const count = counts[section.value];
                    // "Handled" is history, "AI is answering" is the assistant's and blocked buyers are answered whenever the
                    // team likes: not urgent work, so their counts are quiet.
                    const isWork = section.value !== 'done' && section.value !== 'ai' && section.value !== 'blocked';

                    return (
                        <li key={section.value} className={cn('flex min-w-0', section.value === 'done' && 'lg:mt-2 lg:border-t lg:border-separator lg:pt-2')}>
                            <button
                                type="button"
                                onClick={() => onSelect(section.value)}
                                aria-current={active ? 'page' : undefined}
                                className={cn(
                                    'group pressable flex min-h-11 w-full flex-1 items-center gap-1.5 rounded-xl px-3 py-1.5 text-left text-footnote leading-tight font-semibold transition-[background-color,color,box-shadow] duration-150',
                                    'lg:h-auto lg:gap-2.5 lg:rounded-xl lg:px-2 lg:py-2 lg:whitespace-normal',
                                    active
                                        ? 'bg-fg text-canvas lg:bg-surface/85 lg:text-fg lg:shadow-[0_1px_2px_rgb(0_0_0/0.05),inset_0_0_0_1px_var(--glass-well-edge)] lg:dark:bg-white/7'
                                        : 'bg-surface text-fg-2 shadow-card hover:text-fg lg:bg-transparent lg:shadow-none lg:hover:bg-fg/4.5',
                                )}
                            >
                                <ToneDot tone={section.tone} className="lg:hidden" />
                                <GlossIcon tone={section.tone} size="md" active={active} interactive className="hidden lg:flex">
                                    <section.icon strokeWidth={active ? 2.2 : 1.8} />
                                </GlossIcon>
                                <span className="min-w-0 flex-1 text-pretty lg:text-callout lg:font-semibold">{t(section.label)}</span>
                                {count > 0 && (
                                    <span
                                        className={cn(
                                            'min-w-5 shrink-0 rounded-full px-1.5 text-center text-caption font-semibold tabular-nums lg:min-w-6 lg:py-0.5',
                                            // Phones: the handled count is history, not work; dropping it keeps the label whole in a half-width pill.
                                            !isWork && 'max-lg:hidden',
                                            active && !isWork && 'bg-canvas/20 lg:bg-surface-2 lg:text-fg-2',
                                            active && isWork && 'bg-canvas/20 lg:bg-accent lg:text-accent-fg',
                                            !active && (isWork ? 'bg-accent text-accent-fg' : 'bg-surface-2 text-fg-3'),
                                            arrived.includes(section.value) && 'ring-4 ring-accent/30 motion-safe:animate-pulse',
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
        <div role="group" aria-label={t('Question topic')} className="flex flex-wrap gap-1.5">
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
                                'pressable inline-flex h-9 max-w-full items-center gap-1.5 rounded-full px-3 text-footnote font-semibold ring-1 transition-[background-color,color,box-shadow] duration-150 ring-inset',
                                active ? 'bg-fg text-canvas ring-transparent' : 'text-fg-2 ring-separator hover:bg-fg/4.5 hover:text-fg',
                            )}
                        >
                            {chip.tone && <ToneDot tone={chip.tone} className="size-1.5" />}
                            <span className="truncate">{chip.label}</span>
                            <span className="tabular-nums opacity-70">{chip.count}</span>
                        </button>
                    );
                })}
        </div>
    );
}

/** Hot or warm leads within the list that is open. */
function LeadFilter({ current, counts, onSelect }: { current: LeadFilterValue | null; counts: Record<LeadFilterValue, number>; onSelect: (lead: LeadFilterValue | null) => void }) {
    const t = useT();
    const chips: { value: LeadFilterValue | null; label: string; count: number | null; tone?: GlossTone }[] = [
        { value: null, label: t('All chats'), count: null },
        { value: 'hot', label: t('Hot'), count: counts.hot, tone: 'rose' },
        { value: 'warm', label: t('Warm'), count: counts.warm, tone: 'amber' },
    ];

    return (
        <div role="group" aria-label={t('Leads')} className="flex flex-wrap gap-1.5">
            {chips.map((chip) => {
                const active = current === chip.value;

                return (
                    <button
                        key={chip.value ?? 'all'}
                        type="button"
                        onClick={() => onSelect(chip.value)}
                        aria-pressed={active}
                        className={cn(
                            'pressable inline-flex h-9 max-w-full items-center gap-1.5 rounded-full px-3 text-footnote font-semibold ring-1 transition-[background-color,color,box-shadow] duration-150 ring-inset',
                            active ? 'bg-fg text-canvas ring-transparent' : 'text-fg-2 ring-separator hover:bg-fg/4.5 hover:text-fg',
                        )}
                    >
                        {chip.tone && <ToneDot tone={chip.tone} className="size-1.5" />}
                        <span className="truncate">{chip.label}</span>
                        {chip.count !== null && <span className="tabular-nums opacity-70">{chip.count}</span>}
                    </button>
                );
            })}
        </div>
    );
}

/** When handled chats were finished: today first, so the pile stays short. */
function PeriodFilter({ current, counts, onSelect }: { current: DonePeriod; counts: Record<DonePeriod, number>; onSelect: (period: DonePeriod) => void }) {
    const t = useT();

    return (
        <div role="group" aria-label={t('Finished')} className="flex flex-wrap gap-1.5">
            {DONE_PERIODS.map((period) => {
                const active = current === period.value;

                return (
                    <button
                        key={period.value}
                        type="button"
                        onClick={() => onSelect(period.value)}
                        aria-pressed={active}
                        className={cn(
                            'pressable inline-flex h-9 max-w-full items-center gap-1.5 rounded-full px-3 text-footnote font-semibold ring-1 transition-[background-color,color,box-shadow] duration-150 ring-inset',
                            active ? 'bg-fg text-canvas ring-transparent' : 'text-fg-2 ring-separator hover:bg-fg/4.5 hover:text-fg',
                        )}
                    >
                        <span className="truncate">{t(period.label)}</span>
                        <span className="tabular-nums opacity-70">{counts[period.value]}</span>
                    </button>
                );
            })}
        </div>
    );
}

/**
 * Every chat card reads top to bottom the same way: what kind of chat it is, what the buyer wants in one line,
 * what they actually wrote, and what to do next.
 */
function CardShell({ conversation, children, footer, headline, aside, quiet = false }: { conversation: ChatCardData; children?: ReactNode; footer?: ReactNode; headline?: ReactNode; aside?: ReactNode; quiet?: boolean }) {
    const t = useT();
    const meta = intentMeta(conversation.intent);
    const hasTeam = usePage<{ hasTeam?: boolean }>().props.hasTeam === true;
    // Waiting for someone from the team, and nobody has taken it yet.
    const free = hasTeam && conversation.status === 'open' && conversation.handler === 'person' && conversation.claim === null;

    return (
        <article className="flex h-full flex-col rounded-xl bg-surface shadow-card" style={{ '--tone': GLOSS[meta.tone] } as CSSProperties}>
            <Link prefetch href={route('inbox.show', conversation.id)} className={cn('group flex flex-1 flex-col rounded-t-xl p-3.5 transition-colors duration-100 last:rounded-b-xl hover:bg-surface-2/40', quiet ? 'gap-1.5' : 'gap-2.5')}>
                <div className="flex items-center gap-2">
                    <span
                        className={cn(
                            'flex shrink-0 items-center justify-center rounded-md icon-tile',
                            'size-6 [&_svg]:size-3.5',
                        )}
                        aria-hidden="true"
                    >
                        <meta.icon strokeWidth={2.2} />
                    </span>
                    <span className="min-w-0 text-caption leading-tight font-semibold text-pretty text-fg-2">{t(meta.label)}</span>
                    <span className="ml-auto shrink-0 text-caption text-fg-3 tabular-nums">{conversation.createdAt}</span>
                    <ChevronRight className="size-3.5 shrink-0 text-fg-3 transition-transform duration-150 group-hover:translate-x-0.5" aria-hidden="true" />
                </div>

                <div className="flex items-start gap-3">
                    <h3 className={cn('min-w-0 flex-1 text-pretty', quiet ? 'line-clamp-2 text-footnote font-medium text-fg-2' : 'text-callout font-semibold text-fg')}>{headline ?? conversation.summary}</h3>
                    {aside}
                </div>

                {children}
            </Link>
            {(footer || free) && (
                <div className="flex flex-wrap items-center gap-2 border-t border-separator px-2 py-1.5">
                    {free && <AnswerButton id={conversation.id} />}
                    {footer}
                </div>
            )}
        </article>
    );
}

/** What the buyer wrote, as an incoming chat bubble, signed with who and where. */
function BuyerMessage({ conversation }: { conversation: ChatCardData }) {
    const person = usePersonLabel();

    if (!conversation.preview) {
        return null;
    }

    return (
        <figure className="flex flex-col items-start gap-1">
            <blockquote className="max-w-[92%] rounded-lg rounded-tl-sm bg-surface-2 px-3 py-2 text-footnote text-fg">
                {/* Clamped inside the padding, so a fourth line never peeks out under the bubble. */}
                <span className="line-clamp-3">{conversation.preview}</span>
            </blockquote>
            <figcaption className="flex min-w-0 max-w-full flex-wrap items-center gap-x-2 gap-y-1 px-0.5 text-caption text-fg-3">
                <span className="max-w-full truncate font-medium text-fg-2">{conversation.buyerName ?? person}</span>
                <ChannelLabel channel={conversation.channel} className="shrink-0" />
                <LeadStatusBadge status={conversation.leadStatus} />
                {conversation.isRisky && <RiskNote />}
                <HandlerChip conversation={conversation} />
            </figcaption>
        </figure>
    );
}

/** Who has the chat: why it needs a person, or that the AI assistant is on it. */
function HandlerChip({ conversation }: { conversation: ChatCardData }) {
    const t = useT();
    const hasTeam = usePage<{ hasTeam?: boolean }>().props.hasTeam === true;

    if (conversation.status !== 'open') {
        return null;
    }

    // Who has it matters more than why it came to the team.
    if (hasTeam && conversation.claim) {
        return (
            <span className={cn('inline-flex max-w-full min-w-0 items-center gap-1 rounded-full px-2 py-0.5 text-caption font-semibold', conversation.claim.mine ? 'bg-success-soft text-success' : 'bg-accent-soft text-accent')}>
                <UserCheck className="size-3 shrink-0" aria-hidden="true" />
                <span className="truncate">{conversation.claim.mine ? t('You are answering') : t(':name is answering', { name: conversation.claim.name })}</span>
            </span>
        );
    }

    if (conversation.blocked) {
        return (
            <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-surface-2 px-2 py-0.5 text-caption font-semibold text-fg-2">
                <Ban className="size-3" aria-hidden="true" />
                {t('Blocked from AI')}
            </span>
        );
    }

    if (conversation.needsReview) {
        return (
            <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-warning-soft px-2 py-0.5 text-caption font-semibold text-warning">
                <LifeBuoy className="size-3" aria-hidden="true" />
                {t(':count AI replies', { count: conversation.aiReplies })}
            </span>
        );
    }

    if (conversation.handoff) {
        return (
            <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-danger-soft px-2 py-0.5 text-caption font-semibold text-danger">
                <Hand className="size-3" aria-hidden="true" />
                {conversation.handoff.label}
            </span>
        );
    }

    if (conversation.handler === 'ai' && conversation.isImported) {
        return (
            <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-accent-soft px-2 py-0.5 text-caption font-semibold text-accent">
                <Bot className="size-3" aria-hidden="true" />
                {t('AI is answering')}
            </span>
        );
    }

    return null;
}

function RiskNote() {
    const t = useT();

    return (
        <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-warning-soft px-2 py-0.5 text-caption font-semibold text-warning">
            <TriangleAlert className="size-3" aria-hidden="true" />
            {t('Often refuses')}
        </span>
    );
}

/** Orders: the amount is the headline number, and the footer says plainly whether it can go out. */
function OrderCard({ conversation }: { conversation: ChatCardData }) {
    const t = useT();
    const catalog = useCatalog();
    const missingLabel = (field: MissingField) => (field === "size" ? catalog.first : field === "color" ? catalog.second : t(MISSING_LABELS[field]));
    const locale = useLocale();
    const missing = conversation.missing ?? [];

    return (
        <CardShell
            conversation={conversation}
            aside={conversation.total !== null && <span className="shrink-0 text-headline text-fg tabular-nums">{formatMoney(conversation.total, locale)}</span>}
            footer={
                missing.length === 0 ? (
                    <span className="ml-1.5 inline-flex h-7 items-center gap-1.5 rounded-full bg-success-soft px-2.5 text-caption font-semibold text-success">
                        <CircleCheck className="size-3.5" aria-hidden="true" />
                        {t('Ready to send')}
                    </span>
                ) : (
                    <>
                        <span className="ml-1.5 text-caption font-semibold text-warning">{t('Still needed')}</span>
                        {missing.map((field) => (
                            <span key={field} className="inline-flex h-6 items-center rounded-full bg-warning-soft px-2 text-caption font-medium text-fg">
                                {missingLabel(field)}
                            </span>
                        ))}
                    </>
                )
            }
        >
            <BuyerMessage conversation={conversation} />
        </CardShell>
    );
}

/** A colleague is answering it: theirs to finish. */
function isColleagues(conversation: ChatCardData): boolean {
    return conversation.claim !== null && !conversation.claim.mine;
}

/** Questions: what the buyer asks, ready to open and answer (an AI suggestion is one press away in the chat). */
function QuestionCard({ conversation }: { conversation: ChatCardData }) {
    const t = useT();
    const alsoAsks = conversation.tags.filter((tag) => tag !== 'order' && tag !== 'return' && tag !== conversation.intent);

    return (
        <CardShell conversation={conversation} footer={!isColleagues(conversation) && <MarkDoneButton id={conversation.id} />}>
            {alsoAsks.length > 0 && (
                <p className="-mt-1 text-caption text-fg-2">
                    <span className="text-fg-3">{t('Also asks about')}:</span> {alsoAsks.map((tag) => t(intentMeta(tag).tab)).join(', ')}
                </p>
            )}
            <BuyerMessage conversation={conversation} />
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
                    <LinkButton href={route('inbox.show', conversation.id)} size="sm" className="h-8 px-3 text-caption">
                        {t('Open the chat')}
                    </LinkButton>
                    {!isColleagues(conversation) && <MarkDoneButton id={conversation.id} />}
                </>
            }
        >
            <BuyerMessage conversation={conversation} />
        </CardShell>
    );
}

function HandledCard({ conversation }: { conversation: ChatCardData }) {
    return (
        <CardShell conversation={conversation} quiet>
            {conversation.leadStatus && <LeadStatusBadge status={conversation.leadStatus} className="self-start" />}
        </CardShell>
    );
}

/** "I will answer": the chat is this person's, for everyone to see, and it opens. */
function AnswerButton({ id }: { id: number }) {
    const t = useT();
    const [busy, setBusy] = useState(false);

    return (
        <Button
            size="sm"
            loading={busy}
            onClick={() => router.post(route('inbox.take-over', id), { open: true }, { onStart: () => setBusy(true), onFinish: () => setBusy(false) })}
            icon={<Hand className="size-3.5" />}
            className="h-8 px-3 text-caption"
        >
            {t('I will answer')}
        </Button>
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
            icon={<CircleCheck className="size-3.5" />}
            className="h-8 px-2.5 text-caption"
        >
            {t('Mark as done')}
        </Button>
    );
}

function SectionEmpty({ section, onImport }: { section: InboxSection; onImport: () => void }) {
    const t = useT();
    const meta = SECTIONS.find((entry) => entry.value === section) ?? SECTIONS[0];
    const isClinic = useHasBookings();
    const isResponder = useIsResponder();

    const copy: Record<InboxSection, { title: string; description: string }> = {
        mine: { title: t('You have not taken any chats'), description: t('Press “I will answer” on a chat and it shows up here. You can answer several at once.') },
        person: { title: t('Nobody is waiting for a person'), description: t('When a buyer asks for a person, or the assistant needs help, the chat comes here.') },
        review: {
            title: t('No long AI chats'),
            description: t('When the assistant has answered one buyer many times, the chat comes here so you can check it, take over or block the buyer from AI replies.'),
        },
        blocked: { title: t('Nobody is blocked'), description: t('Buyers you block from AI replies wait here. Only people answer them, whenever you like.') },
        ai: { title: t('The assistant is not answering anyone'), description: t('New Instagram and Facebook chats it is answering show up here. You can take over any of them.') },
        orders: { title: t('No orders waiting'), description: t('Chats where a buyer wants to buy show up here, with what is still missing.') },
        questions: {
            title: t('No questions waiting'),
            description: isResponder ? t('Questions about your services and prices land here with a reply ready to copy.') : isClinic ? t('Questions about services, prices and visits land here with a reply ready to copy.') : t('Questions about sizes, prices, stock and delivery land here with a reply ready to copy.'),
        },
        returns: { title: t('No returns or problems'), description: t('Exchange requests and complaints are kept here so they never get lost.') },
        done: { title: t('Nothing handled yet'), description: t('Chats you mark as finished move here.') },
    };

    return (
        <EmptyState
            icon={<meta.icon />}
            title={copy[section].title}
            description={copy[section].description}
            action={
                section !== 'done' && (
                    <Button variant="secondary" onClick={onImport} icon={<Download className="size-4.5" />}>
                        {t('Import a chat')}
                    </Button>
                )
            }
        />
    );
}

/** Chats come in but nobody answers until the owner switches the assistant on: say so where the chats are. */
function AssistantOffNote() {
    const t = useT();

    return (
        <div className="mb-6 flex flex-col gap-3 rounded-xl bg-surface p-4 shadow-card sm:flex-row sm:items-center sm:gap-4 sm:p-5">
            <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-surface-2 text-fg-2">
                <Bot className="size-5" aria-hidden="true" />
            </span>
            <div className="min-w-0 flex-1">
                <p className="text-callout font-semibold text-fg">{t('The AI assistant is off')}</p>
                <p className="text-footnote text-pretty text-fg-2">{t('Buyers wait for your team to answer. Turn it on and it replies in seconds, day and night.')}</p>
            </div>
            <LinkButton href={route('settings.ai')} size="sm" className="shrink-0">
                {t('Turn it on')}
            </LinkButton>
        </div>
    );
}
