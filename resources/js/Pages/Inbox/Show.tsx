import { confirmDialog, copyDialog } from '@/Components/ui/Dialogs';
import { ConsentBadge, type Consent } from '@/Components/inbox/consent';
import { Link, router, useHttp, usePage, usePoll } from '@inertiajs/react';
import { Ban, Bot, CalendarDays, CalendarPlus, Check, ChevronRight, CircleCheck, ClipboardPaste, Clock, Copy, ExternalLink, Hand, ImageIcon, LifeBuoy, MapPin, MessageCircle, MessageSquareQuote, Paperclip, Phone, RotateCcw, ScanSearch, Send, ShoppingBag, Sparkles, Trash2, TriangleAlert, Unplug, UserCheck, UserPlus, UserRound } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { ChannelLabel, INTENTS, IntentBadge, intentMeta, type ChatChannel, type ChatClaim, type ChatIntent, type InboxSection } from '@/Components/inbox/shared';
import { LeadLevelMenu, LeadStatusBadge, type LeadLevel, type LeadStatus } from '@/Components/inbox/leads';
import { SavedRepliesSheet, type SavedReplies } from '@/Components/inbox/SavedRepliesSheet';
import { StatusBadge, type OrderStatus } from '@/Components/orders/shared';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { Badge } from '@/Components/ui/Badge';
import { Button, LinkButton } from '@/Components/ui/Button';
import { Group, Row } from '@/Components/ui/Group';
import { MenuSelect, type MenuSelectOption } from '@/Components/ui/MenuSelect';
import { cn } from '@/lib/cn';
import { useCatalog } from '@/lib/catalog';
import { useLocale, useT } from '@/lib/i18n';
import { useHasBookings, useIsResponder, useIsShop, usePersonLabel } from '@/lib/shop';
import { formatMoney } from '@/lib/money';

type StockState = 'in' | 'low' | 'out' | 'choose' | 'missing';
type Attachment = 'image' | 'video' | 'audio' | 'file' | 'sticker';

type ContextKind = 'story_reply' | 'story_mention' | 'post_share' | 'reel_share' | 'ad' | 'post' | 'comment';

/** Same wording as the server's ChatPresenter::CONTEXT_LABELS. */
const CONTEXT_LABELS: Record<ContextKind, string> = {
    story_reply: 'Replied to your story',
    story_mention: 'Mentioned you in a story',
    post_share: 'Shared your post',
    reel_share: 'Shared your reel',
    ad: 'Came from your ad',
    post: 'Came from your post',
    comment: 'Commented on your post',
};

const ATTACHMENT_LABELS: Record<Attachment, string> = {
    image: 'Photo',
    video: 'Video',
    audio: 'Voice message',
    file: 'File',
    sticker: 'Sticker',
};
type MissingField = 'product' | 'size' | 'color' | 'phone' | 'address';

interface ChatItem {
    productId: number | null;
    name: string;
    size: string | null;
    color: string | null;
    quantity: number;
    price: number | null;
    stock: StockState;
    available: number | null;
    sizesInStock: string[];
}

interface ChatDetail {
    id: number;
    channel: ChatChannel;
    status: 'open' | 'done';
    intent: ChatIntent;
    tags: ChatIntent[];
    buyerName: string | null;
    summary: string;
    confidence: number;
    analyzer: string;
    messages: {
        author: string | null;
        fromShop: boolean;
        text: string;
        time: string | null;
        attachment?: Attachment;
        sentBy?: string;
        byAssistant?: boolean;
        /** Shown the moment it is sent, before the server confirms it went out (client-side only). */
        pending?: boolean;
        /** A comment under a post (not a direct message). */
        comment?: boolean;
        /** Saved photos, videos, voice notes and files; url is a short-lived private link (null when it could not be saved). */
        media?: { id: string; type: Attachment; url: string | null }[];
        /** What the message answers: a story, a shared post or reel, an ad, the post a comment is under. */
        context?: { kind: ContextKind; title: string | null; caption: string | null; permalink: string | null; imageUrl: string | null };
        /** The earlier message this one replies to; text is null when that message is not in the chat. */
        quote?: { fromShop: boolean | null; text: string | null };
        /** The product(s) recognised in the photo or post. */
        recognised?: { by: 'photo' | 'video' | 'post' | 'website'; names: string[] } | null;
    }[];
    /** Imported threads: messages before this index are history (an earlier request). */
    requestFrom: number;
    isImported: boolean;
    /** How a reply reaches the buyer. */
    reach: { canSend: boolean; viaComment: boolean; humanAgent: boolean; pasted: boolean; account: string | null; windowClosed: boolean; disconnected: boolean; isDemo: boolean; whatsapp: boolean };
    phone: string | null;
    phoneE164: string | null;
    city: string | null;
    address: string | null;
    items: ChatItem[];
    total: number | null;
    missing: MissingField[];
    customer: { id: number; name: string; isRisky: boolean; refusedCount: number; isLead: boolean; leadLevel: LeadLevel | null; leadReason: string | null; chatsCount: number } | null;
    /** A hot or warm lead, or already a client. */
    leadStatus: LeadStatus | null;
    /** A clinic's visits booked from this chat. */
    appointments: { id: number; date: string; time: string; serviceName: string | null; doctorName: string | null; status: string }[];
    /** A clinic only: whether the patient lets the AI read their messages. */
    consent: Consent | null;
    /** The order made from this chat. */
    order: { id: number; number: number; status: OrderStatus } | null;
    date: string;
    /** The inbox pile it is in (for the way back). */
    section: InboxSection;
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
    /** A person has the chat and can hand it back to the assistant ("Let AI answer"). */
    canResumeAi: boolean;
}

const MISSING_LABELS: Record<MissingField, string> = {
    product: 'Which item',
    size: 'Size',
    color: 'Color',
    phone: 'Phone number',
    address: 'Delivery address',
};

/** Whether the team may ask the AI for a reply, and why not: this month's AI replies are used up. */
interface AiDrafts {
    allowed: boolean;
    reason: 'used_up' | 'no_consent' | null;
}

