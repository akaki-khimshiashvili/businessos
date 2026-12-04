import { createContext, useContext } from 'react';
import { font } from './fonts';
import templates from './templates.json';
import type { TemplateId } from './types';

/**
 * The website templates: one made for each kind of shop (App\Enums\WebsiteTemplate::forShopType), any of them can be
 * picked. A template is a palette for light and dark, a type pairing and a few layout choices; the page structure is
 * shared, so every template sorts, filters and orders the same way.
 *
 * The values live in templates.json, which the server reads too: it writes the chosen template's colors into the
 * page's <head>, so the first paint already has them (no flash of another template's colors while scripts load).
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
    /** The face of titles: a font of fonts.json (the templates use serif = Noto Serif Georgian, sans = Inter). */
    display: TitleFont;
    displayWeight: number;
    /** Titles as written, or in capitals (Georgian in Mtavruli). */
    displayCase?: 'normal' | 'upper';
    displayTracking?: 'tight' | 'normal' | 'wide';
    /** The face of all other text (a font of fonts.json). */
    bodyFont?: TitleFont;
    textSize?: 'small' | 'normal' | 'large';
    /** Photo shape and corner radius of product cards and buttons. */
    ratio: '3 / 4' | '4 / 5' | '1 / 1';
    radius: string;
    buttonRadius: string;
    /**
     * The top of the home page. Typographic: a big statement title, a solid accent banner, a quiet centred title.
     * Staged with the shop's own photos (each falls back to a typographic one while the shop has too few photos):
     * editorial (title beside tall overlapping photos), kinetic (huge title over a strip of photos), spotlight (one
     * framed photo between two smaller ones), mosaic (a title card among photo tiles), showcase (a featured item the
     * buyer can switch, with the shop's facts beside it).
     */
    hero: HeroStyle;
    /** Shop by category: photo tiles, or a large typeset index (a photo follows the mouse over it). */
    categories: 'tiles' | 'index';
    /** Product cards: text under the photo, or on a raised card. */
    card: 'bare' | 'raised';
    /** Desktop columns of the product grid. */
    columns: 3 | 4;
    /** The owner's menu and main-button choices (not in templates.json: every template starts from NAV_DEFAULTS). */
    nav?: NavStyle;
    menu?: MenuSide;
    ctaLabel?: string | null;
    ctaStyle?: CtaStyle;
    ctaTarget?: CtaTarget;
    ctaSecond?: 'sale' | 'none';
}

/** The bar: products in a panel from the top, or the name centred with a menu button. */
export type NavStyle = 'mega' | 'centered';
/** Where the menu slides in from: on phones, and on every screen with the centred bar. */
export type MenuSide = 'left' | 'right' | 'top';
export type CtaStyle = 'solid' | 'outline' | 'underline';
/** Where the main button leads: all products, the newest first, or the items on sale. */
export type CtaTarget = 'shop' | 'new' | 'sale';

export const NAV_DEFAULTS = {
    nav: 'mega',
    menu: 'left',
    ctaLabel: null,
    ctaStyle: 'solid',
    ctaTarget: 'shop',
    ctaSecond: 'sale',
} as const satisfies Pick<Template, 'nav' | 'menu' | 'ctaLabel' | 'ctaStyle' | 'ctaTarget' | 'ctaSecond'>;

export type HeroStyle = 'statement' | 'banner' | 'centered' | 'editorial' | 'kinetic' | 'spotlight' | 'mosaic' | 'showcase';

/** A font of fonts.json, by id. */
export type TitleFont = string;

export const TEMPLATES = templates as Record<TemplateId, Template>;

export const TEMPLATE_IDS = Object.keys(TEMPLATES) as TemplateId[];

/**
 * The owner's own touches on top of the template (Website page → Style). Every field left out (or null) keeps the
 * template's choice, so switching templates still changes everything the owner did not set. Mirrors ShopWebsite::look.
 */
export interface Look {
    /** "#rrggbb": buttons, links and highlights. */
    accent?: string | null;
    titleFont?: TitleFont | null;
    titleWeight?: 400 | 500 | 600 | 700 | 800 | null;
    titleCase?: 'normal' | 'upper' | null;
    titleSpacing?: 'tight' | 'normal' | 'wide' | null;
    bodyFont?: TitleFont | null;
    textSize?: 'small' | 'normal' | 'large' | null;
    corners?: 'sharp' | 'soft' | 'round' | null;
    photo?: Template['ratio'] | null;
    cards?: Template['card'] | null;
    hero?: Template['hero'] | null;
    columns?: 3 | 4 | null;
    /** Follow the buyer's system, or always light / dark. */
    theme?: 'auto' | 'light' | 'dark' | null;
    nav?: NavStyle | null;
    menu?: MenuSide | null;
    /** The main button's own words (at most 24 characters); none: "Shop now". */
    ctaLabel?: string | null;
    ctaStyle?: CtaStyle | null;
    ctaTarget?: CtaTarget | null;
    ctaSecond?: 'sale' | 'none' | null;
}

export const CORNERS: Record<NonNullable<Look['corners']>, { radius: string; buttonRadius: string }> = {
    sharp: { radius: '0px', buttonRadius: '0px' },
    soft: { radius: '12px', buttonRadius: '12px' },
    round: { radius: '22px', buttonRadius: '999px' },
};

