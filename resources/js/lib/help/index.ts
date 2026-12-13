import clinic from './sections/clinic';
import gettingStarted from './sections/getting-started';
import accounts from './sections/accounts';
import chats from './sections/chats';
import orders from './sections/orders';
import products from './sections/products';
import customers from './sections/customers';
import website from './sections/website';
import marketing from './sections/marketing';
import money from './sections/money';
import plan from './sections/plan';
import teamAccount from './sections/team-account';
import type { HelpSection } from './types';

/** Every help section, in the order they are listed. Their slugs are also in AppPagesController::HELP_SECTIONS. */
export const HELP_SECTIONS: HelpSection[] = [clinic, gettingStarted, accounts, chats, orders, products, customers, website, marketing, money, plan, teamAccount];

/** A clinic reads about what it has; a clinic's doctor only about the calendar; a shop never about clinics. */
export function helpSectionsFor(isClinic: boolean, isDoctor: boolean): HelpSection[] {
    if (!isClinic) {
        return HELP_SECTIONS.filter((section) => section.slug !== 'clinic');
    }

    const slugs = isDoctor ? ['clinic'] : ['clinic', 'accounts', 'chats', 'plan', 'team-account'];

    return HELP_SECTIONS.filter((section) => slugs.includes(section.slug)).map((section) => ({
        ...section,
        articles: section.articles.filter((article) => (!article.shopOnly) && (!isDoctor || article.forDoctors)),
    }));
}
