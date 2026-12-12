import type { Look } from './themes';

/** The catalog document the website reads (App\Services\Website\StorefrontCatalog). Prices are in tetri. */
export interface Catalog {
    shop: {
        /** ISO 4217 code of the prices (GEL, USD, EUR); missing on sites published before currencies existed. */
        currency?: string;
        /** False for shops outside Georgia: the site opens in English. Missing on older sites (Georgian). */
        isGeorgian?: boolean;
        name: string;
        tagline: string | null;
        about: string | null;
        city: string | null;
        type: string;
        deliveryFee: number | null;
        /** Prices by city or district in tetri ("Tbilisi" 500); missing on sites published before zones existed. */
        deliveryZones?: { name: string; fee: number }[];
        /** Time windows buyers pick from ("10:00–13:00"); none: no chosen delivery time. */
        deliverySlots?: string[];
        /** Orders before this time ("14:00") can come the same day; null: from tomorrow. */
        sameDayUntil?: string | null;
        /** The shop's logo (none: its name is written). */
        logo?: ShopLogo | null;
        /** The owner's answers to what buyers often ask, as one text (sites published before faqItems existed). */
        faq?: string | null;
        /** The same, one question at a time (an empty question: an answer written on its own). */
        faqItems?: { question: string; answer: string }[];
        /** How buyers may pay, as the owner set it in Settings: cod | bank_transfer | prepaid_link | cash. */
        paymentMethods: string[];
        /** The platform's name for each of them, per language (missing on sites published before it existed). */
        paymentLabels?: Record<string, { ka: string; en: string }>;
        acceptsReturns: boolean;
        returnPolicy: string | null;
        /** What the two options are called: ["ზომა", "ფერი"]. */
        options: [string, string];
        showSoldOut: boolean;
    };
    template: TemplateId;
    /** The owner's touches on top of the template (null: the template as it is). */
    look?: Look | null;
    contacts: {
        instagram: Contact | null;
        messenger: Contact | null;
        whatsapp: (Contact & { phone: string }) | null;
    };
    /** nameEn: the category's English name, for the English version (null: the name as it is). */
    categories: { name: string; count: number; nameEn?: string | null; /** The photo the owner chose for it (none: its best-selling item's). */ image?: string | null; srcset?: string | null }[];
    products: Product[];
    /** The photos the owner chose for the top of the home page (none or missing: product photos are used). */
    heroPhotos?: HeroPhoto[] | null;
    updatedAt: string;
}

/** A photo the owner chose (and framed) for the hero, linked to one of the products or to none. */
export interface HeroPhoto {
    id: string;
    image: string;
    srcset: string | null;
    product: number | null;
}

export interface Contact {
    name: string;
    url: string;
}

export type Channel = 'instagram' | 'messenger' | 'whatsapp';

export interface Product {
    id: number;
    slug: string;
    name: string;
    /** The English name and category, for the English version (null or missing: as they are). */
    nameEn?: string | null;
    categoryEn?: string | null;
    /** On the English version: the name it has in the shop's own language, so search still finds it by that. */
    otherName?: string;
    category: string | null;
    price: number;
    regularPrice: number | null;
    sale: string | null;
    /** The large photo (product page, link previews), and the sizes cards pick from ("…&w=400 400w, …"). */
    image: string | null;
    srcset: string | null;
    /** More photos after the main one (missing on catalogs from before they existed). */
    gallery?: { image: string; srcset: string | null }[];
    /** What the owner tells buyers about it (material, fit, care); null when there is none. */
    description?: string | null;
    sizes: string[];
    colors: string[];
    variants: { size: string | null; color: string | null; available: boolean }[];
    available: boolean;
    fewLeft: boolean;
    addedAt: string;
    /** Bestseller place (1 = sold the most lately); null when not sold lately. */
    rank: number | null;
}

export type TemplateId = 'atelier' | 'stride' | 'glow' | 'lustre' | 'circuit' | 'pantry' | 'nest' | 'market';

export interface StoreConfig {
    /** A published site's own copies of its photos: the app's address (path and version) => the file's name. */
    photos?: Record<string, string>;
    /** Where the live catalog is read from. */
    api: string;
    /** The path the site lives under: "/" on its own domain, "/s/{name}/" here. */
    base: string;
    /** Inside the owner's Website page: no live loading, changes arrive as messages. */
    preview: boolean;
    closed: boolean;
    /** Each website font's stylesheet (font id => address), for switching fonts on the page. */
    fonts?: Record<string, string>;
}

/** Unsaved changes the Website page sends into the preview. */
export interface PreviewPatch {
    template?: TemplateId;
    tagline?: string;
    about?: string;
    showSoldOut?: boolean;
    contacts?: Partial<Record<Channel, boolean>>;
    look?: Look;
    heroPhotos?: HeroPhoto[];
    logo?: ShopLogo | null;
}

/** "tone": it would vanish on a page of that tone without a backing. */
export interface ShopLogo {
    image: string;
    tone: 'dark' | 'light' | null;
}