/** The template with the owner's touches applied: what the page is actually drawn with. Mirrors StorefrontBundle::resolve. */
export function resolveTemplate(id: TemplateId, look: Look | null | undefined): Template {
    const base = TEMPLATES[id] ?? TEMPLATES.market;

    if (!look) {
        return { ...base, ...NAV_DEFAULTS };
    }

    const corners = look.corners ? CORNERS[look.corners] : null;

    return {
        ...base,
        display: look.titleFont ?? base.display,
        displayWeight: look.titleWeight ?? base.displayWeight,
        displayCase: look.titleCase ?? base.displayCase,
        displayTracking: look.titleSpacing ?? base.displayTracking,
        bodyFont: look.bodyFont ?? base.bodyFont,
        textSize: look.textSize ?? base.textSize,
        ratio: look.photo ?? base.ratio,
        radius: corners?.radius ?? base.radius,
        buttonRadius: corners?.buttonRadius ?? base.buttonRadius,
        card: look.cards ?? base.card,
        hero: look.hero ?? base.hero,
        columns: look.columns ?? base.columns,
        nav: look.nav ?? NAV_DEFAULTS.nav,
        menu: look.menu ?? NAV_DEFAULTS.menu,
        ctaLabel: look.ctaLabel?.trim() || null,
        ctaStyle: look.ctaStyle ?? NAV_DEFAULTS.ctaStyle,
        ctaTarget: look.ctaTarget ?? NAV_DEFAULTS.ctaTarget,
        ctaSecond: look.ctaSecond ?? NAV_DEFAULTS.ctaSecond,
        light: look.accent ? { ...base.light, ...accentColors(look.accent, false) } : base.light,
        dark: look.accent ? { ...base.dark, ...accentColors(look.accent, true) } : base.dark,
    };
}

/**
 * An accent the owner picked, made to work on both backgrounds: on dark pages a deep color is lifted toward white so
 * it still stands out, and the text on it is dark or light, whichever reads better. Mirrors StorefrontBundle::accentColors.
 */
export function accentColors(hex: string, dark: boolean): { accent: string; accentInk: string } {
    const rgb = parseHex(hex);

    if (!rgb) {
        return { accent: hex, accentInk: '#ffffff' };
    }

    const shown = dark && luminance(rgb) < 0.3 ? mix(rgb, [255, 255, 255], 0.38) : rgb;

    return { accent: toHex(shown), accentInk: luminance(shown) > 0.45 ? '#141414' : '#ffffff' };
}

function parseHex(hex: string): [number, number, number] | null {
    const match = /^#?([0-9a-f]{6})$/i.exec(hex.trim());

    if (!match) {
        return null;
    }

    const value = Number.parseInt(match[1], 16);

    return [(value >> 16) & 255, (value >> 8) & 255, value & 255];
}

function toHex(rgb: [number, number, number]): string {
    return `#${rgb.map((channel) => Math.round(channel).toString(16).padStart(2, '0')).join('')}`;
}

function mix(a: [number, number, number], b: [number, number, number], amount: number): [number, number, number] {
    return [a[0] + (b[0] - a[0]) * amount, a[1] + (b[1] - a[1]) * amount, a[2] + (b[2] - a[2]) * amount];
}

/** Relative luminance (WCAG), 0 black … 1 white. */
function luminance(rgb: [number, number, number]): number {
    const [r, g, b] = rgb.map((channel) => {
        const value = channel / 255;

        return value <= 0.03928 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/** Whether the page is dark: the owner's choice, or else the buyer's system. */
export function isDark(look: Look | null | undefined, systemDark: boolean): boolean {
    return look?.theme === 'dark' ? true : look?.theme === 'light' ? false : systemDark;
}

/** The template the page is drawn with (resolved, with the owner's touches), for any component that needs its shapes. */
export const TemplateContext = createContext<Template>(TEMPLATES.market);

export function useTemplate(): Template {
    return useContext(TemplateContext);
}

const TRACKING = { tight: '-0.035em', normal: '-0.02em', wide: '0.04em' };
const TEXT_SCALE = { small: '0.9375', normal: '1', large: '1.0625' };

/** The CSS variables of a template (the stylesheet reads only these). Mirrors StorefrontBundle::templateStyle. */
export function templateVariables(template: Template, dark: boolean): Record<string, string> {
    const palette = dark ? template.dark : template.light;

    return {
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
        '--display-font': font(template.display).stack,
        // The condensed face is Noto Sans Georgian, narrowed (its width axis goes down to 62.5%).
        '--display-stretch': font(template.display).stretch,
        '--display-transform': template.displayCase === 'upper' ? 'uppercase' : 'none',
        '--display-tracking': TRACKING[template.displayTracking ?? 'normal'],
        '--body-font': font(template.bodyFont).stack,
        '--text-scale': TEXT_SCALE[template.textSize ?? 'normal'],
    };
}

/**
 * Puts a template's look on the page. On a published site the server already wrote the same values into <head>; this
 * matters when the owner's preview changes the look, or the buyer's system switches between light and dark.
 */
export function applyTemplate(template: Template, dark: boolean): void {
    const root = document.documentElement;

    for (const [name, value] of Object.entries(templateVariables(template, dark))) {
        root.style.setProperty(name, value);
    }

    root.dataset.template = template.id;
    root.dataset.theme = dark ? 'dark' : 'light';
    root.style.colorScheme = dark ? 'dark' : 'light';
    document.querySelectorAll('meta[name="theme-color"]').forEach((meta) => meta.setAttribute('content', (dark ? template.dark : template.light).bg));
}
