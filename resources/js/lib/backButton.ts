type Handler = () => boolean;

const handlers = new Set<Handler>();

/**
 * Lets a page handle the browser's Back and Forward itself (a step inside the page), by returning true. Otherwise Inertia
 * rebuilds the page, which drops unsaved edits. Returns the way to stop listening.
 */
export function onHistoryStep(handler: Handler): () => void {
    handlers.add(handler);

    return () => {
        handlers.delete(handler);
    };
}

// Window listeners run in the order they were added, so app.tsx imports this file to be ahead of Inertia's own.
window.addEventListener('popstate', (event) => {
    const handled = [...handlers].map((handler) => handler());

    if (handled.includes(true)) {
        event.stopImmediatePropagation();
    }
});
