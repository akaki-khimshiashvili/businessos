/** The shortest the first-open loader stays up, so it never flashes, and the longest it can hold the page back. */
const MIN_MS = 600;
const MAX_MS = 4000;

let ready: Promise<void> | null = null;
let isDone = false;

/** True once the page's fonts and files have loaded (or the wait ran out) in this visit. */
export function pageIsReady(): boolean {
    return isDone;
}

/**
 * Resolves when the fonts and everything the page links to have finished loading, never sooner than MIN_MS and never
 * later than MAX_MS. Asked for once per visit: later screens of the same visit are ready at once.
 */
export function whenPageReady(): Promise<void> {
    ready ??= new Promise<void>((resolve) => {
        const loaded = Promise.all([
            document.fonts?.ready ?? Promise.resolve(),
            document.readyState === 'complete' ? Promise.resolve() : new Promise<void>((done) => window.addEventListener('load', () => done(), { once: true })),
        ]);

        const minimum = new Promise<void>((done) => window.setTimeout(done, MIN_MS));
        const maximum = new Promise<void>((done) => window.setTimeout(done, MAX_MS));

        Promise.race([Promise.all([loaded, minimum]), maximum]).then(() => {
            isDone = true;
            resolve();
        });
    });

    return ready;
}
