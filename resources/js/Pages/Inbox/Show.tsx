import { Link, router, useHttp, usePage } from '@inertiajs/react';
import { Ban, Bot, Check, ChevronRight, CircleCheck, Clock, Copy, ExternalLink, Hand, ImageIcon, LifeBuoy, MapPin, MessageCircle, Paperclip, Phone, RotateCcw, ScanSearch, Send, ShoppingBag, Sparkles, Trash2, TriangleAlert, Unplug, UserPlus, UserRound } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { ChannelLabel, INTENTS, IntentBadge, intentMeta, type ChatChannel, type ChatIntent, type InboxSection } from '@/Components/inbox/shared';
import { StatusBadge, type OrderStatus } from '@/Components/orders/shared';
import { PageHeader } from '@/Components/PageHeader';
import { Badge } from '@/Components/ui/Badge';
import { Button, LinkButton } from '@/Components/ui/Button';
import { Group, Row } from '@/Components/ui/Group';
import { MenuSelect, type MenuSelectOption } from '@/Components/ui/MenuSelect';
import { cn } from '@/lib/cn';
import { useCatalog } from '@/lib/catalog';
import { useLocale, useT } from '@/lib/i18n';
import { formatGel } from '@/lib/money';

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
        /** The product(s) recognised in the photo or post. */
        recognised?: { by: 'photo' | 'post'; names: string[] } | null;
    }[];
    /** Imported threads: messages before this index are history (an earlier request). */
    requestFrom: number;
    isImported: boolean;
    /** How a reply reaches the buyer. */
    reach: { canSend: boolean; viaComment: boolean; account: string | null; windowClosed: boolean; disconnected: boolean; isDemo: boolean };
    phone: string | null;
    phoneE164: string | null;
    city: string | null;
    address: string | null;
    items: ChatItem[];
    total: number | null;
    missing: MissingField[];
    customer: { id: number; name: string; isRisky: boolean; refusedCount: number; isLead: boolean; chatsCount: number } | null;
    /** The order made from this chat. */
    order: { id: number; number: number; status: OrderStatus } | null;
    date: string;
    /** The inbox pile it is in (for the way back). */
    section: InboxSection;
    /** Who answers it now: the AI assistant, or a person. */
    handler: 'ai' | 'person';
    /** Why the assistant passed it to a person. */
    handoff: { reason: string; label: string; at: string | null } | null;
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

/** Whether the team may ask the AI for a reply, and why not: the plan has no AI replies, or this month's AI chats are used up. */
interface AiDrafts {
    allowed: boolean;
    reason: 'plan' | 'used_up' | null;
}

