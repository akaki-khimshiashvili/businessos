import '@fontsource-variable/inter';
import '@fontsource-variable/noto-sans-georgian';
import '../css/app.css';

import { createInertiaApp } from '@inertiajs/react';
import { Toaster } from '@/Components/ui/Toaster';
import AppShell from '@/Layouts/AppShell';
import AuthLayout from '@/Layouts/AuthLayout';
import { watchSystemTheme } from '@/lib/theme';

const AUTH_PAGES = ['Auth/', 'Invite/', 'NoShop'];

createInertiaApp({
    pages: './Pages',
    title: (title) => (title ? `${title} · BusinessOS` : 'BusinessOS'),
    // Persistent layouts: the tab bar / sidebar stay mounted between screens.
    layout: (name) => (AUTH_PAGES.some((prefix) => name.startsWith(prefix)) ? AuthLayout : AppShell),
    // The toaster lives outside the layouts so a toast survives a switch from auth screens to the app.
    withApp: (app) => (
        <>
            {app}
            <Toaster />
        </>
    ),
    progress: { color: 'var(--accent)', delay: 200 },
});

watchSystemTheme();

if ('serviceWorker' in navigator && import.meta.env.PROD) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => {
            // Offline support is a bonus; the app works without it.
        });
    });
}
