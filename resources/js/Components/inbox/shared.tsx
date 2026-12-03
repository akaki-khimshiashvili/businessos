import { Ban, Bot, CircleCheck, CircleHelp, Hand, LifeBuoy, MessageCircleQuestion, PackageSearch, RefreshCcw, Ruler, ShoppingBag, Tag, Truck, type LucideIcon } from 'lucide-react';
import { GlossIcon, type GlossTone } from '@/Components/ui/Glass';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

export type ChatIntent = 'order' | 'size' | 'price' | 'stock' | 'delivery' | 'return' | 'info';
export type ChatChannel = 'instagram' | 'facebook' | 'whatsapp' | 'other';

export type InboxSection = 'person' | 'review' | 'orders' | 'questions' | 'returns' | 'ai' | 'blocked' | 'done';

/**
 * The inbox piles, in the order an owner works through them: people waiting for a person first, then money, answers,
 * problems; then what the AI assistant is handling, buyers blocked from AI replies, and what is done. "Needs a person",
 * "Might need help" (long AI chats) and "AI is answering" only appear while the assistant is on (or something is still
 * in them); "Blocked from AI" only while someone is blocked.
 */
export const SECTIONS: { value: InboxSection; label: string; icon: LucideIcon; tone: GlossTone; assistant?: boolean; onlyWhenFilled?: boolean }[] = [
    { value: 'person', label: 'Needs a person', icon: Hand, tone: 'rose', assistant: true },
    { value: 'review', label: 'Might need help', icon: LifeBuoy, tone: 'amber', assistant: true },
    { value: 'orders', label: 'Orders', icon: ShoppingBag, tone: 'green' },
    { value: 'questions', label: 'Questions', icon: MessageCircleQuestion, tone: 'steel' },
    { value: 'returns', label: 'Returns', icon: RefreshCcw, tone: 'rose' },
    { value: 'ai', label: 'AI is answering', icon: Bot, tone: 'blue', assistant: true },
    { value: 'blocked', label: 'Blocked from AI', icon: Ban, tone: 'slate', onlyWhenFilled: true },
    { value: 'done', label: 'Handled', icon: CircleCheck, tone: 'slate' },
];

/** Every topic the analyzer knows. Question topics are filters inside "Questions". */
export const INTENTS: { value: ChatIntent; label: string; tab: string; icon: LucideIcon; tone: GlossTone }[] = [
    { value: 'order', label: 'Wants to order', tab: 'Orders', icon: ShoppingBag, tone: 'green' },
    { value: 'size', label: 'Size question', tab: 'Sizes', icon: Ruler, tone: 'steel' },
    { value: 'price', label: 'Price question', tab: 'Prices', icon: Tag, tone: 'amber' },
    { value: 'stock', label: 'Is it available?', tab: 'Availability', icon: PackageSearch, tone: 'blue' },
    { value: 'delivery', label: 'Delivery question', tab: 'Delivery', icon: Truck, tone: 'teal' },
    { value: 'return', label: 'Return or exchange', tab: 'Returns', icon: RefreshCcw, tone: 'rose' },
    { value: 'info', label: 'Other question', tab: 'Other', icon: CircleHelp, tone: 'slate' },
];

export function intentMeta(intent: ChatIntent) {
    return INTENTS.find((entry) => entry.value === intent) ?? INTENTS[INTENTS.length - 1];
}

const CHANNELS: Record<ChatChannel, { label: string; dot: string }> = {
    instagram: { label: 'Instagram', dot: 'bg-[linear-gradient(135deg,#f9a03f,#e0457b_55%,#8a3ab9)]' },
    facebook: { label: 'Facebook', dot: 'bg-[#1877f2]' },
    whatsapp: { label: 'WhatsApp', dot: 'bg-[#25d366]' },
    other: { label: 'Other', dot: 'bg-fg-3' },
};

/** Where the chat came from: a small colored dot and the network's name. */
/** `compact`: on phones only the dot shows (the name stays for screen readers), leaving room for the buyer's name. */
export function ChannelLabel({ channel, className, compact = false }: { channel: ChatChannel; className?: string; compact?: boolean }) {
    const t = useT();
    const meta = CHANNELS[channel] ?? CHANNELS.other;

    return (
        <span className={cn('inline-flex items-center gap-1.5 text-footnote text-fg-3', className)} title={compact ? meta.label : undefined}>
            <span className={cn('size-2 shrink-0 rounded-full', meta.dot)} aria-hidden="true" />
            <span className={cn(compact && 'max-sm:sr-only')}>{channel === 'other' ? t('Other') : meta.label}</span>
        </span>
    );
}

export function IntentBadge({ intent, size = 'md' }: { intent: ChatIntent; size?: 'sm' | 'md' }) {
    const t = useT();
    const meta = intentMeta(intent);

    return (
        <span className={cn('inline-flex max-w-full min-w-0 items-center gap-1.5 font-semibold text-fg', size === 'sm' ? 'text-footnote' : 'text-callout')}>
            <GlossIcon tone={meta.tone} size="sm" active className={size === 'sm' ? 'size-5 [&_svg]:size-4' : undefined}>
                <meta.icon strokeWidth={2} />
            </GlossIcon>
            <span className="min-w-0 leading-tight text-pretty">{t(meta.label)}</span>
        </span>
    );
}

