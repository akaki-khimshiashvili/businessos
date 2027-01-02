import '@fontsource-variable/geist';
import '@fontsource-variable/geist-mono';
import '@fontsource-variable/inter';
import '@fontsource-variable/noto-sans-georgian';
import '@fontsource-variable/noto-serif-georgian';
import '../css/app.css';
// Before Inertia starts: see the file.
import '@/lib/backButton';

import { createInertiaApp, router } from '@inertiajs/react';
import { echo } from '@inertiajs/react/echo';
import { configureEcho } from '@laravel/echo-react';
import type { ReactNode } from 'react';
import { DialogHost } from '@/Components/ui/Dialogs';
import { Toaster } from '@/Components/ui/Toaster';
import { NavigationLoader } from '@/Components/NavigationLoader';
import AdminAuthLayout from '@/Layouts/AdminAuthLayout';
import AdminLayout from '@/Layouts/AdminLayout';
import AppShell from '@/Layouts/AppShell';
import AuthLayout from '@/Layouts/AuthLayout';
import FocusLayout from '@/Layouts/FocusLayout';
import LegalLayout from '@/Layouts/LegalLayout';
import PublicBookingLayout from '@/Layouts/PublicBookingLayout';
import { authorizeChannel } from '@/lib/realtime';
import { watchSystemTheme } from '@/lib/theme';

// Realtime (Laravel Reverb). Private channels are authorized with the session cookie, read fresh on every
// subscribe, so a login that rotates the CSRF token never breaks the socket.
// A local Reverb speaks plain ws, but a page opened through an https tunnel may only use wss: it then connects through
// the page's own host, whose tunnel forwards /app/... to Reverb.
const throughHttpsTunnel = window.location.protocol === 'https:' && import.meta.env.VITE_REVERB_SCHEME === 'http';

configureEcho({
    broadcaster: 'reverb',
    authorizer: authorizeChannel,
    ...(throughHttpsTunnel ? { wsHost: window.location.hostname, wsPort: 443, wssPort: 443, forceTLS: true } : {}),
});

const AUTH_PAGES = ['Auth/', 'Invite/', 'NoShop'];

/**
 * The app's dialogs (confirm, copy, info) read the page's translations, so they must sit inside the Inertia tree: as the
 * outermost layout, they stay mounted between screens and the layouts below can change freely.
 */
function DialogLayer({ children }: { children?: ReactNode }) {
    return (
        <>
            {children}
            <DialogHost />
        </>
    );
}

createInertiaApp({
    pages: './Pages',
    title: (title) => (title ? `${title} · BusinessOS` : 'BusinessOS'),
    // Persistent layouts: the tab bar / sidebar stay mounted between screens.
    layout: (name) => [DialogLayer, (name === 'Website/Studio' || name === 'Website/ClinicStudio') ? FocusLayout : name.startsWith('Admin/Login') ? AdminAuthLayout : name.startsWith('Admin/') ? AdminLayout : name.startsWith('Legal/') ? LegalLayout : name.startsWith('Book/') ? PublicBookingLayout : AUTH_PAGES.some((prefix) => name.startsWith(prefix)) ? AuthLayout : AppShell],
    // The toaster lives outside the layouts so a toast survives a switch from auth screens to the app.
    withApp: (app) => (
        <>
            {app}
            <Toaster />
            <NavigationLoader />
        </>
    ),
    // Our own loader (Components/NavigationLoader) instead of the default bar.
    progress: false,
    // Prefetched pages open instantly. Fresh for 20s; after that (up to 5 min) the saved copy still shows at once
    // and is refreshed in the background. Hovering for a moment is enough to start loading.
    defaults: {
        prefetch: { cacheFor: ['20s', '5m'], hoverDelay: 60 },
    },
    // Live props (the bell, an open chat) refresh themselves when their broadcast arrives, also while another tab is in
    // front: coming back from Messenger, the chat already shows what was written meanwhile.
    live: echo({ pauseWhenHidden: false }),
});

watchSystemTheme();

// Anything that changes data (saving, sending, marking done) makes prefetched pages out of date: forget them,
// so the next page shows what was just done instead of a copy from before.
router.on('finish', (event) => {
    if (event.detail.visit.method !== 'get' && event.detail.visit.completed) {
        router.flushAll();
    }
});

// The server sets <html lang> only on a full load: keep it in step when the language is switched inside the app,
// for screen readers, the browser's translate offer and the loading card (which reads it).
// The switch saves with a PATCH and comes back as a new page, which fires `success`, not `navigate`.
const followLocale = (props: unknown) => {
    const locale = (props as { app?: { locale?: string } }).app?.locale;

    if (locale && document.documentElement.lang !== locale) {
        document.documentElement.lang = locale;
    }
};
router.on('navigate', (event) => followLocale(event.detail.page.props));
router.on('success', (event) => followLocale(event.detail.page.props));

// A clinic account has its own colours (see app.css). The server marks <html> on a full load; this keeps the mark
// right after signing in or out. The signup page sets it itself, from the choice being made.
const followBusiness = (page: { component: string; props: unknown }) => {
    if (page.component === 'Auth/Register' || page.component.startsWith('Book/')) {
        return;
    }

    if ((page.props as { shop?: { businessType?: string } | null }).shop?.businessType === 'clinic') {
        document.documentElement.dataset.business = 'clinic';
    } else {
        delete document.documentElement.dataset.business;
    }
};
router.on('navigate', (event) => followBusiness(event.detail.page));
router.on('success', (event) => followBusiness(event.detail.page));

if ('serviceWorker' in navigator && import.meta.env.PROD) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => {
            // Offline support is a bonus; the app works without it.
        });
    });
}
