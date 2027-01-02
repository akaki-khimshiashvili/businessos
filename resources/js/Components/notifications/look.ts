import { CalendarCheck, CalendarClock, CreditCard, Flame, Hand, LifeBuoy, MessageCircle, MessageSquareText, PackageCheck, PackageMinus, PackageX, ShoppingBag, Sparkles, Sun, type LucideIcon } from 'lucide-react';
import { intentMeta } from '@/Components/inbox/shared';
import type { GlossTone } from '@/Components/ui/Glass';
import type { NotificationItem } from '@/types/global';

/**
 * Icon and color for a notification: chats use their topic's, so a price question looks the same here as on its card.
 * `label` names the category where the text no longer does (tooltip and screen readers).
 */
export function lookOf(item: NotificationItem): { icon: LucideIcon; tone: GlossTone; label?: string } {
    // A comment under a post, whatever it asks.
    if (item.comment) {
        return { icon: MessageSquareText, tone: 'blue', label: 'New comment' };
    }

    // An order that came in by itself (Shopify).
    if (item.kind === 'order') {
        return { icon: ShoppingBag, tone: 'green', label: 'New order' };
    }

    if (item.kind === 'chat') {
        const meta = intentMeta(item.intent ?? 'info');

        // A chat with no particular topic is just a message: a question mark would read as something being wrong.
        return { icon: meta.value === 'info' ? MessageCircle : meta.icon, tone: meta.tone, label: meta.label };
    }

    // The AI assistant passed a chat to the team. A finished order stands out from the ones that need an answer.
    if (item.kind === 'handoff') {
        if (item.sound === 'order') {
            return { icon: ShoppingBag, tone: 'green', label: 'Order ready' };
        }

        return { icon: Hand, tone: 'rose', label: 'Needs a person' };
    }

    // Someone who wrote in looks ready to buy or book.
    if (item.kind === 'lead') {
        return { icon: Flame, tone: 'rose', label: 'Hot lead' };
    }

    // A clinic's visit: booked, moved, cancelled or needing attention.
    if (item.kind === 'appointment') {
        return { icon: CalendarCheck, tone: 'teal' };
    }

    if (item.kind === 'test') {
        return { icon: MessageCircle, tone: 'blue' };
    }

    // The shop's monthly AI replies are running out or used up.
    if (item.kind === 'assistant') {
        return { icon: Sparkles, tone: 'amber' };
    }

    // BusinessOS answered a request the shop sent.
    if (item.kind === 'support') {
        return { icon: LifeBuoy, tone: 'blue' };
    }

    // The plan's payment did not go through.
    if (item.kind === 'billing') {
        return { icon: CreditCard, tone: 'rose' };
    }

    // The free trial ends soon, or ended.
    if (item.kind === 'trial') {
        return { icon: CreditCard, tone: 'amber' };
    }

    // A sold-out size is back and buyers asked for it.
    if (item.kind === 'restock') {
        return { icon: PackageCheck, tone: 'green' };
    }

    // The owner's morning summary.
    if (item.kind === 'summary') {
        return { icon: Sun, tone: 'amber' };
    }

    if (item.kind === 'stock') {
        return item.level === 'out' ? { icon: PackageX, tone: 'rose' } : { icon: PackageMinus, tone: 'amber' };
    }

    return { icon: CalendarClock, tone: 'green' };
}
