import { Link, router } from '@inertiajs/react';
import { Check, ChevronRight, CircleCheck, Copy, ExternalLink, MapPin, Phone, RotateCcw, ShoppingBag, Sparkles, Trash2, TriangleAlert, UserPlus, UserRound } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { ChannelLabel, INTENTS, IntentBadge, intentMeta, type ChatChannel, type ChatIntent } from '@/Components/inbox/shared';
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
    messages: { author: string | null; fromShop: boolean; text: string; time: string | null }[];
    phone: string | null;
    phoneE164: string | null;
    city: string | null;
    address: string | null;
    items: ChatItem[];
    total: number | null;
    missing: MissingField[];
    reply: string;
    customer: { id: number; name: string; isRisky: boolean; refusedCount: number; isLead: boolean; chatsCount: number } | null;
    /** The order made from this chat. */
    order: { id: number; number: number; status: OrderStatus } | null;
    date: string;
}

const SECTION_OF: Record<ChatIntent, 'orders' | 'questions' | 'returns'> = {
    order: 'orders',
    return: 'returns',
    size: 'questions',
    price: 'questions',
    stock: 'questions',
    delivery: 'questions',
    info: 'questions',
};

const MISSING_LABELS: Record<MissingField, string> = {
    product: 'Which item',
    size: 'Size',
    color: 'Color',
    phone: 'Phone number',
    address: 'Delivery address',
};