export default function InboxShow({ conversation, canDelete, aiDrafts, savedReplies }: { conversation: ChatDetail; canDelete: boolean; aiDrafts: AiDrafts; savedReplies: SavedReplies }) {
    const isClinic = useHasBookings();
    const isShop = useIsShop();
    const t = useT();
    const done = conversation.status === 'done';

    // A chat opened from a list may be the copy fetched while the pointer was on it: what was written since is not in it.
    useEffect(() => {
        router.reload({ only: ['conversation'] });
    }, [conversation.id]);

    // New messages arrive live (the `conversation` prop). This only catches what a dropped connection missed.
    usePoll(15_000, { only: ['conversation'] });

    const update = (changes: { intent?: ChatIntent; status?: 'open' | 'done' }) => {
        router.patch(route('inbox.update', conversation.id), changes, {
            preserveScroll: true,
            // Finished: back to all chats, for the next one. The assistant answers this buyer again next time.
            onSuccess: () => {
                if (changes.status === 'done') {
                    router.visit(route('inbox.index'));
                }
            },
        });
    };

    const destroy = async () => {
        if (await confirmDialog({ message: t('Delete this chat? This cannot be undone.'), confirmLabel: t('Delete') })) {
            router.delete(route('inbox.destroy', conversation.id));
        }
    };

    return (
        <Page>
            <PageHeader
                back={{ href: route('inbox.index', { section: conversation.section }), label: t('Chats') }}
                title={conversation.buyerName ?? t('Chat')}
                subtitle={
                    <span className="inline-flex flex-wrap items-center gap-x-2">
                        <ChannelLabel channel={conversation.channel} className="text-callout text-fg-2" />
                        <span aria-hidden="true">·</span>
                        <span>{conversation.date}</span>
                    </span>
                }
            />

            {/* Phones and tablets: one column at a readable width, the chat as wide as the cards around it.
                From 1280px: the chat stays in view on the left and takes the spare width (up to a comfortable 42rem);
                beside it the sale (what the AI understood, the order, the items) above the buyer. From 1800px, when there is
                room for all three, the sale and the buyer sit side by side.
                The side columns are display:contents below 1280px so order-* interleaves their cards around the chat. */}
            <div className="flex w-full max-w-2xl flex-col gap-4 sm:gap-5 xl:grid xl:max-w-none xl:grid-cols-[minmax(22rem,42rem)_26rem] xl:items-start xl:gap-6 min-[112.5rem]:grid-cols-[minmax(24rem,42rem)_24rem_22rem]">
                <Thread conversation={conversation} aiDrafts={aiDrafts} savedReplies={savedReplies} done={done} onStatus={(status) => update({ status })} />

                <div className="contents xl:flex xl:flex-col xl:gap-4">
                    {/* A patient who has not agreed: nothing is sorted, so there is nothing to show. */}
                    {(conversation.consent === null || conversation.consent.answer === 'granted') && <AnalysisCard conversation={conversation} onMove={(intent) => update({ intent })} />}

                    {isShop && <OrderLink conversation={conversation} />}

                    {isClinic && <AppointmentsCard conversation={conversation} />}

                    {isShop && conversation.items.length > 0 && <ItemsCard items={conversation.items} total={conversation.total} />}
                </div>

                <div className="contents xl:flex xl:flex-col xl:gap-4">
                    {isShop && conversation.customer?.isRisky && (
                        <div role="note" className="order-1 flex items-start gap-3 rounded-xl bg-warning-soft p-4 text-warning xl:order-0">
                            <TriangleAlert className="mt-0.5 size-5 shrink-0" aria-hidden="true" />
                            <div>
                                <p className="text-callout font-semibold">{t('This buyer sent back :count orders', { count: conversation.customer.refusedCount })}</p>
                                <p className="mt-0.5 text-footnote text-fg-2">{t('They did not accept the parcel or returned it later. Ask them to pay before you send the next order, so you do not lose the delivery cost again.')}</p>
                            </div>
                        </div>
                    )}

                    <BuyerCard conversation={conversation} />

                    {conversation.customer && <LeadCard conversation={conversation} customer={conversation.customer} />}

                    {canDelete && (
                        <Button variant="danger-soft" onClick={destroy} icon={<Trash2 className="size-4.5" />} className="order-last self-start xl:order-0">
                            {t('Delete chat')}
                        </Button>
                    )}
                </div>
            </div>
        </Page>
    );
}

/** Up to two initials for the buyer's avatar. */
function initials(name: string | null): string {
    const words = (name ?? '').trim().split(/\s+/).filter(Boolean);

    return words
        .slice(0, 2)
        .map((word) => word[0])
        .join('')
        .toLocaleUpperCase();
}

/**
 * The chat as a messenger: messages on top, the suggested reply docked underneath like a compose box,
 * and the actions (copy, open in the app, done) right below it, so reading, answering and closing
 * happen in one straight line. On desktop it is sticky and fits on screen under the page title, reply box included;
 * long chats scroll inside it, starting at the latest message.
 */
function Thread({ conversation, aiDrafts, savedReplies, done, onStatus }: { conversation: ChatDetail; aiDrafts: AiDrafts; savedReplies: SavedReplies; done: boolean; onStatus: (status: 'open' | 'done') => void }) {
    const t = useT();
    const scroller = useRef<HTMLDivElement>(null);

    // Open at the latest message, and follow new ones as they arrive. Only the panel scrolls, never the page.
    useEffect(() => {
        const node = scroller.current;

        if (node) {
            node.scrollTop = node.scrollHeight;
        }
    }, [conversation.id, conversation.messages.length]);

    const earlier = conversation.messages.slice(0, conversation.requestFrom);
    const current = conversation.messages.slice(conversation.requestFrom);

    return (
        <section
            aria-label={t('Conversation')}
            className="order-2 flex w-full min-w-0 flex-col overflow-hidden rounded-xl bg-surface shadow-card xl:sticky xl:top-6 xl:order-0 xl:row-span-2 xl:h-[max(34rem,calc(100dvh-13rem))] min-[112.5rem]:row-span-1"
        >
            <HandlerBar conversation={conversation} />

            {conversation.consent && (
                <div className="flex shrink-0 flex-wrap items-center gap-x-2.5 gap-y-1 border-b border-separator px-4 py-2">
                    <ConsentBadge consent={conversation.consent} />
                    {conversation.consent.date && <span className="text-caption text-fg-3">{conversation.consent.date}</span>}
                    <Link href={route('patients.show', `c${conversation.id}`)} className="hit-area ml-auto text-footnote font-semibold text-accent hover:underline">
                        {t('Patient record')}
                    </Link>
                </div>
            )}

            {/* Messages scroll inside the panel, starting at the latest one. On phones the panel is capped to most of the
                screen, so a long chat does not push the reply box and the cards below it far down the page. On desktop the
                panel has a fixed height, so the reply box stays docked at the bottom like a messenger. */}
            <div
                ref={scroller}
                className="scroll-area flex max-h-[min(62dvh,40rem)] min-h-48 flex-1 flex-col gap-3 overflow-y-auto overscroll-contain px-3 py-4 min-[400px]:px-4 sm:gap-3.5 sm:px-5 sm:py-5 xl:max-h-none"
            >
                <div className="flex items-center gap-3" aria-hidden="true">
                    <span className="h-px flex-1 bg-separator" />
                    <span className="rounded-full bg-surface-2 px-3 py-1 text-caption font-semibold text-fg-2">{conversation.date}</span>
                    <span className="h-px flex-1 bg-separator" />
                </div>

                {/* An imported thread keeps what came before: quieter, above the current request. */}
                {earlier.length > 0 && (
                    <>
                        <div className="flex flex-col gap-3.5 opacity-60">
                            {groupMessages(earlier).map((group, index) => (
                                <MessageGroup key={`earlier-${index}`} messages={group} />
                            ))}
                        </div>
                        <div className="flex items-center gap-3">
                            <span className="h-px flex-1 bg-accent/30" />
                            <span className="rounded-full bg-accent-soft px-3 py-1 text-caption font-semibold text-accent">{t('New request')}</span>
                            <span className="h-px flex-1 bg-accent/30" />
                        </div>
                    </>
                )}

                {groupMessages(current).map((group, index) => (
                    <MessageGroup key={`current-${index}`} messages={group} />
                ))}
            </div>

            <Composer conversation={conversation} aiDrafts={aiDrafts} savedReplies={savedReplies} done={done} onStatus={onStatus} />
        </section>
    );
}

type Message = ChatDetail['messages'][number];

/** Consecutive messages from the same person form one group: one name, one avatar, stacked bubbles. */
function groupMessages(messages: Message[]): Message[][] {
    return messages.reduce<Message[][]>((groups, message) => {
        const last = groups.at(-1);

        if (last && last[0].author === message.author && last[0].fromShop === message.fromShop) {
            last.push(message);
        } else {
            groups.push([message]);
        }

        return groups;
    }, []);
}

