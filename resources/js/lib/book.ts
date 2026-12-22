import { xsrfToken } from '@/lib/realtime';
import { addDays, weekdayOf, WEEKDAYS, type WeekRange } from '@/lib/clinic';
import { formatDuration } from '@/lib/duration';
import { formatMoney } from '@/lib/money';
import type { AppointmentKind, BusinessType, Locale } from '@/types/global';

export interface PublicClinic {
    name: string;
    /** 'appointments' for a barbershop, salon or studio: everyday wording and the plain look. */
    businessType?: BusinessType;
    appointmentKind?: AppointmentKind | null;
    phone: string | null;
    address: string | null;
    city: string | null;
    timezone: string;
    currency: 'GEL' | 'USD' | 'EUR';
    slug: string;
    url: string;
    hours: WeekRange[];
}

export interface Offer {
    doctorId: number;
    price: number | null;
    /** The regular price while the service is on sale: shown struck through. */
    wasPrice: number | null;
    priceFrom: boolean;
    durationMinutes: number;
    note: string | null;
}

export interface PublicService {
    id: number;
    name: string;
    category: string | null;
    description: string | null;
    /** The services inside a group; empty for an ordinary service. */
    includes: string[];
    price: number | null;
    wasPrice: number | null;
    priceFrom: boolean;
    durationMinutes: number;
    offers: Offer[];
}

export interface PublicDoctor {
    id: number;
    name: string;
    specialty: string | null;
    bio: string | null;
    languages: string[];
    experienceYears: number | null;
    photoUrl: string | null;
}

export interface FreeSlot {
    time: string;
    endTime: string;
    doctorId: number;
    doctorName: string;
}

export interface Availability {
    days: Record<string, number>;
    slots: Record<string, FreeSlot[]>;
    next: string | null;
    today: string;
    lastDate: string;
    timezone: string;
}

/** A website booking that waits for the code texted to the patient (see VerificationPanel). */
export interface Verification {
    expiresAt: string;
    resendAt: string;
    resendsLeft: number;
    attemptsLeft: number;
    phoneEnd: string;
    minutes: number;
}

export interface PublicVisit {
    status: 'pending' | 'confirmed' | 'arrived' | 'completed' | 'cancelled' | 'no_show';
    serviceName: string | null;
    price: number | null;
    doctor: { name: string; specialty: string | null } | null;
    date: string;
    time: string;
    endTime: string;
    patientName: string;
    canChange: boolean;
    isPast: boolean;
    verification: Verification | null;
}

export interface Reply<T> {
    ok: boolean;
    status: number;
    data: (T & { message?: string; reason?: string; refresh?: boolean; verification?: Verification | null; errors?: Record<string, string[]> }) | null;
}

/** A JSON call to the public booking routes; never throws, so the page can explain a refusal. */
export async function call<T>(method: 'GET' | 'POST', url: string, body?: Record<string, unknown>): Promise<Reply<T>> {
    try {
        const response = await fetch(url, {
            method,
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrfToken() },
            body: body ? JSON.stringify(body) : undefined,
        });

        return { ok: response.ok, status: response.status, data: await response.json().catch(() => null) };
    } catch {
        return { ok: false, status: 0, data: null };
    }
}

/** "50 ₾", "from 50 ₾", "Free" or "Price on request". */
export function priceText(t: (key: string, replacements?: Record<string, string | number>) => string, locale: Locale, price: number | null, from: boolean, currency?: PublicClinic['currency']): string {
    if (price === null) {
        return t('Price on request');
    }

    if (price === 0) {
        return t('Free');
    }

    const amount = formatMoney(price, locale, { currency });

    return from ? t('from :price', { price: amount }) : amount;
}

export function durationText(t: (key: string, replacements?: Record<string, string | number>) => string, minutes: number): string {
    return formatDuration(t, minutes);
}

/** Opening hours as short lines: "Mon–Fri 10:00–18:00". */
export function hoursLines(hours: WeekRange[], locale: Locale, closed: string): string[] {
    const names = WEEKDAYS[locale === 'ka' ? 'ka' : 'en'].map((name) => (locale === 'ka' ? name.slice(0, 3) : name.slice(0, 3)));
    const perDay = Array.from({ length: 7 }, (_, index) =>
        hours
            .filter((row) => row.weekday === index + 1)
            .sort((a, b) => a.start.localeCompare(b.start))
            .map((row) => `${row.start}–${row.end}`)
            .join(', '),
    );
    const lines: string[] = [];

    for (let day = 0; day < 7; ) {
        let end = day;

        while (end + 1 < 7 && perDay[end + 1] === perDay[day]) {
            end++;
        }

        const label = end === day ? names[day] : `${names[day]}–${names[end]}`;
        lines.push(`${label} ${perDay[day] === '' ? closed : perDay[day]}`);
        day = end + 1;
    }

    return lines;
}

/** The cells of a month grid, Monday first: null for the empty cells before the 1st. */
export function monthCells(month: string): (string | null)[] {
    const first = `${month}-01`;
    const cells: (string | null)[] = Array.from({ length: weekdayOf(first) - 1 }, () => null);

    for (let date = first; date.startsWith(month); date = addDays(date, 1)) {
        cells.push(date);
    }

    return cells;
}

export function shiftMonth(month: string, by: number): string {
    const [year, number] = month.split('-').map(Number);
    const index = year * 12 + (number - 1) + by;

    return `${Math.floor(index / 12)}-${String((index % 12) + 1).padStart(2, '0')}`;
}