export default function InboxShow({ conversation, canDelete, aiDrafts }: { conversation: ChatDetail; canDelete: boolean; aiDrafts: AiDrafts }) {
    const t = useT();
    const done = conversation.status === 'done';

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

    const destroy = () => {
        if (window.confirm(t('Delete this chat? This cannot be undone.'))) {
            router.delete(route('inbox.destroy', conversation.id));
        }
    };

    return (
        <>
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

            {/* Desktop: the chat (messages + reply box) stays in view on the left while the context column scrolls beside it.
                The side column is display:contents on phones so order-* interleaves its cards around the chat. */}
            <div className="flex flex-col gap-6 lg:grid lg:grid-cols-[minmax(0,1fr)_22rem] lg:items-start lg:gap-8 xl:grid-cols-[minmax(0,1fr)_26rem]">
                <Thread conversation={conversation} aiDrafts={aiDrafts} done={done} onStatus={(status) => update({ status })} />

                <div className="contents lg:flex lg:flex-col lg:gap-5">
                    <AnalysisCard conversation={conversation} onMove={(intent) => update({ intent })} />

                    {conversation.customer?.isRisky && (
                        <div role="note" className="order-1 flex items-start gap-3 rounded-3xl bg-warning-soft p-4 text-warning lg:order-0">
                            <TriangleAlert className="mt-0.5 size-5 shrink-0" aria-hidden="true" />
                            <div>
                                <p className="text-callout font-semibold">{t('Refused :count deliveries', { count: conversation.customer.refusedCount })}</p>
                                <p className="mt-0.5 text-footnote text-fg-2">{t('Consider asking for prepayment before sending.')}</p>
                            </div>
                        </div>
                    )}

                    <OrderLink conversation={conversation} />

                    {conversation.items.length > 0 && <ItemsCard items={conversation.items} total={conversation.total} />}

                    <BuyerCard conversation={conversation} />

                    {canDelete && (
                        <Button variant="danger-soft" onClick={destroy} icon={<Trash2 className="size-4.5" />} className="order-last self-start lg:order-0">
                            {t('Delete chat')}
                        </Button>
                    )}
                </div>
            </div>
        </>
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
 * happen in one straight line. On desktop it is sticky and as tall as the window at most;
 * long chats scroll inside it, starting at the latest message.
 */
function Thread({ conversation, aiDrafts, done, onStatus }: { conversation: ChatDetail; aiDrafts: AiDrafts; done: boolean; onStatus: (status: 'open' | 'done') => void }) {
    const t = useT();
    const scroller = useRef<HTMLDivElement>(null);

    // Open at the latest message, and follow new ones as they arrive. Only the panel scrolls
    // (a no-op on phones, where it does not overflow), never the page.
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
            className="order-2 flex min-w-0 flex-col overflow-hidden rounded-[28px] bg-surface shadow-card lg:sticky lg:top-6 lg:order-0 lg:max-h-[calc(100dvh-3rem)]"
        >
            <HandlerBar conversation={conversation} />

            {/* Messages scroll inside the panel; on phones the page itself scrolls. */}
            <div ref={scroller} className="scroll-area flex min-h-0 flex-1 flex-col gap-5 px-4 py-6 sm:px-7 lg:overflow-y-auto">
                <div className="flex items-center gap-3" aria-hidden="true">
                    <span className="h-px flex-1 bg-separator" />
                    <span className="rounded-full bg-surface-2 px-3 py-1 text-caption font-semibold text-fg-2">{conversation.date}</span>
                    <span className="h-px flex-1 bg-separator" />
                </div>

                {/* An imported thread keeps what came before: quieter, above the current request. */}
                {earlier.length > 0 && (
                    <>
                        <div className="flex flex-col gap-5 opacity-60">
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

            <Composer conversation={conversation} aiDrafts={aiDrafts} done={done} onStatus={onStatus} />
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
    const first = messages[0];
    const mine = first.fromShop;
    const author = first.author ?? (mine ? t('You') : t('Buyer'));
    const time = messages.at(-1)?.time;
    // Replies sent from here say who on the team sent them.
    const sentBy = mine ? messages.find((message) => message.sentBy)?.sentBy : undefined;
    const byAssistant = mine && messages.some((message) => message.byAssistant);

    return (
        <div className={cn('flex items-end gap-3', mine ? 'flex-row-reverse self-end' : 'self-start', 'max-w-[min(88%,40rem)]')}>
            {!mine && (
                <span
                    className="mb-0.5 flex size-9 shrink-0 items-center justify-center rounded-full bg-[linear-gradient(135deg,#7088b0,#4a5a78)] text-footnote font-semibold text-white shadow-[inset_0_1px_0_rgb(255_255_255/0.25)]"
                    aria-hidden="true"
                >
                    {initials(first.author) || <UserRound className="size-4.5" />}
                </span>
            )}
            <div className={cn('flex min-w-0 flex-col gap-1', mine ? 'items-end' : 'items-start')}>
                <span className="px-1 pb-0.5 text-caption font-semibold text-fg-2">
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
                        <div key={index} className={cn('flex max-w-full flex-col gap-1.5', mine ? 'items-end' : 'items-start')}>
                            {message.context && <ContextCard context={message.context} />}
                            {media.some((item) => item.url) && <MediaStrip media={media} />}
                            {(message.text !== '' || unsavedLabel) && (
                                <p
                                    className={cn(
                                        'rounded-[22px] px-4.5 py-3 text-body leading-relaxed wrap-break-word whitespace-pre-line transition-opacity duration-200',
                                        message.pending && 'opacity-60',
                                        mine ? 'sheen bg-accent text-accent-fg' : 'bg-surface-2 text-fg shadow-[inset_0_0_0_1px_var(--line)]',
                                        // The corner nearest the speaker tightens through a run of bubbles, like a messenger.
                                        mine ? [!isFirst && 'rounded-tr-lg', !isLast && 'rounded-br-lg', isLast && 'rounded-br-md'] : [!isFirst && 'rounded-tl-lg', !isLast && 'rounded-bl-lg', isLast && 'rounded-bl-md'],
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
                                        {message.recognised.by === 'photo' ? t('Recognised in the photo') : t('From the post')}: {message.recognised.names.join(', ')}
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

/**
 * Who has the chat, at the top of the thread: the AI assistant (with "Take over"), or a person and why it came to them.
 */
function HandlerBar({ conversation }: { conversation: ChatDetail }) {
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
            <div className="flex shrink-0 flex-wrap items-center gap-x-3 gap-y-2 border-b border-separator bg-surface-2/70 px-4 py-3 sm:px-7">
                <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-fg-2 text-canvas" aria-hidden="true">
                    <Ban className="size-4" />
                </span>
                <p className="min-w-0 flex-[1_1_14rem] text-footnote text-fg-2">
                    <span className="font-semibold text-fg">{t('Blocked from AI replies')}</span> · {t('The assistant never answers this buyer. Reply whenever you like.')}
                </p>
                <Button size="sm" variant="secondary" loading={busy === 'unblock'} onClick={() => act('unblock', 'delete', route('inbox.unblock', conversation.id))}>
                    {t('Unblock')}
                </Button>
            </div>
        );
    }

    if (conversation.status !== 'open') {
        return null;
    }

    if (conversation.handoff) {
        return (
            <div className="flex shrink-0 flex-wrap items-center gap-x-3 gap-y-2 border-b border-separator bg-danger-soft/60 px-4 py-3 sm:px-7">
                <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-danger text-white" aria-hidden="true">
                    <Hand className="size-4" />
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
            <div className="flex shrink-0 flex-wrap items-center gap-x-3 gap-y-2 border-b border-separator bg-surface-2/70 px-4 py-3 sm:px-7">
                <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-fg-2 text-canvas" aria-hidden="true">
                    <UserRound className="size-4" />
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
                <div className="flex shrink-0 flex-wrap items-center gap-x-3 gap-y-2 border-b border-separator bg-warning-soft/70 px-4 py-3 sm:px-7">
                    <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-warning text-canvas" aria-hidden="true">
                        <LifeBuoy className="size-4" />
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
            <div className="flex shrink-0 flex-wrap items-center gap-x-3 gap-y-2 border-b border-separator bg-accent-soft/70 px-4 py-3 sm:px-7">
                <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-accent text-accent-fg" aria-hidden="true">
                    <Bot className="size-4" />
                </span>
                <p className="min-w-0 flex-[1_1_14rem] text-footnote text-fg-2">
                    <span className="font-semibold text-fg">{t('The AI assistant is answering')}</span> · {t('It hands the chat to you when the buyer asks for a person or an order is ready.')}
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
        <div className="flex w-[min(18rem,100%)] items-center gap-3 rounded-2xl bg-surface p-2 shadow-[inset_0_0_0_1px_var(--line)]">
            {context.imageUrl ? (
                <a href={context.imageUrl} target="_blank" rel="noopener noreferrer" className="shrink-0">
                    <img src={context.imageUrl} alt="" loading="lazy" decoding="async" className="size-14 rounded-xl object-cover" />
                </a>
            ) : (
                <span className="flex size-14 shrink-0 items-center justify-center rounded-xl bg-surface-2 text-fg-3" aria-hidden="true">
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
                        <a key={item.id} href={item.url} target="_blank" rel="noopener noreferrer" className="pressable block overflow-hidden rounded-2xl shadow-[inset_0_0_0_1px_var(--line)]">
                            <img src={item.url} alt={t('Photo')} loading="lazy" decoding="async" className={cn('object-cover', item.type === 'sticker' ? 'size-28 object-contain' : 'max-h-72 w-[min(16rem,62vw)]')} />
                        </a>
                    );
                }

                if (item.type === 'video') {
                    return <video key={item.id} src={item.url} controls preload="metadata" className="max-h-80 w-[min(16rem,62vw)] rounded-2xl bg-black" />;
                }

                if (item.type === 'audio') {
                    return <audio key={item.id} src={item.url} controls preload="none" className="w-[min(16rem,100%)]" />;
                }

                return (
                    <a key={item.id} href={item.url} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-2 rounded-2xl bg-surface-2 px-3.5 py-2.5 text-footnote font-semibold text-fg shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3">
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
        <section className={cn('flex flex-col gap-4 rounded-3xl bg-surface p-5 shadow-card', className)}>
            {(title || aside) && (
                <div className="flex items-center justify-between gap-3">
                    {title && <h2 className="text-headline text-fg">{title}</h2>}
                    {aside}
                </div>
            )}
            {children}
        </section>
    );
}

function AnalysisCard({ conversation, onMove }: { conversation: ChatDetail; onMove: (intent: ChatIntent) => void }) {
    const t = useT();
    const sorted = conversation.confidence === 100;

    return (
        <section className="glass order-first flex flex-col gap-4 rounded-[28px] p-5 lg:order-0">
            <div className="flex items-start justify-between gap-3">
                <IntentBadge intent={conversation.intent} />
                <Badge tone="accent" className="shrink-0">
                    <Sparkles className="size-3.5" aria-hidden="true" />
                    {conversation.analyzer === 'simulated' ? t('Demo AI') : t('AI')}
                </Badge>
            </div>

            <p className="text-body text-fg">{conversation.summary}</p>

            {conversation.tags.length > 0 && (
                <div className="flex flex-wrap items-center gap-1.5">
                    <span className="text-footnote text-fg-3">{t('Also asks about')}</span>
                    {conversation.tags.map((tag) => (
                        <Badge key={tag}>{t(INTENTS.find((intent) => intent.value === tag)?.tab ?? 'Other')}</Badge>
                    ))}
                </div>
            )}

            <div className="flex flex-col gap-1.5">
                <div className="flex items-center justify-between text-footnote">
                    <span className="text-fg-2">{sorted ? t('Sorted by you') : t('How sure')}</span>
                    {!sorted && <span className="font-semibold text-fg tabular-nums">{conversation.confidence}%</span>}
                </div>
                {!sorted && (
                    <div className="glass-well h-1.5 overflow-hidden rounded-full">
                        <div
                            className={cn('h-full rounded-full', conversation.confidence >= 70 ? 'bg-success' : conversation.confidence >= 50 ? 'bg-warning' : 'bg-fg-3')}
                            style={{ width: `${conversation.confidence}%` }}
                        />
                    </div>
                )}
            </div>

            <MenuSelect<ChatIntent>
                label={t('Wrong topic? Move it')}
                value={conversation.intent}
                onChange={onMove}
                groups={[
                    { options: [topicOption('order', t('Orders'))] },
                    {
                        label: t('Questions'),
                        options: INTENTS.filter((intent) => intent.value !== 'order' && intent.value !== 'return').map((intent) => topicOption(intent.value, t(intent.label))),
                    },
                    { options: [topicOption('return', t('Returns'))] },
                ]}
            />
        </section>
    );
}

/** The reply box docked under the messages: what is still missing, the editable draft, and the actions. */
function Composer({ conversation, aiDrafts, done, onStatus }: { conversation: ChatDetail; aiDrafts: AiDrafts; done: boolean; onStatus: (status: 'open' | 'done') => void }) {
    const t = useT();
    const catalog = useCatalog();
    const missingLabel = (field: MissingField) => (field === "size" ? catalog.first : field === "color" ? catalog.second : t(MISSING_LABELS[field]));
    const [reply, setReply] = useState('');
    const [copied, setCopied] = useState(false);
    const [sending, setSending] = useState(false);
    const [sendError, setSendError] = useState<string | null>(null);
    const reach = conversation.reach;
    const aiAnswering = conversation.handler === 'ai' && conversation.isImported && !conversation.blocked && !done;
    // Only the owner manages the plan.
    const canManageShop = usePage().props.can.manageShop;
    const suggestion = useHttp<Record<string, never>, { reply: string | null }>({});
    const [suggestionNote, setSuggestionNote] = useState<string | null>(null);

    // Another chat: start fresh.
    useEffect(() => {
        setReply('');
        setSendError(null);
        setSuggestionNote(null);
    }, [conversation.id]);

    // "AI suggestion": only on request, the assistant reads the chat and drafts what to write now. It fills the box to edit.
    const suggest = async () => {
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
                onSuccess: () => {
                    delivered = true;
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
            window.prompt(t('Copy the reply'), reply);
        }
    };

    const whatsapp = conversation.phoneE164 ? `https://wa.me/${conversation.phoneE164.replace('+', '')}?text=${encodeURIComponent(reply)}` : null;
    const instagram =
        conversation.channel === 'instagram' && conversation.buyerName && /^[A-Za-z0-9._]+$/.test(conversation.buyerName) ? `https://ig.me/m/${conversation.buyerName}` : null;

    return (
        <div className="flex shrink-0 flex-col gap-3.5 border-t border-separator bg-surface-2/50 px-4 pt-4 pb-5 sm:px-7 sm:pt-5 sm:pb-6">
            <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
                <div className="flex min-w-0 flex-[1_1_12rem] flex-col gap-0.5">
                    <label htmlFor="chat-reply" className="text-footnote font-semibold text-fg-2">
                        {t('Your reply')}
                    </label>
                    {aiAnswering && <span className="text-footnote text-fg-3">{t('The assistant is answering this chat. Writing here takes it over.')}</span>}
                </div>
                <Button
                    size="sm"
                    variant="secondary"
                    onClick={suggest}
                    loading={suggestion.processing}
                    disabled={!aiDrafts.allowed}
                    icon={<Sparkles className="size-4 text-accent" />}
                    className="shrink-0"
                >
                    {t('AI suggestion')}
                </Button>
            </div>

            {/* Writing to buyers is what AI chats pay for. Sorting chats and creating sales with AI keep working. */}
            {!aiDrafts.allowed && (
                <p className="flex flex-wrap items-center gap-x-2 gap-y-1 rounded-2xl bg-surface px-3.5 py-2.5 text-footnote text-fg-2 shadow-[inset_0_0_0_1px_var(--line)]">
                    <Sparkles className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                    <span className="min-w-0 flex-[1_1_14rem]">
                        {aiDrafts.reason === 'plan'
                            ? t('AI reply suggestions are not in your plan. The AI still sorts your chats and helps create sales.')
                            : t('This month’s AI chats are used up, so AI reply suggestions are paused. The AI still sorts your chats and helps create sales.')}
                    </span>
                    {canManageShop && (
                        <Link href={route('settings.plan')} className="hit-area font-semibold text-accent hover:underline">
                            {aiDrafts.reason === 'plan' ? t('See plans') : t('Add AI chats')}
                        </Link>
                    )}
                </p>
            )}

            {conversation.missing.length > 0 && (
                <div className="flex flex-wrap items-center gap-1.5 rounded-2xl bg-warning-soft px-3.5 py-2.5">
                    <span className="mr-1 text-footnote font-semibold text-warning">{t('Still needed for the order')}</span>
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
                rows={Math.min(8, Math.max(3, reply.split('\n').length))}
                value={reply}
                placeholder={suggestion.processing ? '' : t('Write a reply…')}
                aria-busy={suggestion.processing}
                onChange={(event) => setReply(event.target.value)}
                onKeyDown={(event) => {
                    // Ctrl/⌘ + Enter sends, like in messengers on a computer.
                    if (event.key === 'Enter' && (event.metaKey || event.ctrlKey) && reach.canSend && reply.trim() !== '') {
                        event.preventDefault();
                        send();
                    }
                }}
                className="scroll-area resize-y rounded-[20px] border border-transparent bg-surface py-3.5 pr-12 pl-4.5 text-body leading-relaxed text-fg shadow-[inset_0_0_0_1px_var(--line)] outline-none transition-[border-color,box-shadow] duration-150 focus:border-accent focus:shadow-[0_0_0_4px_var(--accent-soft)] placeholder:text-fg-3"
            />
            {/* Copy: a small icon in the box's corner, for pasting into Instagram, WhatsApp or anywhere else. */}
            <button
                type="button"
                onClick={copy}
                disabled={reply.trim() === ''}
                aria-label={copied ? t('Copied') : t('Copy reply')}
                title={copied ? t('Copied') : t('Copy reply')}
                className="hit-area absolute top-2.5 right-2.5 flex size-8 items-center justify-center rounded-full text-fg-3 transition-colors duration-150 hover:bg-surface-2 hover:text-fg disabled:pointer-events-none disabled:opacity-40"
            >
                {copied ? <Check className="size-4 text-success" aria-hidden="true" /> : <Copy className="size-4" aria-hidden="true" />}
            </button>
            {/* The assistant is reading the chat: a placeholder until its draft arrives. */}
            {suggestion.processing && reply === '' && (
                <div className="pointer-events-none absolute inset-0 flex flex-col gap-2.5 px-4.5 py-3.5" aria-hidden="true">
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
            {sendError && (
                <p role="alert" className="flex items-start gap-2 rounded-2xl bg-danger-soft px-3.5 py-2.5 text-footnote text-danger">
                    <TriangleAlert className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    {sendError}
                </p>
            )}
            {reach.viaComment && (
                <p className="flex items-start gap-2 px-1 text-footnote text-fg-3">
                    <MessageCircle className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    {t('They wrote a comment, not a message: your reply goes to them privately, and a short “we sent you a message” appears under the comment.')}
                </p>
            )}
            {reach.windowClosed && (
                <p className="flex items-start gap-2 px-1 text-footnote text-fg-3">
                    <Clock className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    {t('It has been more than 24 hours since their last message, so Meta only allows answering in the Instagram or Messenger app. Copy the reply and paste it there.')}
                </p>
            )}
            {reach.disconnected && (
                <p className="flex items-start gap-2 px-1 text-footnote text-fg-3">
                    <Unplug className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    {t('The account this chat came from is not connected right now.')}
                </p>
            )}

            <div className="flex flex-wrap gap-2.5">
                {reach.canSend && (
                    <Button onClick={send} loading={sending} disabled={reply.trim() === ''} icon={<Send className="size-4.5" />} className="min-w-40 flex-[2_1_10rem]">
                        {reach.isDemo ? t('Send (demo)') : t('Send to :network', { network: conversation.channel === 'instagram' ? 'Instagram' : 'Messenger' })}
                    </Button>
                )}
                {whatsapp && (
                    <a href={whatsapp} target="_blank" rel="noopener noreferrer" className="pressable inline-flex h-12 flex-[1_1_8rem] items-center justify-center gap-2 rounded-xl bg-[#25d366]/15 px-5 text-callout font-semibold text-[#128c4a] hover:bg-[#25d366]/25 dark:text-[#4ade80]">
                        WhatsApp
                        <ExternalLink className="size-4" aria-hidden="true" />
                    </a>
                )}
                {instagram && !reach.canSend && (
                    <a href={instagram} target="_blank" rel="noopener noreferrer" className="pressable inline-flex h-12 flex-[1_1_8rem] items-center justify-center gap-2 rounded-xl bg-surface-2 px-5 text-callout font-semibold text-fg shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3">
                        Instagram
                        <ExternalLink className="size-4" aria-hidden="true" />
                    </a>
                )}
                {/* Last step after answering: close the chat (or bring a finished one back). */}
                {done ? (
                    <Button variant="secondary" onClick={() => onStatus('open')} icon={<RotateCcw className="size-4.5" />} className="flex-[1_1_8rem]">
                        {t('Reopen')}
                    </Button>
                ) : (
                    <Button variant="secondary" onClick={() => onStatus('done')} icon={<CircleCheck className="size-4.5" />} className="flex-[1_1_8rem]">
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
        <Card title={t('Items mentioned')} className="order-3 lg:order-0">
            <ul className="flex flex-col gap-3">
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
                        {item.price !== null && <span className="shrink-0 text-callout font-semibold text-fg tabular-nums">{formatGel(item.price * item.quantity, locale)}</span>}
                    </li>
                ))}
            </ul>
            {total !== null && items.length > 1 && (
                <div className="flex items-center justify-between border-t border-separator pt-3 text-callout">
                    <span className="text-fg-2">{t('Total')}</span>
                    <span className="font-semibold text-fg tabular-nums">{formatGel(total, locale)}</span>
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
    const customer = conversation.customer;
    const footer = customer
        ? customer.isLead
            ? customer.chatsCount > 1
                ? t('Potential customer, wrote :count times. Saved automatically.', { count: customer.chatsCount })
                : t('Saved automatically as a potential customer, so they are not lost after you answer.')
            : t('Already a customer.')
        : undefined;

    return (
        <div className="order-4 flex flex-col gap-3 lg:order-0">
            <Group title={t('Buyer')} footer={footer}>
                <Row
                    icon={<UserRound />}
                    iconTint={customer?.isLead === false ? 'bg-success' : 'bg-[#7088b0]'}
                    label={customer?.name ?? conversation.buyerName ?? t('Name not given')}
                    detail={customer ? (customer.isLead ? t('Potential customer') : t('Customer')) : undefined}
                    href={customer ? route('customers.show', customer.id) : undefined}
                />
                <Row icon={<Phone />} iconTint="bg-[#34c759]" label={conversation.phone ?? t('No phone in the chat')} href={conversation.phoneE164 ? `tel:${conversation.phoneE164}` : undefined} />
                <Row icon={<MapPin />} iconTint="bg-[#ff9f0a]" label={conversation.address ?? t('No address in the chat')} detail={conversation.city ?? undefined} />
            </Group>

            {!customer && (
                <Button variant="secondary" onClick={() => router.post(route('inbox.customer', conversation.id), {}, { preserveScroll: true })} icon={<UserPlus className="size-4.5" />}>
                    {t('Save as potential customer')}
                </Button>
            )}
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
                className="order-1 flex items-center gap-3 rounded-3xl bg-surface p-5 shadow-card transition-colors duration-100 hover:bg-surface-2/60 lg:order-0"
            >
                <span className="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-success-soft text-success">
                    <ShoppingBag className="size-5.5" aria-hidden="true" />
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
        <div className={cn('flex flex-col gap-2 lg:order-0', isOrder ? 'order-1' : 'order-5')}>
            <LinkButton
                href={route('orders.create', { chat: conversation.id })}
                variant={isOrder ? 'primary' : 'secondary'}
                size={isOrder ? 'lg' : 'md'}
                icon={<ShoppingBag className="size-5" />}
                fullWidth
            >
                {t('Create order')}
            </LinkButton>
            {isOrder && conversation.total !== null && (
                <p className="text-center text-footnote text-fg-3">
                    {t('Filled in from the chat: :items, :total', { items: t(':count items', { count: conversation.items.length }), total: formatGel(conversation.total, locale) })}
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
