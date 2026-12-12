import type { HelpArticle, HelpSection } from './types';

export interface HelpMatch {
    section: HelpSection;
    article: HelpArticle;
}

/** Drops the ending that changes with the word's form, so "შეკვეთა" finds "შეკვეთის" and "orders" finds "order". */
function stem(word: string): string {
    if (word.length >= 4 && /[აიე]$/.test(word)) {
        return word.slice(0, -1);
    }

    return word.length >= 4 ? word.replace(/s$/, '') : word;
}

/**
 * Questions containing every typed word, in either language. Those with all the words in the question itself come
 * first.
 */
export function searchHelp(sections: HelpSection[], query: string, label: (key: string) => string): HelpMatch[] {
    const words = query.toLowerCase().split(/\s+/).filter(Boolean).map(stem);

    if (words.length === 0) {
        return [];
    }

    const plain = (text: string) => text.replace(/\{([^}]+)\}/g, (_, key: string) => `${key} ${label(key)}`).toLowerCase();
    const inQuestion: HelpMatch[] = [];
    const inAnswer: HelpMatch[] = [];

    for (const section of sections) {
        for (const article of section.articles) {
            const question = plain(`${article.q.en} ${article.q.ka}`);
            const everything = `${question} ${plain([article.a.en, article.a.ka, ...(article.steps?.en ?? []), ...(article.steps?.ka ?? []), section.title.en, section.title.ka].join(' '))}`;

            if (words.every((word) => question.includes(word))) {
                inQuestion.push({ section, article });
            } else if (words.every((word) => everything.includes(word))) {
                inAnswer.push({ section, article });
            }
        }
    }

    return [...inQuestion, ...inAnswer];
}
