import type { Look } from './themes';

/** The catalog document the website reads (App\Services\Website\StorefrontCatalog). Prices are in tetri. */
export interface Catalog {
    shop: {
        name: string;
        tagline: string | null;
        about: string | null;
        city: string | null;
        type: string;
        deliveryFee: number | null;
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
    categories: { name: string; count: number; nameEn?: string | null }[];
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
}