function MessageGroup({ messages }: { messages: Message[] }) {
    const t = useT();
    const person = usePersonLabel();
    const first = messages[0];
    const mine = first.fromShop;
    const author = first.author ?? (mine ? t('You') : person);
    const time = messages.at(-1)?.time;
    // Replies sent from here say who on the team sent them.
    const sentBy = mine ? messages.find((message) => message.sentBy)?.sentBy : undefined;
    const byAssistant = mine && messages.some((message) => message.byAssistant);

    return (
        // Messenger proportions: bubbles at most ~30rem wide (85% on phones), a small avatar, tight runs of bubbles.
        <div className={cn('flex min-w-0 items-end gap-2', mine ? 'flex-row-reverse self-end' : 'self-start', 'max-w-[min(88%,30rem)] sm:max-w-[min(80%,30rem)]')}>
            {!mine && (
                <span
                    className="mb-px flex size-7 shrink-0 items-center justify-center rounded-full bg-[linear-gradient(135deg,#7088b0,#4a5a78)] text-[0.6875rem] font-semibold text-white shadow-[inset_0_1px_0_rgb(255_255_255/0.25)]"
                    aria-hidden="true"
                >
                    {initials(first.author) || <UserRound className="size-3.5" />}
                </span>
            )}
            <div className={cn('flex min-w-0 flex-col gap-0.5', mine ? 'items-end' : 'items-start')}>
                <span className="max-w-full px-1 pb-0.5 text-caption font-medium text-pretty text-fg-3">
                    {author}
                    {sentBy && <span className="font-normal"> ({sentBy})</span>}
                    {byAssistant && (
                        <span className="ml-1.5 inline-flex items-center gap-1 rounded-full bg-accent-soft px-1.5 py-px align-middle text-caption font-semibold text-accent">
                            <Bot className="size-3" aria-hidden="true" />
                            {t('AI')}
                        </span>
                    )}
                    {messages.at(-1)?.pending ? <span className="font-normal"> · {t('Sending…')}</span> : time && <span className="font-normal"> · {time}</span>}
                </span>
                {messages.map((message, index) => {
                    const isFirst = index === 0;
                    const isLast = index === messages.length - 1;
                    const media = message.media ?? [];
                    // A file that could not be saved still says what it was.
                    const unsavedLabel = message.attachment && !media.some((item) => item.url) ? message.attachment : null;

                    return (
                        <div key={index} className={cn('flex max-w-full flex-col gap-1', mine ? 'items-end' : 'items-start')}>
                            {message.quote && <QuotedMessage quote={message.quote} buyer={message.fromShop ? null : first.author} />}
                            {message.context && <ContextCard context={message.context} />}
                            {media.some((item) => item.url) && <MediaStrip media={media} />}
                            {(message.text !== '' || unsavedLabel) && (
                                <p
                                    className={cn(
                                        // Georgian letters run tall above and below the line: 1.45 line height keeps lines from touching.
                                        'max-w-full rounded-xl px-3.5 py-2 text-[0.9375rem] leading-[1.45] wrap-break-word whitespace-pre-line transition-opacity duration-200',
                                        message.pending && 'opacity-60',
                                        mine ? 'sheen bg-accent text-accent-fg' : 'bg-surface-2 text-fg shadow-[inset_0_0_0_1px_var(--line)]',
                                        // The corner nearest the speaker tightens through a run of bubbles, like a messenger.
                                        mine ? [!isFirst && 'rounded-tr-md', !isLast && 'rounded-br-md'] : [!isFirst && 'rounded-tl-md', !isLast && 'rounded-bl-md'],
                                    )}
                                >
                                    {message.comment && (
                                        <span className="mb-1 flex items-center gap-1.5 text-footnote font-semibold text-fg-2">
                                            <MessageCircle className="size-3.5" aria-hidden="true" />
                                            {t('Comment')}
                                        </span>
                                    )}
                                    {unsavedLabel && (
                                        <span className={cn('flex items-center gap-1.5 text-footnote font-semibold', message.text !== '' && 'mb-1', mine ? 'text-accent-fg/80' : 'text-fg-2')}>
                                            <Paperclip className="size-3.5" aria-hidden="true" />
                                            {t(ATTACHMENT_LABELS[unsavedLabel])}
                                        </span>
                                    )}
                                    {message.text}
                                </p>
                            )}
                            {message.recognised && message.recognised.names.length > 0 && (
                                <span className="inline-flex max-w-full items-center gap-1.5 rounded-full bg-success-soft px-2.5 py-1 text-caption font-semibold text-success">
                                    <ScanSearch className="size-3.5 shrink-0" aria-hidden="true" />
                                    <span className="truncate">
                                        {message.recognised.by === 'photo' ? t('Recognised in the photo') : message.recognised.by === 'video' ? t('Recognised in the video') : t('From the post')}: {message.recognised.names.join(', ')}
                                    </span>
                                </span>
                            )}
                        </div>
                    );
                })}
            </div>
        </div>
    );
}

/** The earlier message a message replies to, above its bubble like in Instagram and Messenger. */
function QuotedMessage({ quote, buyer }: { quote: NonNullable<Message['quote']>; buyer: string | null }) {
    const t = useT();
    const person = usePersonLabel();
    const whose = quote.fromShop === null ? null : quote.fromShop ? t('You') : (buyer ?? person);

    return (
        <div className="max-w-full min-w-0 rounded-lg border-l-2 border-accent/60 bg-surface-2/70 py-1 pr-3 pl-2.5">
            <p className="text-caption font-semibold text-fg-2">{whose ? t('Reply to: :name', { name: whose }) : t('Reply')}</p>
            <p className="line-clamp-2 text-footnote wrap-break-word text-fg-2">{quote.text ?? t('An earlier message that is not in this chat')}</p>
        </div>
    );
}

/**
 * A team's line on who is answering: a colleague (with "Answer instead"), this person, or nobody yet ("I will answer").
 * `children` are the chat's other actions; they are not offered on a colleague's chat.
 */
function TeamBar({ conversation, children }: { conversation: ChatDetail; children?: ReactNode }) {
    const t = useT();
    const [busy, setBusy] = useState(false);
    const { claim, handoff } = conversation;
    const waiting = claim === null;
    const colleague = claim !== null && !claim.mine;
    // "Taken over" only repeats that a person has it.
    const reason = handoff && handoff.reason !== 'taken_over' ? handoff.label : null;
    const title = claim === null ? (handoff ? t('Needs a person') : t('Nobody is answering this chat yet')) : claim.mine ? t('You are answering this chat') : t(':name is answering this chat', { name: claim.name });

    const post = (url: string, data: Record<string, boolean> = {}) => router.post(url, data, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) });
    const takeOver = route('inbox.take-over', conversation.id);

    const answerInstead = async () => {
        if (claim && (await confirmDialog({ title: t('Answer instead of :name?', { name: claim.name }), message: t('The chat becomes yours and :name can no longer write in it. Agree on it with them first.', { name: claim.name }), confirmLabel: t('Answer instead'), destructive: false }))) {
            post(takeOver, { instead: true });
        }
    };

    return (
        <div role="status" className={cn('flex shrink-0 flex-wrap items-center gap-x-2.5 gap-y-2 border-b border-separator px-4 py-2.5', waiting ? 'bg-danger-soft/60' : colleague ? 'bg-accent-soft/70' : 'bg-success-soft/70')}>
            <span className={cn('flex size-7 shrink-0 items-center justify-center rounded-full text-caption font-semibold', waiting ? 'bg-danger text-white' : colleague ? 'bg-accent text-accent-fg' : 'bg-success text-canvas')} aria-hidden="true">
                {waiting ? <Hand className="size-3.5" /> : colleague ? initials(claim.name) : <UserCheck className="size-3.5" />}
            </span>
            <p className="min-w-0 flex-[1_1_14rem] text-footnote text-fg-2">
                <span className="font-semibold text-fg">{title}</span>
                {reason && <> · {reason}</>}
                {(claim?.since ?? handoff?.at) && <span className="text-fg-3"> · {claim?.since ?? handoff?.at}</span>}
            </p>
            <div className="flex flex-wrap gap-2">
                {waiting && (
                    <Button size="sm" loading={busy} onClick={() => post(takeOver)} icon={<Hand className="size-4" />}>
                        {t('I will answer')}
                    </Button>
                )}
                {colleague && (
                    <Button size="sm" variant="secondary" loading={busy} onClick={answerInstead}>
                        {t('Answer instead')}
                    </Button>
                )}
                {claim?.mine && (
                    <Button size="sm" variant="secondary" loading={busy} onClick={() => post(route('inbox.release', conversation.id))}>
                        {t('Let a colleague answer')}
                    </Button>
                )}
                {!colleague && children}
            </div>
        </div>
    );
}

