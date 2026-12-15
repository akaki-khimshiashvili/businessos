import { usePage } from '@inertiajs/react';
import { HelpArticles } from '@/Components/help/HelpArticles';
import { HelpSearch } from '@/Components/help/HelpSearch';
import { StillStuck } from '@/Components/help/StillStuck';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { useLocale, useT } from '@/lib/i18n';
import { helpSectionsFor } from '@/lib/help';
import { useBusinessType } from '@/lib/shop';

export default function HelpSectionPage({ slug, aiSearch }: { slug: string; aiSearch: boolean }) {
    const t = useT();
    const locale = useLocale() === 'ka' ? 'ka' : 'en';
    const isDoctor = usePage().props.shop?.role === 'doctor';
    const section = helpSectionsFor(useBusinessType(), isDoctor).find((item) => item.slug === slug);

    if (!section) {
        return null;
    }

    return (
        <Page narrow>
            <PageHeader title={section.title[locale]} subtitle={section.summary[locale]} back={{ href: route('help.index'), label: t('Help center') }} />
            {/* Keyed so that moving between sections starts with an empty search and closed questions. */}
            <HelpSearch key={slug} aiSearch={aiSearch}>
                <HelpArticles items={section.articles.map((article) => ({ key: `${slug}-${article.id}`, article }))} />
            </HelpSearch>
            {!isDoctor && <StillStuck />}
        </Page>
    );
}
