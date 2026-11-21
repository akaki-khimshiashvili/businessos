import type { Locale } from '@/types/global';

/**
 * Formats tetri (1 GEL = 100) for display: "1 250 ₾", "25,50 ₾" in Georgian, "25.50 ₾" in English.
 * Built by hand because browser Intl data for Georgian is inconsistent across Android versions.
 */
export function formatGel(tetri: number, locale: Locale = 'ka', options: { whole?: boolean } = {}): string {
    const negative = tetri < 0;
    const absolute = Math.abs(Math.round(options.whole ? Math.round(tetri / 100) * 100 : tetri));
    const lari = Math.floor(absolute / 100);
    const rest = absolute % 100;
    // Narrow no-break space: groups digits without ever wrapping a number across lines.
    const grouped = String(lari).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
    const decimals = rest === 0 ? '' : (locale === 'ka' ? ',' : '.') + String(rest).padStart(2, '0');

    return `${negative ? '−' : ''}${grouped}${decimals} ₾`;
}

/** Parses typed GEL ("25", "25,5", "1 250.00") into tetri, or null when it isn't a price. */
export function parseGel(input: string): number | null {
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