/**
 * Who has the chat, at the top of the thread: the AI assistant (with "Take over"), or a person and why it came to them.
 */
function HandlerBar({ conversation }: { conversation: ChatDetail }) {
    const hasTeam = usePage<{ hasTeam?: boolean }>().props.hasTeam === true;
    const isClinic = useHasBookings();
    const isResponder = useIsResponder();
    const t = useT();
    const [busy, setBusy] = useState<string | null>(null);

    const act = (name: string, method: 'post' | 'delete', url: string) =>
        router.visit(url, { method, preserveScroll: true, onStart: () => setBusy(name), onFinish: () => setBusy(null) });

    const blockButton = conversation.isImported && (
        <Button size="sm" variant="secondary" loading={busy === 'block'} onClick={() => act('block', 'post', route('inbox.block', conversation.id))} icon={<Ban className="size-4" />}>
            {t('Block from AI')}
        </Button>
    );

    const resumeButton = conversation.canResumeAi && (
        <Button size="sm" variant="secondary" loading={busy === 'resume'} onClick={() => act('resume', 'post', route('inbox.resume-ai', conversation.id))} icon={<Bot className="size-4" />}>
            {t('Let AI answer')}
        </Button>
    );

    // Shown even on a handled chat: the block lasts until someone lifts it.
    if (conversation.blocked) {
        return (
            <>
            {hasTeam && conversation.status === 'open' && <TeamBar conversation={conversation} />}
            <div className="flex shrink-0 flex-wrap items-center gap-x-2.5 gap-y-2 border-b border-separator bg-surface-2/70 px-4 py-2.5">
                <span className="flex size-7 shrink-0 items-center justify-center rounded-full bg-fg-2 text-canvas" aria-hidden="true">
                    <Ban className="size-3.5" />
                </span>
                <p className="min-w-0 flex-[1_1_14rem] text-footnote text-fg-2">
                    <span className="font-semibold text-fg">{t('Blocked from AI replies')}</span> · {t('The assistant never answers this buyer. Reply whenever you like.')}
                </p>
                <Button size="sm" variant="secondary" loading={busy === 'unblock'} onClick={() => act('unblock', 'delete', route('inbox.unblock', conversation.id))}>
                    {t('Unblock')}
                </Button>
            </div>
            </>
        );
    }

    if (conversation.status !== 'open') {
        return null;
    }

    if (hasTeam && (conversation.handler === 'person' || conversation.claim)) {
        return (
            <TeamBar conversation={conversation}>
                {resumeButton}
                {blockButton}
            </TeamBar>
        );
    }

    if (conversation.handoff) {
        return (
            <div className="flex shrink-0 flex-wrap items-center gap-x-2.5 gap-y-2 border-b border-separator bg-danger-soft/60 px-4 py-2.5">
                <span className="flex size-7 shrink-0 items-center justify-center rounded-full bg-danger text-white" aria-hidden="true">
                    <Hand className="size-3.5" />
                </span>
                <p className="min-w-0 flex-[1_1_14rem] text-footnote text-fg-2">
                    <span className="font-semibold text-fg">{t('Needs a person')}</span> · {conversation.handoff.label}
                    {conversation.handoff.at && <span className="text-fg-3"> · {conversation.handoff.at}</span>}
                </p>
                <div className="flex flex-wrap gap-2">
                    {resumeButton}
                    {blockButton}
                </div>
            </div>
        );
    }

    // Someone from the team has the chat (they wrote to the buyer, or the assistant was off then): offer to hand it back.
    if (conversation.canResumeAi) {
        return (
            <div className="flex shrink-0 flex-wrap items-center gap-x-2.5 gap-y-2 border-b border-separator bg-surface-2/70 px-4 py-2.5">
                <span className="flex size-7 shrink-0 items-center justify-center rounded-full bg-fg-2 text-canvas" aria-hidden="true">
                    <UserRound className="size-3.5" />
                </span>
                <p className="min-w-0 flex-[1_1_14rem] text-footnote text-fg-2">
                    <span className="font-semibold text-fg">{t('You are answering this chat')}</span> · {t('The assistant stays quiet until you let it answer again.')}
                </p>
                <div className="flex flex-wrap gap-2">
                    {resumeButton}
                    {blockButton}
                </div>
            </div>
        );
    }

    if (conversation.handler === 'ai' && conversation.isImported) {
        const takeOverButton = (
            <Button size="sm" variant="secondary" loading={busy === 'take'} onClick={() => act('take', 'post', route('inbox.take-over', conversation.id))} icon={<Hand className="size-4" />}>
                {t('Take over')}
            </Button>
        );

        if (conversation.needsReview) {
            return (
                <div className="flex shrink-0 flex-wrap items-center gap-x-2.5 gap-y-2 border-b border-separator bg-warning-soft/70 px-4 py-2.5">
                    <span className="flex size-7 shrink-0 items-center justify-center rounded-full bg-warning text-canvas" aria-hidden="true">
                        <LifeBuoy className="size-3.5" />
                    </span>
                    <p className="min-w-0 flex-[1_1_14rem] text-footnote text-fg-2">
                        <span className="font-semibold text-fg">{t('Might need help')}</span> ·{' '}
                        {t('The assistant has replied :count times in this chat. Check that the buyer is not going in circles or wasting AI replies.', { count: conversation.aiReplies })}
                    </p>
                    <div className="flex flex-wrap gap-2">
                        <Button size="sm" variant="secondary" loading={busy === 'fine'} onClick={() => act('fine', 'post', route('inbox.looks-fine', conversation.id))} icon={<Check className="size-4" />}>
                            {t('Looks fine')}
                        </Button>
                        {takeOverButton}
                        {blockButton}
                    </div>
                </div>
            );
        }

        return (
            <div className="flex shrink-0 flex-wrap items-center gap-x-2.5 gap-y-2 border-b border-separator bg-accent-soft/70 px-4 py-2.5">
                <span className="flex size-7 shrink-0 items-center justify-center rounded-full bg-accent text-accent-fg" aria-hidden="true">
                    <Bot className="size-3.5" />
                </span>
                <p className="min-w-0 flex-[1_1_14rem] text-footnote text-fg-2">
                    <span className="font-semibold text-fg">{t('The AI assistant is answering')}</span> · {isResponder ? t('It answers questions and hands the chat to you when the customer needs a person.') : isClinic ? t('It books visits itself and hands the chat to you when the patient needs a person.') : t('It hands the chat to you when the buyer asks for a person or an order is ready.')}
                </p>
                <div className="flex flex-wrap gap-2">
                    {takeOverButton}
                    {blockButton}
                </div>
            </div>
        );
    }

    return null;
}

