import { Ellipsis, Home, Landmark, Megaphone, Package, Plug, Repeat, Truck, Users, type LucideIcon } from 'lucide-react';

export type ExpenseCategory = 'ads' | 'packaging' | 'rent' | 'salaries' | 'delivery' | 'subscriptions' | 'utilities' | 'taxes' | 'other';
export type ExpenseFrequency = 'weekly' | 'monthly' | 'quarterly' | 'yearly';
export type OrderChannel = 'instagram' | 'facebook' | 'whatsapp' | 'viber' | 'phone' | 'other';

/** Category label (English key for t()), icon and icon tint. Tints are identity chips, never chart series colors. */
export const CATEGORIES: Record<ExpenseCategory, { label: string; icon: LucideIcon; tint: string }> = {
    ads: { label: 'Ads', icon: Megaphone, tint: 'bg-[#d62976]' },
    packaging: { label: 'Packaging', icon: Package, tint: 'bg-[#ff9f0a]' },
    rent: { label: 'Rent', icon: Home, tint: 'bg-[#7088b0]' },
    salaries: { label: 'Salaries', icon: Users, tint: 'bg-[#30b0c7]' },
    delivery: { label: 'Delivery', icon: Truck, tint: 'bg-[#34c759]' },
    subscriptions: { label: 'Subscriptions', icon: Repeat, tint: 'bg-[#af52de]' },
    utilities: { label: 'Utilities', icon: Plug, tint: 'bg-[#007aff]' },
    taxes: { label: 'Taxes', icon: Landmark, tint: 'bg-[#8e8e93]' },
    other: { label: 'Other', icon: Ellipsis, tint: 'bg-[#a2845e]' },
};

export const CATEGORY_ORDER: ExpenseCategory[] = ['ads', 'packaging', 'rent', 'salaries', 'delivery', 'subscriptions', 'utilities', 'taxes', 'other'];

/** The categories a business can choose from: one that takes bookings delivers nothing. */
export function categoriesFor(hasBookings: boolean): ExpenseCategory[] {
    return hasBookings ? CATEGORY_ORDER.filter((category) => category !== 'delivery') : CATEGORY_ORDER;
}

/** A category's name (English key for t()): what a shop spends on packaging, a salon or a clinic spends on supplies. */
export function categoryLabel(category: ExpenseCategory, hasBookings: boolean): string {
    return hasBookings && category === 'packaging' ? 'Supplies' : CATEGORIES[category].label;
}

export const FREQUENCIES: Record<ExpenseFrequency, { label: string; per: string; monthlyFactor: number }> = {
    weekly: { label: 'Every week', per: 'week', monthlyFactor: 52 / 12 },
    monthly: { label: 'Every month', per: 'month', monthlyFactor: 1 },
    quarterly: { label: 'Every 3 months', per: '3 months', monthlyFactor: 1 / 3 },
    yearly: { label: 'Every year', per: 'year', monthlyFactor: 1 / 12 },
};

export const CHANNEL_LABELS: Record<OrderChannel, string> = {
    instagram: 'Instagram',
    facebook: 'Facebook',
    whatsapp: 'WhatsApp',
    viber: 'Viber',
    phone: 'Phone',
    other: 'Other',
};

/** Same rules as the server (ExpenseFrequency::next): month steps never overflow, the start day is kept. */
export function nextDate(date: Date, frequency: ExpenseFrequency, anchorDay: number): Date {
    if (frequency === 'weekly') {
        return new Date(date.getFullYear(), date.getMonth(), date.getDate() + 7);
    }

    const months = frequency === 'monthly' ? 1 : frequency === 'quarterly' ? 3 : 12;
    const target = new Date(date.getFullYear(), date.getMonth() + months, 1);
    const daysInMonth = new Date(target.getFullYear(), target.getMonth() + 1, 0).getDate();

    return new Date(target.getFullYear(), target.getMonth(), Math.min(anchorDay, daysInMonth));
}

/** First payment date on or after today, for a schedule starting on `startsOn` (YYYY-MM-DD). */
export function firstDueFrom(startsOn: string, frequency: ExpenseFrequency, today: string): Date | null {
    const start = parseDate(startsOn);
    const from = parseDate(today);

    if (!start || !from) {
        return null;
    }

    let date = start;

    for (let guard = 0; date < from && guard < 2000; guard++) {
        date = nextDate(date, frequency, start.getDate());
    }

    return date;
}

export function parseDate(value: string): Date | null {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);

    return match ? new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3])) : null;
}

export function daysBetween(from: Date, to: Date): number {
    return Math.round((to.getTime() - from.getTime()) / 86_400_000);
}