export default function InboxShow({ conversation, canDelete }: { conversation: ChatDetail; canDelete: boolean }) {
    const t = useT();
    const done = conversation.status === 'done';

    const update = (changes: { intent?: ChatIntent; status?: 'open' | 'done' }) => {
        router.patch(route('inbox.update', conversation.id), changes, {
            preserveScroll: true,
            // Done with this one: straight back to the pile it came from, for the next chat.
            onSuccess: () => {
                if (changes.status === 'done') {
                    router.visit(route('inbox.index', { section: SECTION_OF[conversation.intent] }));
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
                back={{ href: route('inbox.index', { section: SECTION_OF[conversation.intent] }), label: t('Chats') }}
                title={conversation.buyerName ?? t('Chat')}
                subtitle={
                    <span className="inline-flex flex-wrap items-center gap-x-2">
                        <ChannelLabel channel={conversation.channel} className="text-callout text-fg-2" />
                        <span aria-hidden="true">·</span>
                        <span>{conversation.date}</span>
                    </span>
                }
                actions={
                    done ? (
                        <Button variant="secondary" size="sm" onClick={() => update({ status: 'open' })} icon={<RotateCcw className="size-4" />}>
                            {t('Reopen')}
                        </Button>
                    ) : (
                        <Button size="sm" onClick={() => update({ status: 'done' })} icon={<CircleCheck className="size-4" />}>
                            {t('Mark as done')}
                        </Button>
                    )
                }
            />

            {/* Desktop: the conversation on the left, what to do about it on the right.
                The side column is display:contents on phones so order-* puts the useful cards first. */}
            <div className="flex flex-col gap-5 lg:grid lg:grid-cols-[minmax(0,1fr)_24rem] lg:items-start lg:gap-6 xl:grid-cols-[minmax(0,1fr)_28rem]">
                <section aria-label={t('Conversation')} className="order-last flex flex-col gap-2 lg:order-0">
                    <h2 className="px-4 text-footnote font-semibold text-fg-2">{t('Conversation')}</h2>
                    <div className="flex flex-col gap-2.5 rounded-3xl bg-surface p-4 shadow-card sm:p-5">
                        {conversation.messages.map((message, index) => (
                            <Bubble key={index} message={message} showAuthor={index === 0 || conversation.messages[index - 1].author !== message.author} />
                        ))}
                    </div>
                </section>

                <div className="contents lg:sticky lg:top-6 lg:flex lg:flex-col lg:gap-5">
                    <AnalysisCard conversation={conversation} onMove={(intent) => update({ intent })} />

                    <OrderLink conversation={conversation} />

                    {conversation.customer?.isRisky && (
                        <div role="note" className="order-1 flex items-start gap-3 rounded-2xl bg-warning-soft p-4 text-warning lg:order-0">
                            <TriangleAlert className="mt-0.5 size-5 shrink-0" aria-hidden="true" />
                            <div>
                                <p className="text-callout font-semibold">{t('Refused :count deliveries', { count: conversation.customer.refusedCount })}</p>
                                <p className="mt-0.5 text-footnote text-fg-2">{t('Consider asking for prepayment before sending.')}</p>
                            </div>
                        </div>
                    )}

                    <ReplyCard conversation={conversation} />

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

function Bubble({ message, showAuthor }: { message: ChatDetail['messages'][number]; showAuthor: boolean }) {
    const t = useT();

    return (
        <div className={cn('flex max-w-[85%] flex-col gap-1', message.fromShop ? 'items-end self-end' : 'items-start self-start')}>
            {showAuthor && (
                <span className="px-1 text-caption font-semibold text-fg-3">
                    {message.author ?? (message.fromShop ? t('You') : t('Buyer'))}
                    {message.time && <span className="font-normal"> · {message.time}</span>}
                </span>
            )}
            <p
                className={cn(
                    'rounded-[20px] px-4 py-2.5 text-callout whitespace-pre-line',
                    message.fromShop ? 'rounded-br-md bg-accent text-accent-fg' : 'rounded-bl-md bg-surface-2 text-fg',
                )}
            >
                {message.text}
            </p>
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

function ReplyCard({ conversation }: { conversation: ChatDetail }) {
    const t = useT();
    const catalog = useCatalog();
    const missingLabel = (field: MissingField) => (field === "size" ? catalog.first : field === "color" ? catalog.second : t(MISSING_LABELS[field]));
    const [reply, setReply] = useState(conversation.reply);
    const [copied, setCopied] = useState(false);

    // A new suggestion (after moving the chat to another topic) replaces the draft.
    useEffect(() => setReply(conversation.reply), [conversation.reply]);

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
        <Card title={t('Suggested reply')} className="order-2 lg:order-0">
            {conversation.missing.length > 0 && (
                <div className="flex flex-col gap-2 rounded-2xl bg-warning-soft p-3.5">
                    <p className="text-footnote font-semibold text-warning">{t('Still needed for the order')}</p>
                    <div className="flex flex-wrap gap-1.5">
                        {conversation.missing.map((field) => (
                            <Badge key={field} tone="warning" className="bg-surface/70">
                                {missingLabel(field)}
                            </Badge>
                        ))}
                    </div>
                </div>
            )}

            <label className="sr-only" htmlFor="chat-reply">
                {t('Suggested reply')}
            </label>
            <textarea
                id="chat-reply"
                rows={Math.min(9, Math.max(4, reply.split('\n').length + 1))}
                value={reply}
                onChange={(event) => setReply(event.target.value)}
                className="resize-y rounded-xl border border-transparent bg-surface-2 px-4 py-3 text-body text-fg outline-none transition-[border-color,background-color,box-shadow] duration-150 focus:border-accent focus:bg-surface focus:shadow-[0_0_0_4px_var(--accent-soft)]"
            />
            <p className="-mt-2 px-1 text-footnote text-fg-3">{t('Check it and change anything before sending.')}</p>

            <div className="flex flex-wrap gap-2">
                <Button onClick={copy} icon={copied ? <Check className="size-4.5" /> : <Copy className="size-4.5" />} className="flex-1">
                    {copied ? t('Copied') : t('Copy reply')}
                </Button>
                {whatsapp && (
                    <a href={whatsapp} target="_blank" rel="noopener noreferrer" className="pressable inline-flex h-12 flex-1 items-center justify-center gap-2 rounded-xl bg-[#25d366]/15 px-5 text-callout font-semibold text-[#128c4a] hover:bg-[#25d366]/25 dark:text-[#4ade80]">
                        WhatsApp
                        <ExternalLink className="size-4" aria-hidden="true" />
                    </a>
                )}
                {instagram && (
                    <a href={instagram} target="_blank" rel="noopener noreferrer" className="pressable inline-flex h-12 flex-1 items-center justify-center gap-2 rounded-xl bg-surface-2 px-5 text-callout font-semibold text-fg hover:bg-surface-3">
                        Instagram
                        <ExternalLink className="size-4" aria-hidden="true" />
                    </a>
                )}
            </div>
        </Card>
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
                                    <Link href={route('products.edit', item.productId)} className="hit-area hover:text-accent">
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
            <Link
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
