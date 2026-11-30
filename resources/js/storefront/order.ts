import { money, paymentName, translate, type Lang } from './i18n';
import type { Buyer } from './store';
import type { Catalog, Channel, Product } from './types';

/**
 * The message a buyer sends to order one item: the item, the chosen options and its link. The link is what tells the
 * shop (and BusinessOS, which reads links to the website in incoming chats) exactly which product it is.
 */
export function orderMessage(catalog: Catalog, product: Product, choice: { size: string | null; color: string | null }, link: string, lang: Lang): string {
    return [translate(lang, 'Hello! I would like to order:'), `${product.name}${optionText(catalog, choice)}`, link].join('\n');
}

export interface OrderLine {
    product: Product;
    size: string | null;
    color: string | null;
    qty: number;
    link: string;
}

/**
 * The whole bag as one message: every item with its options, quantity, price and link, the total with delivery, and
 * where to deliver. The shop reads it in the chat and confirms; payment is agreed there.
 */
export function bagMessage(catalog: Catalog, lines: OrderLine[], buyer: Buyer, lang: Lang): string {
    const t = (key: string, replacements?: Record<string, string | number>) => translate(lang, key, replacements);
    const subtotal = lines.reduce((sum, line) => sum + line.product.price * line.qty, 0);
    const delivery = catalog.shop.deliveryFee;

    const items = lines.map((line, index) =>
        [`${index + 1}. ${line.product.name}${optionText(catalog, line)} × ${line.qty} — ${money(line.product.price * line.qty)}`, `   ${line.link}`].join('\n'),
    );

    const totals = [
        `${t('Items')}: ${money(subtotal)}`,
        delivery !== null ? `${t('Delivery')}: ${money(delivery)}` : null,
        `${t('Total')}: ${money(subtotal + (delivery ?? 0))}`,
    ].filter(Boolean);

    const details = [
        `${t('Name')}: ${buyer.name.trim()}`,
        `${t('Phone')}: ${buyer.phone.trim()}`,
        `${t('City')}: ${buyer.city.trim()}`,
        `${t('Address')}: ${buyer.address.trim()}`,
        buyer.payment ? `${t('Payment')}: ${paymentName(catalog.shop.paymentLabels, buyer.payment, lang)}` : null,
        buyer.note.trim() ? `${t('Note')}: ${buyer.note.trim()}` : null,
    ].filter(Boolean);

    return [t('Hello! I would like to order:'), '', ...items, '', ...totals, '', ...details].join('\n');
}

/** " (Size: M, Color: Black)", or nothing when no option was chosen. */
function optionText(catalog: Catalog, choice: { size: string | null; color: string | null }): string {
    const [first, second] = catalog.shop.options;
    const details = [choice.size ? `${first}: ${choice.size}` : null, choice.color ? `${second}: ${choice.color}` : null].filter(Boolean).join(', ');

    return details ? ` (${details})` : '';
}

/**
 * Copies the message and opens the chat in one tap (both must happen inside the tap, or phones block them).
 * Instagram cannot take a ready message, so the buyer pastes it; WhatsApp and Messenger get it filled in too.
 */
export function openChat(catalog: Catalog, channel: Channel, message: string, ref: string): void {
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
        url.searchParams.set('ref', ref);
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

/** The full address of a product's page, for links in messages. */
export function productLink(href: (to: string) => string, product: Product): string {
    return `${window.location.origin}${href(`p/${product.slug}`)}`;
}
