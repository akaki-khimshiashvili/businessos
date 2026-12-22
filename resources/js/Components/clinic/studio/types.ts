import type { ClinicDesign } from '@/Components/clinic/DesignPicker';

/** Every choice is null while the design's own value is used. */
export type ClinicLook = {
    accent: string | null;
    secondary: string | null;
    background: string | null;
    text: string | null;
    band: string | null;
    headingFont: string | null;
    bodyFont: string | null;
    corners: string | null;
    theme: string | null;
    textSize: string | null;
}

export type ClinicWords = {
    headline: string;
    tagline: string;
    about: string;
    ctaLabel: string;
}

export type ClinicSections = {
    doctors: boolean;
    services: boolean;
    search: boolean;
    hours: boolean;
}

/** What the editor changes, and what is saved or kept as a draft. */
export type StudioValues = {
    template: string;
    look: ClinicLook;
    words: ClinicWords;
    sections: ClinicSections;
}

export interface StudioDesign extends ClinicDesign {
    defaults: ClinicLook;
}

export interface StudioFont {
    id: string;
    label: string;
    stack: string;
    sample: string;
    /** A web font (loaded from Google Fonts) rather than a system one. */
    web: boolean;
}

export interface StudioProps {
    website: {
        exists: boolean;
        status: 'draft' | 'publishing' | 'live' | 'failed' | 'offline' | null;
        url: string | null;
        subdomain: string | null;
        publishedTemplate: string | null;
        isPublic: boolean;
        draftSavedAt: string | null;
        error?: string | null;
    };
    values: StudioValues;
    saved: StudioValues;
    designs: StudioDesign[];
    options: {
        fonts: StudioFont[];
        /** One stylesheet with every web font on offer (the cards show each font as itself). */
        fontsHref: string | null;
        corners: { id: string; label: string }[];
        themes: { id: string; label: string }[];
        textSizes: { id: string; label: string }[];
        accents: string[];
    };
    limits: { headline: number; tagline: number; about: number; ctaLabel: number };
    canManage: boolean;
    previewUrl: string;
    /** The business's name; for an appointments business also the line its kind gives the hero until the owner writes one. */
    clinic: { name: string; defaultTagline?: string | null };
    /** Where a first deploy is addressed; only present before the website exists. */
    host?: { key: 'netlify' | 'local'; pattern: string };
    suggestion?: string | null;
}

/** The route that saves the editor (one place to adjust). */
export const STUDIO_UPDATE_ROUTE = 'clinic-website.studio.save';
