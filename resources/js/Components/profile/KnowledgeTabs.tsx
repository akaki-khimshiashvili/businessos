import { Link } from '@inertiajs/react';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import { useIsResponder } from '@/lib/shop';

/** The two sides of the AI's knowledge: what it was told, and what customers asked that it did not know. */
export function KnowledgeTabs({ current, count }: { current: 'knowledge' | 'questions'; count: number }) {
    const t = useT();
    const isResponder = useIsResponder();
    const tabs = [
        { key: 'knowledge', href: route('knowledge.index'), label: isResponder ? t('What the AI knows') : t('AI knowledge') },
        { key: 'questions', href: route('knowledge.questions.index'), label: t('What it could not answer') },
    ];

    return (
        <nav className="mb-6 flex w-full gap-1 rounded-xl bg-surface p-1 shadow-card sm:w-fit">
            {tabs.map((tab) => (
                <Link
                    key={tab.key}
                    href={tab.href}
                    aria-current={tab.key === current ? 'page' : undefined}
                    className={cn(
                        'pressable flex min-h-10 flex-1 items-center justify-center gap-2 rounded-lg px-3 py-2 text-center text-footnote font-semibold transition-colors duration-150 sm:flex-none sm:px-4',
                        tab.key === current ? 'bg-surface-2 text-fg' : 'text-fg-2 hover:text-fg',
                    )}
                >
                    {tab.label}
                    {tab.key === 'questions' && count > 0 && <span className="min-w-6 rounded-full bg-warning-soft px-1.5 py-0.5 text-caption text-warning tabular-nums">{count > 99 ? '99+' : count}</span>}
                </Link>
            ))}
        </nav>
    );
}
