import type { CurrencyCode, Locale } from '@/types/global';

/**
 * Money is stored as integer minor units (1 GEL = 100 tetri, 1 USD/EUR = 100 cents) in the shop's currency.
 * The shop's currency is set once per page by the app layout (setMoneyCurrency), so screens just call formatMoney().
 * Pass `currency` only for an amount in a different currency (an admin list, a plan paid in another currency).
 */
let shopCurrency: CurrencyCode = 'GEL';

const SYMBOLS: Record<CurrencyCode, string> = { GEL: '₾', USD: '$', EUR: '€' };

/** Called by the layouts with the shared `shop.currency` prop before the page renders. */
export function setMoneyCurrency(currency: CurrencyCode | null | undefined): void {
    shopCurrency = currency ?? 'GEL';
}

export function moneyCurrency(): CurrencyCode {
    return shopCurrency;
}

/** "₾", "$" or "€" — for price inputs and chart axes. */
export function currencySymbol(currency: CurrencyCode = shopCurrency): string {
    return SYMBOLS[currency];
}

/** Whether the symbol goes before the number ("$25", "€25") or after it ("25 ₾"). */
export function symbolFirst(currency: CurrencyCode = shopCurrency): boolean {
    return currency !== 'GEL';
}

/**
 * Formats minor units for display: "1 250 ₾", "25,50 ₾" (ka), "25.50 ₾" (en); "$1,250.50" (en), "$1 250,50" (ka).
 * Built by hand because browser Intl data for Georgian is inconsistent across Android versions.
 */
export function formatMoney(minor: number, locale: Locale = 'ka', options: { whole?: boolean; currency?: CurrencyCode } = {}): string {
    const currency = options.currency ?? shopCurrency;
    const negative = minor < 0;
    const absolute = Math.abs(Math.round(options.whole ? Math.round(minor / 100) * 100 : minor));
    const units = Math.floor(absolute / 100);
    const rest = absolute % 100;
    // Lari keep the narrow no-break space in both languages; dollars and euros use commas in English.
    // A narrow no-break space never wraps a number across lines.
    const separator = currency !== 'GEL' && locale === 'en' ? ',' : ' ';
    const grouped = String(units).replace(/\B(?=(\d{3})+(?!\d))/g, separator);
    const decimals = rest === 0 ? '' : (locale === 'ka' ? ',' : '.') + String(rest).padStart(2, '0');
    const sign = negative ? '−' : '';

    return symbolFirst(currency) ? `${sign}${SYMBOLS[currency]}${grouped}${decimals}` : `${sign}${grouped}${decimals} ${SYMBOLS[currency]}`;
}

/** Parses a typed amount ("25", "25,5", "1 250.00", "$25") into minor units, or null when it isn't a price. */
export function parseMoney(input: string): number | null {
    const cleaned = input.replace(/[^\d.,]/g, '');

    if (cleaned === '') {
        return null;
    }

    const lastSeparator = Math.max(cleaned.lastIndexOf('.'), cleaned.lastIndexOf(','));
    const hasDecimals = lastSeparator !== -1 && cleaned.length - lastSeparator - 1 <= 2;
    const whole = (hasDecimals ? cleaned.slice(0, lastSeparator) : cleaned).replace(/[.,]/g, '');
    const fraction = hasDecimals ? cleaned.slice(lastSeparator + 1).padEnd(2, '0') : '00';
    const value = Number(`${whole || '0'}.${fraction}`);

    return Number.isFinite(value) ? Math.round(value * 100) : null;
}

/**
 * Swaps the lari sign in a sentence for the shop's currency ("10 ₾ off" becomes "$10 off" for a dollar shop).
 * Used on example texts whose translation keys spell amounts with "₾".
 */
export function localizeCurrency(text: string): string {
    if (shopCurrency === 'GEL') {
        return text;
    }

    const symbol = SYMBOLS[shopCurrency];

    return text.replace(/(\d[\d\s.,]*\d|\d)\s?₾/g, `${symbol}$1`).replace(/₾/g, symbol);
}

/** @deprecated Use formatMoney: kept until every screen has moved over. */
export const formatGel = formatMoney;

/** @deprecated Use parseMoney. */
export const parseGel = parseMoney;
