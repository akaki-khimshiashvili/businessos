import type { TemplateId } from './types';

/**
 * The website templates: one made for each kind of shop (App\Enums\WebsiteTemplate::forShopType), any of them can be
 * picked. A template is a palette for light and dark, a type pairing and a few layout choices; the page structure is
 * shared, so every template sorts, filters and orders the same way.
 */
export interface Palette {
    /** Page background, raised surfaces, text, quieter text, hairlines, the accent and text on it, photo placeholders. */
    bg: string;
    surface: string;
    ink: string;
    muted: string;
    line: string;
    accent: string;
    accentInk: string;
    tint: string;
    sale: string;
}

export interface Template {
    id: TemplateId;
    /** Template name and one line about it (translation keys of the app, for the owner's picker). */
    name: string;
    blurb: string;
    light: Palette;
    dark: Palette;
    /** Titles in the serif (Noto Serif Georgian) or the sans (Inter + Noto Sans Georgian). */
    display: 'serif' | 'sans';
    displayWeight: number;
    /** Photo shape and corner radius of product cards and buttons. */
    ratio: '3 / 4' | '4 / 5' | '1 / 1';
    radius: string;
    buttonRadius: string;
    /** Hero: a big statement title, a solid accent banner, or a quiet centred title. */
    hero: 'statement' | 'banner' | 'centered';
    /** Product cards: text under the photo, or on a raised card. */
    card: 'bare' | 'raised';
    /** Desktop columns of the product grid. */
    columns: 3 | 4;
}

const neutralDark = (accent: string, accentInk = '#111111', tint = '#24221f'): Palette => ({
    bg: '#121212',
    surface: '#1c1c1c',
    ink: '#f2f0ec',
    muted: '#a9a59e',
    line: 'rgb(255 255 255 / 0.1)',
    accent,
    accentInk,
    tint,
    sale: '#ff7a6b',
});

