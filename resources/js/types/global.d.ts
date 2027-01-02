import '@inertiajs/core';
import type { route as routeFn } from 'ziggy-js';

declare global {
    /** Named Laravel routes, provided by Ziggy's @routes directive. */
    var route: typeof routeFn;
}

/** Shops sell, and pay for their plan, in one of these. */
export type CurrencyCode = 'GEL' | 'USD' | 'EUR';

export type Locale = 'ka' | 'en';
export type ThemePreference = 'system' | 'light' | 'dark';
export type ShopRole = 'owner' | 'staff' | 'doctor';
/** An online shop, a clinic or an appointments business (services instead of products and orders), or an AI responder (answers questions in chats only). */
export type BusinessType = 'shop' | 'clinic' | 'appointments' | 'responder';
/** What an appointments business does: picks the icon and the suggestions, never the engine. */
export type AppointmentKind = 'barbershop' | 'hair_beauty' | 'nails' | 'spa' | 'tattoo' | 'fitness' | 'pets' | 'auto' | 'pro' | 'other';
export type ShopType = 'clothing' | 'shoes' | 'cosmetics' | 'jewelry' | 'electronics' | 'food' | 'home' | 'other';

export interface AuthUser {
    id: number;
    name: string;
    email: string;
    phone: string | null;
    locale: Locale;
    theme: ThemePreference;
    emailVerified: boolean;
    /** Operator of BusinessOS itself: sees the admin panel. */
    isAdmin: boolean;
}

export type NotificationKind = 'chat' | 'handoff' | 'lead' | 'order' | 'stock' | 'restock' | 'summary' | 'expense' | 'assistant' | 'billing' | 'trial' | 'support' | 'appointment' | 'test';

/** One entry in the bell, already worded in the reader's language. */
export interface NotificationItem {
    id: string;
    kind: NotificationKind;
    /** Chats: the topic, for the icon and color. */
    intent: 'order' | 'size' | 'price' | 'stock' | 'delivery' | 'return' | 'info' | null;
    /** Stock: running low or sold out. */
    level: 'low' | 'out' | null;
    title: string;
    body: string;
    url: string;
    /** Payments: the amount in tetri. */
    amount: number | null;
    read: boolean;
    createdAt: string;
    sound: 'message' | 'order';
    /** How many notifications about the same thing this line stands for. */
    count: number;
    /** What it is about ("post:123", "orders"): a burst about one thing alerts once. */
    group: string | null;
    /** Chats: a comment under a post, not a message. */
    comment: boolean;
}

/** What a live `notification.created` broadcast carries. */
export interface NotificationBroadcast {
    shopId: number;
    item: NotificationItem;
}

export interface SharedProps {
    [key: string]: unknown;
    app: { name: string; locale: Locale; locales: Locale[] };
    auth: { user: AuthUser | null };
    shop: { id: number; name: string; businessType: BusinessType; appointmentKind: AppointmentKind | null; role: ShopRole; country: string; isGeorgian: boolean; currency: CurrencyCode; timezone: string; doctorId: number | null } | null;
    /** Switches from config/features.php: what is off is hidden. */
    features: { deliveryServices: boolean };
    /** Whether the in-app assistant can be asked. */
    assistant: boolean;
    /** Signed in to the admin console (its own sign-in); only on /admin pages. */
    admin: { name: string; email: string; environment: string; testPayments: boolean; openAlerts: number; newRequests: number } | null;
    /** What the signed-in person may do here: the owner everything, staff what the owner switched on (Team). */
    can: {
        manageShop: boolean;
        manageTeam: boolean;
        viewFinancials: boolean;
        orders: boolean;
        chats: boolean;
        products: boolean;
        customers: boolean;
        posts: boolean;
        own_visits: boolean;
        hand_over: boolean;
        /** A doctor may see the income from their own visits. */
        own_money: boolean;
        sales: boolean;
        ads: boolean;
        money: boolean;
        delete: boolean;
        website: boolean;
        /** Reception may change doctors' profiles, services and hours (clinics). */
        manage_doctors: boolean;
    };
    /** What the shop sells and what a product's two options are called there. Null outside a shop. */
    catalog: { type: ShopType; options: [string, string]; quickValues: string[]; quickGroups: { label: string; values: string[] }[] } | null;
    /** Buyer chats not yet handled in the current shop. Null outside a shop. */
    openChats: number | null;
    /** The free trial, for the owner's banner; null once a plan is bought (and for staff). */
    trial: { plan: string; daysLeft: number; repliesLeft: number; ended: boolean } | null;
    /** Live: refreshed by Reverb whenever a notification arrives. Null outside a shop. */
    notifications: { unread: number; items: NotificationItem[] } | null;
    /** A clinic doctor's good-morning card, once a day. */
    greeting: { hour: number; visits: number; nextTime: string | null } | null;
    translations: Record<string, string>;
}

export interface FlashData {
    success?: string;
    error?: string;
    inviteUrl?: string;
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: SharedProps;
        flashDataType: FlashData;
        errorValueType: string;
    }
}

/** The Cloudflare Turnstile widget (https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit). */
interface TurnstileApi {
    render: (
        container: HTMLElement,
        options: {
            sitekey: string;
            theme?: 'auto' | 'light' | 'dark';
            size?: 'normal' | 'flexible' | 'compact';
            language?: string;
            callback?: (token: string) => void;
            'expired-callback'?: () => void;
            'error-callback'?: () => void;
            'timeout-callback'?: () => void;
        },
    ) => string;
    reset: (widgetId?: string) => void;
    remove: (widgetId?: string) => void;
}

declare global {
    interface Window {
        turnstile?: TurnstileApi;
    }
}