/** What the message answers: a story, a shared post or reel, an ad, or the post a comment is under. */
function ContextCard({ context }: { context: NonNullable<Message['context']> }) {
    const t = useT();
    const text = context.title ?? context.caption;

    return (
        <div className="flex w-[min(18rem,100%)] items-center gap-3 rounded-xl bg-surface p-2 shadow-[inset_0_0_0_1px_var(--line)]">
            {context.imageUrl ? (
                <a href={context.imageUrl} target="_blank" rel="noopener noreferrer" className="shrink-0">
                    <img src={context.imageUrl} alt="" loading="lazy" decoding="async" className="size-14 rounded-lg object-cover" />
                </a>
            ) : (
                <span className="flex size-14 shrink-0 items-center justify-center rounded-lg bg-surface-2 text-fg-3" aria-hidden="true">
                    <ImageIcon className="size-5" />
                </span>
            )}
            <div className="min-w-0 flex-1">
                <p className="text-caption font-semibold text-fg-2">{t(CONTEXT_LABELS[context.kind])}</p>
                {text && <p className="line-clamp-2 text-footnote text-fg">{text}</p>}
                {context.permalink && (
                    <a href={context.permalink} target="_blank" rel="noopener noreferrer" className="hit-area mt-0.5 inline-flex items-center gap-1 text-caption font-semibold text-accent hover:underline">
                        {t('Open post')}
                        <ExternalLink className="size-3" aria-hidden="true" />
                    </a>
                )}
            </div>
        </div>
    );
}

/** Photos, videos, voice notes and files, shown the way they were sent. Pictures load lazily: long chats stay fast. */
function MediaStrip({ media }: { media: NonNullable<Message['media']> }) {
    const t = useT();

    return (
        <div className="flex max-w-full flex-wrap gap-1.5">
            {media.map((item) => {
                if (!item.url) {
                    return null;
                }

                if (item.type === 'image' || item.type === 'sticker') {
                    return (
                        <a key={item.id} href={item.url} target="_blank" rel="noopener noreferrer" className="pressable block overflow-hidden rounded-xl shadow-[inset_0_0_0_1px_var(--line)]">
                            <img src={item.url} alt={t('Photo')} loading="lazy" decoding="async" className={cn('object-cover', item.type === 'sticker' ? 'size-28 object-contain' : 'max-h-72 w-[min(16rem,62vw)]')} />
                        </a>
                    );
                }

                if (item.type === 'video') {
                    return <video key={item.id} src={item.url} controls preload="metadata" className="max-h-80 w-[min(16rem,62vw)] rounded-xl bg-black" />;
                }

                if (item.type === 'audio') {
                    return <audio key={item.id} src={item.url} controls preload="none" className="w-[min(16rem,100%)]" />;
                }

                return (
                    <a key={item.id} href={item.url} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-2 rounded-xl bg-surface-2 px-3.5 py-2.5 text-footnote font-semibold text-fg shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3">
                        <Paperclip className="size-4" aria-hidden="true" />
                        {t('File')}
                    </a>
                );
            })}
        </div>
    );
}

function Card({ title, aside, children, className }: { title?: ReactNode; aside?: ReactNode; children: ReactNode; className?: string }) {
    return (
        <section className={cn('flex flex-col gap-3 rounded-xl bg-surface p-4 shadow-card', className)}>
            {(title || aside) && (
                <div className="flex items-center justify-between gap-3">
                    {title && <h2 className="text-callout font-semibold text-fg">{title}</h2>}
                    {aside}
                </div>
            )}
            {children}
        </section>
    );
}

function AnalysisCard({ conversation, onMove }: { conversation: ChatDetail; onMove: (intent: ChatIntent) => void }) {
    const t = useT();
    const isClinic = useHasBookings();
    const isResponder = useIsResponder();
    const sorted = conversation.confidence === 100;

    return (
        <section className="glass order-first flex flex-col gap-3.5 rounded-xl p-4 xl:order-0">
            <div className="flex items-start justify-between gap-3">
                <IntentBadge intent={conversation.intent} />
                <Badge tone="accent" className="shrink-0">
                    <Sparkles className="size-3.5" aria-hidden="true" />
                    {conversation.analyzer === 'simulated' ? t('Demo AI') : t('AI')}
                </Badge>
            </div>

            <p className="text-callout leading-snug text-pretty text-fg">{conversation.summary}</p>

            {conversation.tags.length > 0 && (
                <div className="flex flex-wrap items-center gap-1.5">
                    <span className="text-footnote text-fg-3">{t('Also asks about')}</span>
                    {conversation.tags.map((tag) => (
                        <Badge key={tag}>{t(INTENTS.find((intent) => intent.value === tag)?.tab ?? 'Other')}</Badge>
                    ))}
                </div>
            )}

            {sorted && <p className="text-footnote text-fg-2">{t('Sorted by you')}</p>}

            <MenuSelect<ChatIntent>
                label={t('Wrong topic? Move it')}
                value={conversation.intent}
                onChange={onMove}
                groups={
                    isClinic || isResponder
                        ? [{ label: t('Questions'), options: INTENTS.filter((intent) => intent.value === 'price' || intent.value === 'info').map((intent) => topicOption(intent.value, t(intent.label))) }]
                        : [
                              { options: [topicOption('order', t('Orders'))] },
                              {
                                  label: t('Questions'),
                                  options: INTENTS.filter((intent) => intent.value !== 'order' && intent.value !== 'return').map((intent) => topicOption(intent.value, t(intent.label))),
                              },
                              { options: [topicOption('return', t('Returns'))] },
                          ]
                }
            />
        </section>
    );
}

