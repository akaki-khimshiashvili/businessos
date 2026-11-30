import { translate, type Lang } from './i18n';
import type { Catalog, Channel, Product } from './types';

/**
 * The message a buyer sends to order: the item, the chosen options and its link. The link is what tells the shop (and
 * BusinessOS, which reads links to the website in incoming chats) exactly which product it is.
 */
export function orderMessage(catalog: Catalog, product: Product, choice: { size: string | null; color: string | null }, link: string, lang: Lang): string {
    const [first, second] = catalog.shop.options;
    const details = [choice.size ? `${first}: ${choice.size}` : null, choice.color ? `${second}: ${choice.color}` : null].filter(Boolean).join(', ');

    return [translate(lang, 'Hello! I would like to order:'), `${product.name}${details ? ` (${details})` : ''}`, link].join('\n');
}

/**
 * Copies the message and opens the chat in one tap (both must happen inside the tap, or phones block them).
 * Instagram cannot take a ready message, so the buyer pastes it; WhatsApp and Messenger get it filled in too.
 */
export function openChat(catalog: Catalog, channel: Channel, message: string, productId: number): void {
    void copy(message);

    const contact = catalog.contacts[channel];

    if (!contact) {
        return;
    }

    const url = new URL(contact.url);

    if (channel === 'whatsapp') {
        url.searchParams.set('text', message);
    } else if (channel === 'messenger') {
        // m.me hands "ref" to the Page's webhook, which also tells which product the chat started from.
        url.searchParams.set('ref', `product-${productId}`);
        url.searchParams.set('text', message);
    }

    window.open(url.toString(), '_blank', 'noopener');
}

export async function copy(text: string): Promise<boolean> {
    try {
        await navigator.clipboard.writeText(text);

        return true;
    } catch {
        // Older browsers and some in-app browsers (Instagram's own) block the clipboard API: fall back to a selection.
        const field = document.createElement('textarea');
        field.value = text;
        field.setAttribute('readonly', '');
        field.style.position = 'fixed';
        field.style.opacity = '0';
        document.body.append(field);
        field.select();
        const copied = document.execCommand('copy');
        field.remove();

        return copied;
    }
}
