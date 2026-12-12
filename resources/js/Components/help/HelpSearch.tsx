import { SearchX } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { HelpArticles } from '@/Components/help/HelpArticles';
import { SearchField } from '@/Components/SearchField';
import { EmptyState } from '@/Components/ui/EmptyState';
import { useLocale, useT } from '@/lib/i18n';
import { HELP_SECTIONS } from '@/lib/help';
import { searchHelp } from '@/lib/help/search';

/** The search field over every question; what is under it shows while the field is empty. */
export function HelpSearch({ children }: { children: ReactNode }) {
    const t = useT();
    const locale = useLocale() === 'ka' ? 'ka' : 'en';
    const [query, setQuery] = useState('');
    const matches = searchHelp(HELP_SECTIONS, query, t);

    return (
        <>
            <SearchField value={query} onSearch={setQuery} delayMs={0} placeholder={t('Search for a topic or a problem')} className="mb-6" />
            {query.trim() === '' ? (
                children
            ) : matches.length === 0 ? (
                <EmptyState icon={<SearchX />} title={t('Nothing found')} description={t('Try a shorter word, or write to us below.')} />
            ) : (
                <HelpArticles items={matches.map(({ section, article }) => ({ key: `${section.slug}-${article.id}`, article, section: section.title[locale] }))} />
            )}
        </>
    );
}
