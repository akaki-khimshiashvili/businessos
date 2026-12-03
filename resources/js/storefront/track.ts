import type { StoreConfig } from './types';

/**
 * Tells the shop which products buyers open, for the owner's Insights ("lots of interest, few sales"). Only a product
 * id is sent: no cookies, no visitor details. Each product counts once per visit, and never in the owner's preview.
 */
let endpoint: string | null = null;

export function setViewsEndpoint(config: StoreConfig): void {
    endpoint = config.preview || config.closed ? null : config.api.replace(/catalog\.json$/, 'views');
}

export function trackView(productId: number): void {
    if (!endpoint) {
        return;
    }

    const key = `sf:viewed:${endpoint}`;
    let seen: number[] = [];

    try {
        seen = JSON.parse(sessionStorage.getItem(key) ?? '[]') as number[];
    } catch {
        seen = [];
    }

    if (seen.includes(productId)) {
        return;
    }

    try {
        sessionStorage.setItem(key, JSON.stringify([...seen, productId]));
    } catch {
        // Private mode: it may count again on the next visit, nothing more.
    }

    // keepalive: still sent when the buyer leaves the page right away.
    fetch(endpoint, {
        method: 'POST',
        keepalive: true,
        headers: { 'Content-Type': 'text/plain', 'ngrok-skip-browser-warning': '1' },
        body: JSON.stringify({ product: productId }),
    }).catch(() => undefined);
}
