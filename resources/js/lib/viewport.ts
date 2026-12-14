import { useLayoutEffect, useState, useSyncExternalStore } from 'react';

/** A phone held upright, or on its side: too small for a floating window once the keyboard is up. */
const phoneQuery = '(max-width: 639.98px), (pointer: coarse) and (max-height: 31.25rem)';

function subscribeToPhone(changed: () => void): () => void {
    const query = window.matchMedia(phoneQuery);
    query.addEventListener('change', changed);

    return () => query.removeEventListener('change', changed);
}

export function useIsPhone(): boolean {
    return useSyncExternalStore(subscribeToPhone, () => window.matchMedia(phoneQuery).matches, () => false);
}

export type VisibleViewport = { top: number; height: number; keyboard: boolean };

/**
 * The part of the screen not covered by the on-screen keyboard. CSS units such as dvh do not shrink for the
 * keyboard, and iOS also scrolls the page under it, so both the height and the offset are needed.
 * Null while inactive.
 */
export function useVisibleViewport(active: boolean): VisibleViewport | null {
    const [visible, setVisible] = useState<VisibleViewport | null>(null);

    useLayoutEffect(() => {
        const viewport = window.visualViewport;

        if (!active || !viewport) {
            return;
        }

        const measure = () => {
            // Pinch zoom shrinks the visual viewport too; the layout stays as it was then.
            if (viewport.scale > 1.01) {
                return;
            }

            setVisible({
                top: viewport.offsetTop,
                height: viewport.height,
                keyboard: document.documentElement.clientHeight - viewport.height > 120,
            });
        };

        measure();
        viewport.addEventListener('resize', measure);
        viewport.addEventListener('scroll', measure);

        return () => {
            viewport.removeEventListener('resize', measure);
            viewport.removeEventListener('scroll', measure);
            setVisible(null);
        };
    }, [active]);

    return visible;
}