/** The reply box docked under the messages: what is still missing, the editable draft, and the actions. */
function Composer({ conversation, aiDrafts, savedReplies, done, onStatus }: { conversation: ChatDetail; aiDrafts: AiDrafts; savedReplies: SavedReplies; done: boolean; onStatus: (status: 'open' | 'done') => void }) {
    const t = useT();
    const catalog = useCatalog();
    const missingLabel = (field: MissingField) => (field === "size" ? catalog.first : field === "color" ? catalog.second : t(MISSING_LABELS[field]));
    const [reply, setReply] = useState('');
    const [copied, setCopied] = useState(false);
    const [sending, setSending] = useState(false);
    const [sendError, setSendError] = useState<string | null>(null);
    const [savedOpen, setSavedOpen] = useState(false);
    const reach = conversation.reach;
    const aiAnswering = conversation.handler === 'ai' && conversation.isImported && !conversation.blocked && !done;
    // Only the owner manages the plan.
    const canManageShop = usePage().props.can.manageShop;
    const isClinic = useHasBookings();
    const isResponder = useIsResponder();
    const hasTeam = usePage<{ hasTeam?: boolean }>().props.hasTeam === true;
    // A colleague is answering: nothing can be sent from here until this person takes the chat.
    const colleague = conversation.claim && !conversation.claim.mine && !done ? conversation.claim.name : null;
    const claiming = useRef(false);
    const suggestion = useHttp<Record<string, never>, { reply: string | null }>({});
    const [suggestionNote, setSuggestionNote] = useState<string | null>(null);

    // Another chat: start fresh.
    useEffect(() => {
        setReply('');
        setSendError(null);
        setSuggestionNote(null);
    }, [conversation.id]);

    useEffect(() => {
        claiming.current = false;
    }, [conversation.id, conversation.claim === null]);

    // Starting to write takes a free chat, so colleagues see it before anything is sent. The server decides who was first.
    const claim = () => {
        if (!hasTeam || done || aiAnswering || conversation.claim || claiming.current) {
            return;
        }

        claiming.current = true;
        router.post(route('inbox.take-over', conversation.id), { quiet: true }, { async: true, preserveScroll: true, preserveState: true, showProgress: false, only: ['conversation'] });
    };

    // "AI suggestion": only on request, the assistant reads the chat and drafts what to write now. It fills the box to edit.
    const suggest = async () => {
        claim();
        setSuggestionNote(null);

        try {
            const { reply: drafted } = await suggestion.post(route('inbox.suggest', conversation.id));

            if (drafted) {
                setReply(drafted);
            } else {
                setSuggestionNote(t('Nothing to suggest for this chat right now. Write your own reply.'));
            }
        } catch {
            setSuggestionNote(t('Could not get a suggestion. Try again in a moment.'));
        }
    };

    // The message shows in the thread and the box clears at once, like a messenger; it settles when the server
    // confirms it went out, and comes back into the box (with the reason) if it could not be sent.
    const send = () => {
        const text = reply;
        let delivered = false;

        setSendError(null);
        setReply('');
        router.post(
            route('inbox.reply', conversation.id),
            { text },
            {
                preserveScroll: true,
                optimistic: (props) => {
                    const current = props.conversation as ChatDetail;
                    const author = [...current.messages].reverse().find((message) => message.fromShop)?.author ?? reach.account;

                    return { conversation: { ...current, messages: [...current.messages, { author, fromShop: true, text, time: null, pending: true }] } };
                },
                onStart: () => setSending(true),
                onSuccess: (page) => {
                    // The refusal is a one-time message of the session, and the live refresh that the colleague's own
                    // message causes at this very moment can use it up first. What the chat holds now does not lie.
                    const now = page.props.conversation as ChatDetail;
                    const latest = [...now.messages].reverse().find((message) => message.fromShop);

                    if (now.claim && !now.claim.mine && latest?.text.trim() !== text.trim()) {
                        setSendError(t(':name is already answering this chat. Your message was not sent.', { name: now.claim.name }));
                    } else {
                        delivered = true;
                    }
                },
                onError: (errors) => setSendError(errors.text ?? null),
                // Not sent (refused, or the connection dropped): the text goes back into the box unless something new was typed.
                onFinish: () => {
                    setSending(false);

                    if (!delivered) {
                        setReply((current) => (current === '' ? text : current));
                    }
                },
            },
        );
    };

    useEffect(() => {
        if (!copied) {
            return;
        }

        const timer = window.setTimeout(() => setCopied(false), 2000);

        return () => window.clearTimeout(timer);
    }, [copied]);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(reply);
            setCopied(true);
        } catch {
            void copyDialog({ title: t('Copy the reply'), text: reply });
        }
    };

    const whatsapp = conversation.phoneE164 ? `https://wa.me/${conversation.phoneE164.replace('+', '')}?text=${encodeURIComponent(reply)}` : null;
    const instagram =
        conversation.channel === 'instagram' && conversation.buyerName && /^[A-Za-z0-9._]+$/.test(conversation.buyerName) ? `https://ig.me/m/${conversation.buyerName}` : null;

    return (
        <div className="@container flex shrink-0 flex-col gap-2.5 border-t border-separator bg-surface-2/50 px-3 pt-3 pb-3.5 min-[400px]:px-4 sm:gap-3 sm:pt-3.5 sm:pb-4">
            <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
                <div className="flex min-w-0 flex-[1_1_8rem] flex-col gap-0.5">
                    <label htmlFor="chat-reply" className="text-footnote font-semibold text-fg-2">
                        {t('Your reply')}
                    </label>
                    {aiAnswering && <span className="text-footnote text-fg-3">{t('The assistant is answering this chat. Writing here takes it over.')}</span>}
                </div>
                <SavedRepliesSheet
                    open={savedOpen}
                    onOpenChange={setSavedOpen}
                    replies={savedReplies}
                    draft={reply}
                    // Into an empty box as it is; after something already typed, on a new line.
                    onPick={(text) => {
                        claim();
                        setReply((current) => (current.trim() === '' ? text : `${current.trimEnd()}
${text}`));
                    }}
                />
                <Button size="sm" variant="secondary" onClick={() => setSavedOpen(true)} icon={<MessageSquareQuote className="size-4 text-fg-2" />} className="shrink-0">
                    {t('Saved')}
                </Button>
                <Button
                    size="sm"
                    variant="secondary"
                    onClick={suggest}
                    loading={suggestion.processing}
                    disabled={!aiDrafts.allowed || colleague !== null}
                    icon={<Sparkles className="size-4 text-accent" />}
                    className="shrink-0"
                >
                    {t('AI suggestion')}
                </Button>
            </div>

            {/* Writing to buyers is what AI replies pay for. Sorting chats and creating sales with AI keep working. */}
            {!aiDrafts.allowed && (
                <p className="flex flex-wrap items-center gap-x-2 gap-y-1 rounded-xl bg-surface px-3 py-2.5 text-footnote text-fg-2 shadow-[inset_0_0_0_1px_var(--line)]">
                    <Sparkles className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                    <span className="min-w-0 flex-[1_1_14rem]">
                        {aiDrafts.reason === 'no_consent'
                            ? t('This patient has not agreed to AI, so it does not read this chat or suggest replies.')
                            : isClinic || isResponder
                            ? t('This month’s AI replies are used up, so AI reply suggestions are paused. The AI still sorts your chats.')
                            : t('This month’s AI replies are used up, so AI reply suggestions are paused. The AI still sorts your chats and helps create sales.')}
                    </span>
                    {canManageShop && aiDrafts.reason === 'used_up' && (
                        <Link href={route('settings.ai')} className="hit-area font-semibold text-accent hover:underline">
                            {t('Add AI replies')}
                        </Link>
                    )}
                </p>
            )}

            {conversation.missing.length > 0 && (
                <div className="flex flex-wrap items-center gap-1.5 rounded-xl bg-warning-soft px-3 py-2">
                    <span className="mr-1 text-footnote font-semibold text-pretty text-warning">{t('Still needed for the order')}</span>
                    {conversation.missing.map((field) => (
                        <Badge key={field} tone="warning" className="bg-surface/70">
                            {missingLabel(field)}
                        </Badge>
                    ))}
                </div>
            )}

            <div className="relative grid">
                <textarea
                id="chat-reply"
                rows={Math.min(8, Math.max(2, reply.split('\n').length))}
                value={reply}
                placeholder={suggestion.processing ? '' : t('Write a reply…')}
                aria-busy={suggestion.processing}
                readOnly={colleague !== null}
                onChange={(event) => {
                    claim();
                    setReply(event.target.value);
                }}
                onKeyDown={(event) => {
                    // Ctrl/⌘ + Enter sends, like in messengers on a computer.
                    if (event.key === 'Enter' && (event.metaKey || event.ctrlKey) && reach.canSend && colleague === null && reply.trim() !== '') {
                        event.preventDefault();
                        send();
                    }
                }}
                className="scroll-area max-h-60 resize-none rounded-xl border border-transparent bg-surface py-2.5 pr-11 pl-3.5 text-[max(16px,0.9375rem)] leading-[1.45] text-fg shadow-[inset_0_0_0_1px_var(--line)] outline-none transition-[border-color,box-shadow] duration-150 focus:border-accent focus:shadow-[0_0_0_4px_var(--accent-soft)] placeholder:text-fg-3"
            />
            {/* Copy: a small icon in the box's corner, for pasting into Instagram, WhatsApp or anywhere else. */}
            <button
                type="button"
                onClick={copy}
                disabled={reply.trim() === ''}
                aria-label={copied ? t('Copied') : t('Copy reply')}
                title={copied ? t('Copied') : t('Copy reply')}
                className="hit-area absolute top-1.5 right-1.5 flex size-8 items-center justify-center rounded-full text-fg-3 transition-colors duration-150 hover:bg-surface-2 hover:text-fg disabled:pointer-events-none disabled:opacity-40"
            >
                {copied ? <Check className="size-4 text-success" aria-hidden="true" /> : <Copy className="size-4" aria-hidden="true" />}
            </button>
            {/* The assistant is reading the chat: a placeholder until its draft arrives. */}
            {suggestion.processing && reply === '' && (
                <div className="pointer-events-none absolute inset-0 flex flex-col gap-2 px-3.5 py-2.5" aria-hidden="true">
                    <span className="inline-flex items-center gap-1.5 text-footnote font-semibold text-accent">
                        <Sparkles className="size-3.5 animate-pulse" />
                        {t('Writing a reply from the chat…')}
                    </span>
                    <span className="h-3 w-[85%] animate-pulse rounded-full bg-surface-3" />
                    <span className="h-3 w-[60%] animate-pulse rounded-full bg-surface-3" />
                </div>
            )}
            </div>

            {suggestionNote && (
                <p role="status" className="flex items-start gap-2 px-1 text-footnote text-fg-3">
                    <Sparkles className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    {suggestionNote}
                </p>
            )}
            {colleague && (
                <p className="flex items-start gap-2 rounded-xl bg-accent-soft/70 px-3.5 py-2.5 text-footnote text-pretty text-fg-2">
                    <UserCheck className="mt-0.5 size-4 shrink-0 text-accent" aria-hidden="true" />
                    {t(':name is answering, so you cannot write here. To write yourself, press “Answer instead” above.', { name: colleague })}
                </p>
            )}
            {sendError && (
                <p role="alert" className="flex items-start gap-2 rounded-xl bg-danger-soft px-3.5 py-2.5 text-footnote text-danger">
                    <TriangleAlert className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    {sendError}
                </p>
            )}
            {reach.viaComment && (
                <p className="flex items-start gap-2 px-1 text-footnote text-pretty text-fg-3">
                    <MessageCircle className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    {t('They wrote a comment, not a message: your reply goes to them privately, and a short “we sent you a message” appears under the comment.')}
                </p>
            )}
            {reach.humanAgent && (
                <p className="flex items-start gap-2 px-1 text-footnote text-pretty text-fg-3">
                    <Clock className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    {t('Their last message is more than 24 hours old: your reply goes out as a message from a person, which Meta allows for 7 days.')}
                </p>
            )}
            {reach.windowClosed && (
                <p className="flex items-start gap-2 px-1 text-footnote text-pretty text-fg-3">
                    <Clock className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    {reach.whatsapp
                        ? t('Their last message is more than 24 hours old. WhatsApp only lets apps reply within 24 hours, so answer in WhatsApp.')
                        : t('Their last message is more than 7 days old, so Meta only allows answering in the Instagram or Messenger app. Copy the reply and send it there.')}
                </p>
            )}
            {reach.pasted && (
                <p className="flex items-start gap-2 px-1 text-footnote text-pretty text-fg-3">
                    <ClipboardPaste className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    {t('This chat was pasted in, so it is not linked to an Instagram or Facebook conversation. Copy the reply and send it in the app.')}
                </p>
            )}
            {reach.disconnected && (
                <p className="flex items-start gap-2 px-1 text-footnote text-pretty text-fg-3">
                    <Unplug className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    {t('The account this chat came from is not connected right now.')}
                </p>
            )}

            {/* 40px actions: send (when Meta allows it), open in the buyer's app, close the chat. A narrow panel gives send
                its own row; from 32rem of panel width all of them share one row. */}
            <div className="flex flex-wrap gap-2">
                {/* Always there; when Meta does not allow sending from here, it stays greyed out and the line above says why. */}
                <Button
                    size="sm"
                    onClick={send}
                    loading={sending}
                    disabled={!reach.canSend || colleague !== null || reply.trim() === ''}
                    title={reach.canSend ? undefined : t('Sending from here is not possible for this chat')}
                    icon={<Send className="size-4" />}
                    className="h-10 w-full rounded-lg @lg:w-auto @lg:flex-[1.6_1_0%]"
                >
                    {reach.isDemo ? t('Send (demo)') : t('Send to :network', { network: conversation.channel === 'instagram' ? 'Instagram' : conversation.channel === 'whatsapp' ? 'WhatsApp' : 'Messenger' })}
                </Button>
                {whatsapp && (
                    <a href={whatsapp} target="_blank" rel="noopener noreferrer" className="pressable inline-flex h-10 min-w-0 flex-1 items-center justify-center gap-1.5 rounded-lg bg-[#25d366]/15 px-3 text-footnote font-semibold text-[#128c4a] hover:bg-[#25d366]/25 dark:text-[#4ade80]">
                        WhatsApp
                        <ExternalLink className="size-3.5" aria-hidden="true" />
                    </a>
                )}
                {instagram && !reach.canSend && (
                    <a href={instagram} target="_blank" rel="noopener noreferrer" className="pressable inline-flex h-10 min-w-0 flex-1 items-center justify-center gap-1.5 rounded-lg bg-surface-2 px-3 text-footnote font-semibold text-fg shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3">
                        Instagram
                        <ExternalLink className="size-3.5" aria-hidden="true" />
                    </a>
                )}
                {/* Last step after answering: close the chat (or bring a finished one back). */}
                {done ? (
                    <Button size="sm" variant="secondary" onClick={() => onStatus('open')} icon={<RotateCcw className="size-4" />} className="h-10 flex-1 rounded-lg">
                        {t('Reopen')}
                    </Button>
                ) : (
                    <Button size="sm" variant="secondary" disabled={colleague !== null} onClick={() => onStatus('done')} icon={<CircleCheck className="size-4" />} className="h-10 flex-1 rounded-lg">
                        {t('Finished')}
                    </Button>
                )}
            </div>
        </div>
    );
}

