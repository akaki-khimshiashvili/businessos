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
 * Swaps every color in one step. Elements have different transitions (some fade, some snap), so a plain
 * attribute change leaves text and backgrounds changing at different moments. Where the browser can,
 * the whole page cross-fades as one picture; otherwise transitions are switched off for the swap.
 */
function swap(root: HTMLElement, change: () => void): void {
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const start = (document as Document & { startViewTransition?: (update: () => void) => unknown }).startViewTransition;

    if (start && !reduced) {
        root.dataset.themeSwap = 'fade';
        const transition = start.call(document, change) as { finished?: Promise<unknown> };
        // The new picture is the live page: element transitions must not run inside it, or text flashes mid-fade.
        void Promise.resolve(transition.finished).finally(() => delete root.dataset.themeSwap);

        return;
    }

    root.dataset.themeSwap = 'instant';
    change();
    void root.offsetHeight;
    requestAnimationFrame(() => requestAnimationFrame(() => delete root.dataset.themeSwap));
}

/**
 * Applies a theme preference to <html>. Storage access can throw (private mode, blocked
 * site data), so it is wrapped; the page still themes correctly without it.
 */
export function applyTheme(preference: ThemePreference): void {
    const root = document.documentElement;
    const change = () => {
        root.dataset.themePreference = preference;
        root.dataset.theme = resolve(preference);
    };

    swap(root, change);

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
