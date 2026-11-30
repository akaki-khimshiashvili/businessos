/** The catalog document the website reads (App\Services\Website\StorefrontCatalog). Prices are in tetri. */
export interface Catalog {
    shop: {
        name: string;
        tagline: string | null;
        about: string | null;
        city: string | null;
        type: string;
        deliveryFee: number | null;
        paymentMethods: string[];
        acceptsReturns: boolean;
        returnPolicy: string | null;
        /** What the two options are called: ["ზომა", "ფერი"]. */
        options: [string, string];
        showSoldOut: boolean;
    };
    template: TemplateId;
    contacts: {
        instagram: Contact | null;
        messenger: Contact | null;
        whatsapp: (Contact & { phone: string }) | null;
    };
    categories: { name: string; count: number }[];
    products: Product[];
    updatedAt: string;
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
    category: string | null;
    price: number;
    regularPrice: number | null;
    sale: string | null;
    image: string | null;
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
}

/** Unsaved changes the Website page sends into the preview. */
export interface PreviewPatch {
    template?: TemplateId;
    tagline?: string;
    about?: string;
    showSoldOut?: boolean;
    contacts?: Partial<Record<Channel, boolean>>;
}
