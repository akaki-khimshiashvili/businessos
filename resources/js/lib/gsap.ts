/**
 * GSAP for the sign-in screens only, fetched when one of them opens so the rest of the app does not carry it.
 */
type Gsap = typeof import('gsap').gsap;

let library: Gsap | null = null;
let loading: Promise<void> | null = null;

/** The library once it has arrived; null before that, or when it could not be fetched. */
export function loadedGsap(): Gsap | null {
    return library;
}

/** Resolves once GSAP has arrived, or could not be fetched (the page then simply stays still). */
export function loadGsap(): Promise<void> {
    loading ??= import('gsap').then(
        (module) => {
            library = module.gsap;
        },
        () => {
            loading = null;
        },
    );

    return loading;
}
