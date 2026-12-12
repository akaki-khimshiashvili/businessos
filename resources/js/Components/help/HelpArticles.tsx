import { Link, usePage } from '@inertiajs/react';
import { ChevronDown, ChevronRight } from 'lucide-react';
import { Fragment, useEffect, useRef } from 'react';
import { useLocale, useT } from '@/lib/i18n';
import type { HelpArticle } from '@/lib/help/types';

/** Help text with every {button name} shown in bold, in the words the app itself uses. */
function HelpText({ text }: { text: string }) {
    const t = useT();

    return text.split(/\{([^}]+)\}/g).map((part, index) =>
        index % 2 === 1 ? (
            <strong key={index} className="font-semibold text-fg">
                {t(part)}
            </strong>
        ) : (
            <Fragment key={index}>{part}</Fragment>
        ),
    );
}

export interface HelpListItem {
    key: string;
    article: HelpArticle;
    /** Named above the question in search results, where questions from different sections mix. */
    section?: string;
}

/** Questions that open to their answer. The one named in the page address (#id) starts open. */
export function HelpArticles({ items }: { items: HelpListItem[] }) {
    return (
        <div className="overflow-hidden rounded-xl bg-surface shadow-card [&>*+*]:border-t [&>*+*]:border-separator">
            {items.map(({ key, ...item }) => (
                // AI suggestions repeat questions listed below them: only the listed one carries the #id.
                <Question key={key} {...item} anchor={!key.startsWith('ai-')} />
            ))}
        </div>
    );
}

function Question({ article, section, anchor }: Omit<HelpListItem, 'key'> & { anchor: boolean }) {
    const t = useT();
    const locale = useLocale() === 'ka' ? 'ka' : 'en';
    const { can } = usePage().props;
    const details = useRef<HTMLDetailsElement>(null);
    const steps = article.steps?.[locale];
    const link = article.link && (!article.link.can || can[article.link.can]) ? article.link : null;

    useEffect(() => {
        if (anchor && window.location.hash === `#${article.id}` && details.current) {
            details.current.open = true;
            details.current.scrollIntoView({ block: 'center' });
        }
    }, [anchor, article.id]);

    return (
        <details ref={details} id={anchor ? article.id : undefined} className="group">
            <summary className="flex min-h-14 cursor-pointer list-none items-center gap-3 px-5 py-3.5 transition-colors duration-100 hover:bg-surface-2/60 active:bg-surface-2 [&::-webkit-details-marker]:hidden">
                <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                    {section && <span className="text-caption font-semibold text-fg-3">{section}</span>}
                    <span className="text-callout font-semibold text-pretty text-fg">
                        <HelpText text={article.q[locale]} />
                    </span>
                </span>
                <ChevronDown className="size-5 shrink-0 text-fg-3 transition-transform duration-200 group-open:rotate-180 motion-reduce:transition-none" aria-hidden="true" />
            </summary>
            <div className="flex max-w-2xl flex-col gap-3 px-5 pb-5 text-callout text-pretty text-fg-2">
                <p>
                    <HelpText text={article.a[locale]} />
                </p>
                {steps && (
                    <ol className="flex flex-col gap-2.5">
                        {steps.map((step, index) => (
                            <li key={index} className="flex gap-3">
                                <span className="flex size-6 shrink-0 items-center justify-center rounded-full bg-accent-soft text-caption font-semibold text-accent tabular-nums" aria-hidden="true">
                                    {index + 1}
                                </span>
                                <span className="min-w-0 pt-0.5">
                                    <HelpText text={step} />
                                </span>
                            </li>
                        ))}
                    </ol>
                )}
                {link && (
                    <Link href={route(link.route)} prefetch className="pressable inline-flex h-10 items-center gap-1 self-start rounded-lg bg-accent-soft px-4 text-footnote font-semibold text-accent">
                        {t(link.label)}
                        <ChevronRight className="size-4" aria-hidden="true" />
                    </Link>
                )}
            </div>
        </details>
    );
}
