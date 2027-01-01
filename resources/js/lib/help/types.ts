/**
 * Help center content. It lives here (not in lang/ka.json) so these long texts load only with the Help pages.
 *
 * Text in {curly braces} is the name of a button, tab or page in the app: it is shown through the app's own
 * translations, so it always matches what is on the screen. Each one must be a key of lang/ka.json (tested).
 */
export interface Text {
    en: string;
    ka: string;
}

/** Who can open the page a help link leads to (keys of the shared `can` prop). */
export type HelpAbility = 'orders' | 'chats' | 'customers' | 'viewFinancials' | 'manageShop' | 'manageTeam';

export interface HelpArticle {
    /** Unique within its section; used in the page address (#id). */
    id: string;
    q: Text;
    a: Text;
    steps?: { en: string[]; ka: string[] };
    /** A button that goes to the place the answer is about. */
    link?: { route: string; label: string; can?: HelpAbility };
    /** About the online shop's plans or screens: not shown to clinics. */
    shopOnly?: boolean;
    /** About something only a clinic has, not every appointments business. */
    clinicOnly?: boolean;
    /** Also shown to a clinic's doctor. */
    forDoctors?: boolean;
}

export interface HelpSection {
    slug: string;
    title: Text;
    summary: Text;
    articles: HelpArticle[];
}
