import '@inertiajs/core';
import type { route as routeFn } from 'ziggy-js';

declare global {
    /** Named Laravel routes, provided by Ziggy's @routes directive. */
    var route: typeof routeFn;
}

export type Locale = 'ka' | 'en';
export type ThemePreference = 'system' | 'light' | 'dark';
export type ShopRole = 'owner' | 'staff';

export interface AuthUser {
    id: number;
    name: string;
    email: string;
    phone: string | null;
    locale: Locale;
    theme: ThemePreference;
    emailVerified: boolean;
}

export interface SharedProps {
    [key: string]: unknown;
    app: { name: string; locale: Locale; locales: Locale[] };
    auth: { user: AuthUser | null };
    shop: { id: number; name: string; role: ShopRole } | null;
    can: { manageShop: boolean; manageTeam: boolean; viewFinancials: boolean };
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
