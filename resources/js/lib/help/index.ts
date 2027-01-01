import clinic from './sections/clinic';
import responder from './sections/responder';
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
import { applyTerms } from '@/lib/terms';
import type { BusinessType } from '@/types/global';
import type { HelpArticle, HelpSection, Text } from './types';

/** Every help section, in the order they are listed. Their slugs are also in AppPagesController::HELP_SECTIONS. */
export const HELP_SECTIONS: HelpSection[] = [clinic, responder, gettingStarted, accounts, chats, orders, products, customers, website, marketing, money, plan, teamAccount];

/** The words of a text in everyday terms; {Button names} stay as they are, they are keys of the app's translations. */
function everyday(text: string): string {
    return text
        .split(/(\{[^}]+\})/g)
        .map((part) => (part.startsWith('{') ? part : applyTerms(part)))
        .join('');
}

function everydayText(text: Text): Text {
    return { en: everyday(text.en), ka: everyday(text.ka) };
}

/** The clinic's help for an appointments business: doctor, patient and clinic become specialist, client and business. */
function everydayArticle(article: HelpArticle): HelpArticle {
    return {
        ...article,
        q: everydayText(article.q),
        a: everydayText(article.a),
        steps: article.steps === undefined ? undefined : { en: article.steps.en.map(everyday), ka: article.steps.ka.map(everyday) },
    };
}

/** A clinic or an appointments business reads about what it has; a doctor only about the calendar; an AI responder only about its own section; a shop never about clinics or responders. */
export function helpSectionsFor(businessType: BusinessType, isDoctor: boolean): HelpSection[] {
    if (businessType === 'shop') {
        return HELP_SECTIONS.filter((section) => section.slug !== 'clinic' && section.slug !== 'responder');
    }

    const slugs =
        businessType === 'responder'
            ? ['responder']
            : isDoctor
              ? ['clinic']
              : ['clinic', 'accounts', 'chats', 'plan', 'team-account'];
    const isEveryday = (businessType as string) === 'appointments';

    return HELP_SECTIONS.filter((section) => slugs.includes(section.slug)).map((section) => {
        const articles = section.articles.filter((article) => !article.shopOnly && !(isEveryday && article.clinicOnly) && (!isDoctor || article.forDoctors));

        return section.slug === 'clinic' && isEveryday
            ? { ...section, title: everydayText(section.title), summary: everydayText(section.summary), articles: articles.map(everydayArticle) }
            : { ...section, articles };
    });
}
