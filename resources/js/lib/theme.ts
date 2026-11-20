import type { ThemePreference } from '@/types/global';

const STORAGE_KEY = 'bos-theme';
const media = () => window.matchMedia('(prefers-color-scheme: dark)');

function resolve(preference: ThemePreference): 'light' | 'dark' {
    if (preference === 'system') {
        return media().matches ? 'dark' : 'light';
    }

    return preference;
}

/**
 * Applies a theme preference to <html>. Storage access can throw (private mode, blocked
 * site data), so it is wrapped; the page still themes correctly without it.
 */
export function applyTheme(preference: ThemePreference): void {
    const root = document.documentElement;
    root.dataset.themePreference = preference;
    root.dataset.theme = resolve(preference);

    try {
        localStorage.setItem(STORAGE_KEY, preference);
    } catch {
        // Not critical: the server-side preference still applies on next load.
    }
}

export function currentPreference(): ThemePreference {
    const value = document.documentElement.dataset.themePreference;

    return value === 'light' || value === 'dark' ? value : 'system';
}

/** Keeps "system" in sync when the OS switches between light and dark. */
export function watchSystemTheme(): () => void {
    const query = media();
    const onChange = () => {
        if (currentPreference() === 'system') {
            document.documentElement.dataset.theme = query.matches ? 'dark' : 'light';
        }
    };

    query.addEventListener('change', onChange);

    return () => query.removeEventListener('change', onChange);
}