export const TEMPLATES: Record<TemplateId, Template> = {
    atelier: {
        id: 'atelier',
        name: 'Atelier',
        blurb: 'Editorial fashion: tall photos, serif titles, calm ivory',
        light: { bg: '#f6f2ec', surface: '#fffdf9', ink: '#1d1b19', muted: '#6f6860', line: 'rgb(29 27 25 / 0.12)', accent: '#1d1b19', accentInk: '#f6f2ec', tint: '#ebe4da', sale: '#a8322b' },
        dark: { ...neutralDark('#efe6d8', '#1a1815', '#24211d'), bg: '#141210', surface: '#1d1a17', ink: '#f1ece4' },
        display: 'serif',
        displayWeight: 500,
        ratio: '3 / 4',
        radius: '2px',
        buttonRadius: '999px',
        hero: 'statement',
        card: 'bare',
        columns: 4,
    },
    stride: {
        id: 'stride',
        name: 'Stride',
        blurb: 'Bold and sporty: big type, square tiles, a bright accent',
        light: { bg: '#f2f2ef', surface: '#ffffff', ink: '#111111', muted: '#5f5f5a', line: 'rgb(17 17 17 / 0.1)', accent: '#ff4f1f', accentInk: '#ffffff', tint: '#e4e4df', sale: '#ff4f1f' },
        dark: neutralDark('#ff6a3d', '#111111', '#222220'),
        display: 'sans',
        displayWeight: 800,
        ratio: '1 / 1',
        radius: '18px',
        buttonRadius: '14px',
        hero: 'banner',
        card: 'raised',
        columns: 4,
    },
    glow: {
        id: 'glow',
        name: 'Glow',
        blurb: 'Soft and glowing: blush tones, rounded cards',
        light: { bg: '#fbf3f1', surface: '#ffffff', ink: '#3a2a2e', muted: '#8a7378', line: 'rgb(58 42 46 / 0.1)', accent: '#c2577a', accentInk: '#ffffff', tint: '#f4e1df', sale: '#c2577a' },
        dark: { ...neutralDark('#f0a3bb', '#2a1a1f', '#2b2124'), bg: '#171214', surface: '#21191c', ink: '#f6e9ec' },
        display: 'serif',
        displayWeight: 400,
        ratio: '4 / 5',
        radius: '24px',
        buttonRadius: '999px',
        hero: 'centered',
        card: 'raised',
        columns: 3,
    },
    lustre: {
        id: 'lustre',
        name: 'Lustre',
        blurb: 'Quiet luxury: gold details, lots of air',
        light: { bg: '#f7f5f0', surface: '#fffefb', ink: '#1b1a17', muted: '#76705f', line: 'rgb(160 122 53 / 0.25)', accent: '#9b7431', accentInk: '#ffffff', tint: '#ece6da', sale: '#9b3a2b' },
        dark: { ...neutralDark('#d4b06a', '#16130d', '#211e18'), bg: '#0f0e0c', surface: '#18160f', line: 'rgb(212 176 106 / 0.22)' },
        display: 'serif',
        displayWeight: 400,
        ratio: '1 / 1',
        radius: '0px',
        buttonRadius: '0px',
        hero: 'centered',
        card: 'bare',
        columns: 3,
    },
    circuit: {
        id: 'circuit',
        name: 'Circuit',
        blurb: 'Crisp and technical: clean grid, blue accent',
        light: { bg: '#f2f4f7', surface: '#ffffff', ink: '#0f172a', muted: '#556074', line: 'rgb(15 23 42 / 0.1)', accent: '#2463eb', accentInk: '#ffffff', tint: '#e3e8ef', sale: '#dc2626' },
        dark: { ...neutralDark('#6b9bff', '#0b1220', '#1c2230'), bg: '#0b0f17', surface: '#141a24', ink: '#e8edf5', muted: '#98a3b6' },
        display: 'sans',
        displayWeight: 700,
        ratio: '1 / 1',
        radius: '14px',
        buttonRadius: '10px',
        hero: 'banner',
        card: 'raised',
        columns: 4,
    },
    pantry: {
        id: 'pantry',
        name: 'Pantry',
        blurb: 'Warm and homemade: cream and terracotta',
        light: { bg: '#fbf6ee', surface: '#fffcf6', ink: '#2f2219', muted: '#7c6a5a', line: 'rgb(47 34 25 / 0.12)', accent: '#c0582b', accentInk: '#ffffff', tint: '#f1e5d3', sale: '#c0582b' },
        dark: { ...neutralDark('#f08a5d', '#1d130d', '#2a221b'), bg: '#16110d', surface: '#211a14', ink: '#f6ecdf' },
        display: 'serif',
        displayWeight: 600,
        ratio: '4 / 5',
        radius: '20px',
        buttonRadius: '999px',
        hero: 'statement',
        card: 'raised',
        columns: 3,
    },
    nest: {
        id: 'nest',
        name: 'Nest',
        blurb: 'Calm and natural: sage green, soft corners',
        light: { bg: '#f3f3ee', surface: '#fbfbf7', ink: '#22261f', muted: '#676d60', line: 'rgb(34 38 31 / 0.12)', accent: '#5d7356', accentInk: '#ffffff', tint: '#e4e6dc', sale: '#a24a35' },
        dark: { ...neutralDark('#a8c29e', '#152012', '#20241d'), bg: '#111310', surface: '#1a1d18', ink: '#eef0e8' },
        display: 'serif',
        displayWeight: 500,
        ratio: '4 / 5',
        radius: '12px',
        buttonRadius: '12px',
        hero: 'statement',
        card: 'bare',
        columns: 3,
    },
    market: {
        id: 'market',
        name: 'Market',
        blurb: 'Clean and simple: works for anything',
        light: { bg: '#f5f5f4', surface: '#ffffff', ink: '#1c1917', muted: '#625d58', line: 'rgb(28 25 23 / 0.1)', accent: '#1f6f5c', accentInk: '#ffffff', tint: '#e7e5e4', sale: '#c2410c' },
        dark: neutralDark('#5cc6a8', '#0c1a16', '#232120'),
        display: 'sans',
        displayWeight: 700,
        ratio: '1 / 1',
        radius: '16px',
        buttonRadius: '12px',
        hero: 'centered',
        card: 'raised',
        columns: 4,
    },
};

export const TEMPLATE_IDS = Object.keys(TEMPLATES) as TemplateId[];

/**
 * Puts a template's look on the page as CSS variables (the stylesheet reads only these).
 */
export function applyTemplate(id: TemplateId, dark: boolean): void {
    const template = TEMPLATES[id] ?? TEMPLATES.market;
    const palette = dark ? template.dark : template.light;
    const root = document.documentElement;
    const vars: Record<string, string> = {
        '--bg': palette.bg,
        '--surface': palette.surface,
        '--ink': palette.ink,
        '--muted': palette.muted,
        '--line': palette.line,
        '--accent': palette.accent,
        '--accent-ink': palette.accentInk,
        '--tint': palette.tint,
        '--sale': palette.sale,
        '--radius': template.radius,
        '--button-radius': template.buttonRadius,
        '--ratio': template.ratio,
        '--display-weight': String(template.displayWeight),
        '--display-font': template.display === 'serif' ? 'var(--font-serif)' : 'var(--font-sans)',
    };

    for (const [name, value] of Object.entries(vars)) {
        root.style.setProperty(name, value);
    }

    root.dataset.template = template.id;
    root.dataset.theme = dark ? 'dark' : 'light';
    root.style.colorScheme = dark ? 'dark' : 'light';
    document.querySelector('meta[name="theme-color"]')?.setAttribute('content', palette.bg);
}