function ItemsCard({ items, total }: { items: ChatItem[]; total: number | null }) {
    const t = useT();
    const catalog = useCatalog();
    const locale = useLocale();

    return (
        <Card title={t('Items mentioned')} className="order-3 xl:order-0">
            <ul className="flex flex-col gap-3 [&>li+li]:border-t [&>li+li]:border-separator [&>li+li]:pt-3">
                {items.map((item, index) => (
                    <li key={index} className="flex items-start gap-3">
                        <div className="flex min-w-0 flex-1 flex-col gap-1">
                            <span className="text-callout font-medium text-fg">
                                {item.productId !== null ? (
                                    <Link prefetch href={route('products.edit', item.productId)} className="hit-area hover:text-accent">
                                        {item.name}
                                    </Link>
                                ) : (
                                    item.name
                                )}
                                {item.quantity > 1 && <span className="text-fg-3"> × {item.quantity}</span>}
                            </span>
                            <span className="text-footnote text-fg-3">{[item.size, item.color].filter(Boolean).join(' · ') || t("No :options given", { options: catalog.both.toLocaleLowerCase() })}</span>
                            <StockBadge item={item} />
                        </div>
                        {item.price !== null && <span className="shrink-0 text-callout font-semibold text-fg tabular-nums">{formatMoney(item.price * item.quantity, locale)}</span>}
                    </li>
                ))}
            </ul>
            {total !== null && items.length > 1 && (
                <div className="flex items-center justify-between border-t border-separator pt-3 text-callout">
                    <span className="text-fg-2">{t('Total')}</span>
                    <span className="font-semibold text-fg tabular-nums">{formatMoney(total, locale)}</span>
                </div>
            )}
        </Card>
    );
}