export function newKey(): string {
    return globalThis.crypto?.randomUUID?.().replaceAll('-', '') ?? Array.from({ length: 32 }, () => Math.floor(Math.random() * 16).toString(16)).join('');
}

const GEORGIAN_TO_LATIN: Record<string, string> = {
    ა: 'a', ბ: 'b', გ: 'g', დ: 'd', ე: 'e', ვ: 'v', ზ: 'z', თ: 't', ი: 'i', კ: 'k', ლ: 'l', მ: 'm', ნ: 'n', ო: 'o', პ: 'p', ჟ: 'zh', რ: 'r', ს: 's',
    ტ: 't', უ: 'u', ფ: 'p', ქ: 'k', ღ: 'gh', ყ: 'k', შ: 'sh', ჩ: 'ch', ც: 'ts', ძ: 'dz', წ: 'ts', ჭ: 'ch', ხ: 'kh', ჯ: 'j', ჰ: 'h',
};

/**
 * A loose Latin key for searching: Georgian letters become Latin, accents, apostrophes and punctuation go, q and c fold
 * into k (c stays in "ch"), so "kariesi", "cariesi" and "კარიესი" share one key.
 */
export function searchKey(text: string): string {
    return Array.from(text.normalize('NFD').toLowerCase())
        .map((char) => GEORGIAN_TO_LATIN[char] ?? char)
        .join('')
        .replace(/\p{M}/gu, '')
        .replace(/[^\p{L}\p{N}\s]/gu, '')
        .replace(/q/g, 'k')
        .replace(/c(?!h)/g, 'k')
        .replace(/\s+/g, ' ')
        .trim();
}

/** True when every word of the query is found in the text, as typed or by its loose Latin key. */
export function matches(query: string, ...fields: (string | null | undefined)[]): boolean {
    const tokens = query.toLowerCase().split(/\s+/).filter(Boolean);

    if (tokens.length === 0) {
        return true;
    }

    const plain = fields.filter(Boolean).join(' ').toLowerCase();
    const key = searchKey(plain);

    return tokens.every((token) => plain.includes(token) || key.includes(searchKey(token)));
}

const WEEKDAY_SHORT = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

/** The clinic's clock right now: ISO weekday (1 = Monday) and minutes since midnight. */
export function clinicClock(timezone: string, now: Date = new Date()): { weekday: number; minutes: number } {
    const parts = Object.fromEntries(
        new Intl.DateTimeFormat('en-US', { timeZone: timezone, weekday: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(now).map((part) => [part.type, part.value]),
    );

    return { weekday: WEEKDAY_SHORT.indexOf(parts.weekday) + 1, minutes: Number(parts.hour) * 60 + Number(parts.minute) };
}

const minutesOf = (time: string): number => Number(time.slice(0, 2)) * 60 + Number(time.slice(3, 5));

/** Whether the clinic is open now (with the closing time), or when it opens next. */
export function openStatus(hours: WeekRange[], timezone: string, now: Date = new Date()): { open: true; until: string } | { open: false; weekday: number | null; time: string | null; today: boolean } {
    if (hours.length === 0) {
        return { open: false, weekday: null, time: null, today: false };
    }

    const clock = clinicClock(timezone, now);
    const current = hours.find((row) => row.weekday === clock.weekday && minutesOf(row.start) <= clock.minutes && clock.minutes < minutesOf(row.end));

    if (current) {
        return { open: true, until: current.end };
    }

    for (let offset = 0; offset <= 7; offset++) {
        const weekday = ((clock.weekday - 1 + offset) % 7) + 1;
        const next = hours
            .filter((row) => row.weekday === weekday && (offset > 0 || minutesOf(row.start) > clock.minutes))
            .sort((a, b) => a.start.localeCompare(b.start))[0];

        if (next) {
            return { open: false, weekday, time: next.start, today: offset === 0 };
        }
    }

    return { open: false, weekday: null, time: null, today: false };
}

/** "Thu 19 Dec". */
export function shortDate(date: string, locale: Locale): string {
    const names = WEEKDAYS[locale === 'ka' ? 'ka' : 'en'];
    const months = {
        ka: ['იან', 'თებ', 'მარ', 'აპრ', 'მაი', 'ივნ', 'ივლ', 'აგვ', 'სექ', 'ოქტ', 'ნოე', 'დეკ'],
        en: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
    }[locale === 'ka' ? 'ka' : 'en'];

    return `${names[weekdayOf(date) - 1].slice(0, 3)} ${Number(date.slice(8))} ${months[Number(date.slice(5, 7)) - 1]}`;
}

/** Whether a time on the clinic's clock (date "2026-12-24", time "10:30") starts sooner than the given hours from now. */
export function startsWithinHours(timezone: string, date: string, time: string, hours: number, now: Date = new Date()): boolean {
    if (hours <= 0) {
        return false;
    }

    const [year, month, day] = date.split('-').map(Number);
    const [hour, minute] = time.split(':').map(Number);
    const guess = Date.UTC(year, month - 1, day, hour, minute);

    try {
        const parts = Object.fromEntries(
            new Intl.DateTimeFormat('en-GB', { timeZone: timezone, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' })
                .formatToParts(new Date(guess))
                .map((part) => [part.type, Number(part.value)]),
        );
        const offset = Date.UTC(parts.year, parts.month - 1, parts.day, parts.hour, parts.minute) - guess;

        return guess - offset < now.getTime() + hours * 3600_000;
    } catch {
        return false;
    }
}
