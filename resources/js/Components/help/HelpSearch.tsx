import { useHttp, usePage } from '@inertiajs/react';
import { SearchX, Sparkles } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { HelpArticles } from '@/Components/help/HelpArticles';
import { SearchField } from '@/Components/SearchField';
import { Button } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import { useLocale, useT } from '@/lib/i18n';
import { useBusinessType } from '@/lib/shop';
import { helpSectionsFor } from '@/lib/help';
import { searchHelp } from '@/lib/help/search';

/** What the AI answered, and for which search: it is hidden once the search changes. */
type Answer = { query: string; matches: string[] | null };

/** The search field over every question; what is under it shows while the field is empty. */
export function HelpSearch({ aiSearch, children }: { aiSearch: boolean; children: ReactNode }) {
    const t = useT();
    const locale = useLocale() === 'ka' ? 'ka' : 'en';
    const [query, setQuery] = useState('');
    const businessType = useBusinessType();
    const isDoctor = usePage().props.shop?.role === 'doctor';
    const sections = helpSectionsFor(businessType, isDoctor);
    const matches = searchHelp(sections, query, t);
    const asker = useHttp<Record<string, never>, { matches: string[] | null }>({});
    const [answer, setAnswer] = useState<Answer | null>(null);
    const asked = query.trim();
    const current = answer?.query === asked ? answer : null;
    const suggested = sections.flatMap((section) => section.articles.map((article) => ({ key: `${section.slug}/${article.id}`, article, section: section.title[locale] })))
        .filter((item) => current?.matches?.includes(item.key))
        .sort((a, b) => current!.matches!.indexOf(a.key) - current!.matches!.indexOf(b.key));

    // Only on a press, never while typing: every new search costs a little.
    const ask = async () => {
        asker.transform(() => ({ q: asked }));

        try {
            const result = await asker.post(route('help.search'));
            setAnswer({ query: asked, matches: result.matches });
        } catch {
            setAnswer({ query: asked, matches: null });
        }
    };

    return (
        <>
            <SearchField value={query} onSearch={setQuery} delayMs={1000} placeholder={t('Search for a topic or a problem')} className="mb-6" />
            {aiSearch && asked.length >= 3 && (
                <div className="mb-6 flex flex-col gap-3">
                    {current === null ? (
                        <Button variant="secondary" size="sm" className="self-start" onClick={ask} loading={asker.processing} icon={<Sparkles className="size-4 text-accent" />}>
                            {t('Ask AI to find it')}
                        </Button>
                    ) : suggested.length > 0 ? (
                        <>
                            <h2 className="flex items-center gap-1.5 px-1 text-footnote font-semibold text-fg-2">
                                <Sparkles className="size-4 text-accent" aria-hidden="true" />
                                {t('AI suggestions')}
                            </h2>
                            <HelpArticles items={suggested.map((item) => ({ ...item, key: `ai-${item.key}` }))} />
                        </>
                    ) : (
                        <p role="status" className="px-1 text-footnote text-fg-3">
                            {current.matches === null ? t('The AI search is not available right now.') : t('The AI did not find a matching question. Write to us below.')}
                        </p>
                    )}
                </div>
            )}
            {asked === '' ? (
                children
            ) : matches.length === 0 ? (
                suggested.length === 0 && <EmptyState icon={<SearchX />} title={t('Nothing found')} description={t('Try a shorter word, or write to us below.')} />
            ) : (
                <HelpArticles items={matches.map(({ section, article }) => ({ key: `${section.slug}-${article.id}`, article, section: section.title[locale] }))} />
            )}
        </>
    );
}