function StockBadge({ item }: { item: ChatItem }) {
    const t = useT();

    switch (item.stock) {
        case 'in':
            return <Badge tone="success" className="self-start">{t(':count in stock', { count: item.available ?? 0 })}</Badge>;
        case 'low':
            return <Badge tone="warning" className="self-start">{t('Only :count left', { count: item.available ?? 0 })}</Badge>;
        case 'out':
            return <Badge tone="danger" className="self-start">{t('Out of stock')}</Badge>;
        case 'choose':
            return (
                <Badge tone="neutral" className="self-start">
                    {item.sizesInStock.length > 0 ? t('In stock: :sizes', { sizes: item.sizesInStock.join(', ') }) : t('Ask which variant')}
                </Badge>
            );
        default:
            return <Badge tone="neutral" className="self-start">{t('No longer in the catalog')}</Badge>;
    }
}

/**
 * Who wrote. Buyers are saved automatically when the chat is pasted (as potential customers until they buy),
 * so this card mostly confirms who it is; the save button is only for chats with no name or phone in them.
 */
function BuyerCard({ conversation }: { conversation: ChatDetail }) {
    const t = useT();
    // A clinic has no customer pages and sends nothing to an address: just the name and phone.
    const isClinic = useHasBookings();
    const isShop = useIsShop();
    const isResponder = useIsResponder();
    const { can } = usePage().props;
    const customer = conversation.customer;
    const hasPage = isShop || (isResponder && can.customers);
    const footer = customer && isShop
        ? customer.isLead
            ? customer.chatsCount > 1
                ? t('Potential customer, wrote :count times. Saved automatically.', { count: customer.chatsCount })
                : t('Saved automatically as a potential customer, so they are not lost after you answer.')
            : t('Already a customer.')
        : undefined;

    return (
        <div className="order-4 flex flex-col gap-3 xl:order-0">
            <Group title={isClinic ? t('Patient') : isResponder ? t('Customer') : t('Buyer')} footer={footer}>
                <Row
                    icon={<UserRound />}
                    iconTint={customer?.isLead === false ? 'bg-success' : 'bg-[#7088b0]'}
                    label={customer?.name ?? conversation.buyerName ?? t('Name not given')}
                    detail={customer && isShop ? (customer.isLead ? t('Potential customer') : t('Customer')) : undefined}
                    href={customer && hasPage ? route('customers.show', customer.id) : undefined}
                />
                <Row icon={<Phone />} iconTint="bg-[#34c759]" label={conversation.phone ?? t('No phone in the chat')} href={conversation.phoneE164 ? `tel:${conversation.phoneE164}` : undefined} />
                {isShop && <Row icon={<MapPin />} iconTint="bg-[#ff9f0a]" label={conversation.address ?? t('No address in the chat')} detail={conversation.city ?? undefined} />}
            </Group>

            {!customer && isShop && (
                <Button variant="secondary" onClick={() => router.post(route('inbox.customer', conversation.id), {}, { preserveScroll: true })} icon={<UserPlus className="size-4.5" />}>
                    {t('Save as potential customer')}
                </Button>
            )}
        </div>
    );
}

/**
 * How interested the buyer is: what they want in a few words, the team's own say on it, and a tap for "they became a
 * client". Kept up to date by the chat's live props.
 */
function LeadCard({ conversation, customer }: { conversation: ChatDetail; customer: NonNullable<ChatDetail['customer']> }) {
    const t = useT();
    const isClinic = useHasBookings();
    const isShop = useIsShop();
    const { can } = usePage().props;
    const [busy, setBusy] = useState(false);

    return (
        <section className="order-4 flex flex-col gap-3 rounded-xl bg-surface p-4 shadow-card xl:order-0">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-callout font-semibold text-fg">{t('Lead')}</h2>
                <LeadStatusBadge status={conversation.leadStatus} />
            </div>
            {customer.isLead && customer.leadReason && <p className="text-footnote text-pretty text-fg-2">{customer.leadReason}</p>}
            {customer.isLead && <LeadLevelMenu level={customer.leadLevel} url={route('inbox.lead', conversation.id)} />}
            {customer.isLead && !isClinic && can.customers && (
                <Button
                    variant="secondary"
                    loading={busy}
                    icon={<UserCheck className="size-4.5" />}
                    onClick={() =>
                        router.patch(route('customers.stage', customer.id), { stage: 'customer' }, {
                            preserveScroll: true,
                            onStart: () => setBusy(true),
                            onFinish: () => setBusy(false),
                        })
                    }
                >
                    {isShop ? t('Became a customer') : t('Became a client')}
                </Button>
            )}
        </section>
    );
}

/** A clinic's visits from this chat, each opening in the calendar, and a button to book one for this patient. */
function AppointmentsCard({ conversation }: { conversation: ChatDetail }) {
    const t = useT();

    return (
        <div className="order-1 flex flex-col gap-2 xl:order-0">
            {conversation.appointments.length > 0 && (
                <Group title={t('Appointments from this chat')}>
                    {conversation.appointments.map((visit) => (
                        <Row
                            key={visit.id}
                            icon={<CalendarDays />}
                            iconTint="bg-accent"
                            label={`${visit.date}, ${visit.time}`}
                            detail={[visit.serviceName, visit.doctorName, visit.status].filter(Boolean).join(' · ')}
                            href={route('calendar.index', { appointment: visit.id })}
                        />
                    ))}
                </Group>
            )}
            <LinkButton href={route('calendar.index', { new: 1, chat: conversation.id })} variant="secondary" icon={<CalendarPlus className="size-4.5" />}>
                {t('New appointment')}
            </LinkButton>
        </div>
    );
}

/**
 * The step after "I'll take it": a button that opens the order form filled in from this chat,
 * or, once the order exists, a link to it. Offered prominently for order chats, quietly for the rest.
 */
function OrderLink({ conversation }: { conversation: ChatDetail }) {
    const t = useT();
    const locale = useLocale();

    if (conversation.order) {
        return (
            <Link prefetch
                href={route('orders.show', conversation.order.id)}
                className="pressable order-1 flex items-center gap-3 rounded-xl bg-surface p-4 shadow-card hover:bg-surface-2/60 xl:order-0"
            >
                <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-success-soft text-success">
                    <ShoppingBag className="size-5" aria-hidden="true" />
                </span>
                <span className="flex min-w-0 flex-1 flex-col gap-1">
                    <span className="text-callout font-semibold text-fg">{t('Order #:number', { number: conversation.order.number })}</span>
                    <StatusBadge status={conversation.order.status} className="self-start" />
                </span>
                <ChevronRight className="size-5 shrink-0 text-fg-3" aria-hidden="true" />
            </Link>
        );
    }

    const isOrder = conversation.intent === 'order';

    return (
        <div className={cn('flex flex-col gap-2 xl:order-0', isOrder ? 'order-1' : 'order-5')}>
            <LinkButton
                href={route('orders.create', { chat: conversation.id })}
                variant={isOrder ? 'success' : 'success-soft'}
                size="md"
                icon={<ShoppingBag className="size-5" />}
                fullWidth
            >
                {t('Create order')}
            </LinkButton>
            {isOrder && conversation.total !== null && (
                <p className="text-center text-footnote text-fg-3">
                    {t('Filled in from the chat: :items, :total', { items: t(':count items', { count: conversation.items.length }), total: formatMoney(conversation.total, locale) })}
                </p>
            )}
        </div>
    );
}

/** A topic as a menu option, with the same icon and color as its chat cards. */
function topicOption(intent: ChatIntent, label: string): MenuSelectOption<ChatIntent> {
    const meta = intentMeta(intent);

    return { value: intent, label, icon: meta.icon, tone: meta.tone };
}
