import fonts from './fonts.json';

/**
 * The fonts a shop website can use (fonts.json, read by the server too). A few have their own Georgian letters; the
 * others draw Georgian in the Noto face that suits them (sans or serif), so a title never mixes in a system font.
 *
 * Each font beyond the built-in ones has its own small stylesheet: a page loads only the fonts it uses. The server puts
 * the chosen ones in the page's <head>; `useFonts` adds one when the look changes on the page (the owner's preview).
 */
export interface Font {
    name: string;
    /** For the owner's picker: own Georgian letters, sans, display, serif, script, mono. */
    group: 'georgian' | 'sans' | 'display' | 'serif' | 'script' | 'mono';
    georgian: boolean;
    /** The CSS font-family stack, Georgian fallback included. */
    stack: string;
    /** The same as plain families (no variables), for the owner's picker. */
    sample: string;
    /** "72%" for the condensed face (a narrowed Noto Sans Georgian); "100%" otherwise. */
    stretch: string;
    /** Its stylesheet. */
    css: string;
    /** Part of the website's own stylesheet already (its sheet is for the owner's picker only). */
    builtin: boolean;
}

export const FONTS = fonts as Record<string, Font>;

export function font(id: string | undefined, fallback = 'sans'): Font {
    return FONTS[id ?? fallback] ?? FONTS[fallback];
}

/** Where each font's stylesheet is (StoreConfig.fonts), set once at start. */
let urls: Record<string, string> = {};

export function setFontUrls(map: Record<string, string> | undefined): void {
    urls = map ?? {};
}

/** Adds the stylesheets of these fonts to the page, once each (the ones already there are left alone). */
export function loadFonts(ids: (string | undefined)[]): void {
    for (const id of ids) {
        const url = id ? urls[id] : undefined;

        if (url && !document.querySelector(`link[data-font="${id}"]`)) {
            const link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = url;
            link.dataset.font = id;
            document.head.append(link);
        }
    }
}
