import { Link } from '@inertiajs/react';
import { ChevronRight, ListChecks } from 'lucide-react';
import { useT } from '@/lib/i18n';
import { SETUP_STEPS, type SetupStepKey } from './steps';

export interface SetupProgress {
    done: number;
    total: number;
    /** The first step still to do. */
    next: SetupStepKey | null;
}

/** "Finish setting up your shop": how far the first steps are, and the next one, until all are done or hidden. */
export function SetupCard({ setup }: { setup: SetupProgress }) {
    const t = useT();
    const next = setup.next ? SETUP_STEPS[setup.next] : null;

    return (
        <Link
            href={route('start')}
            className="pressable mb-6 flex items-center gap-4 rounded-xl bg-surface p-4 shadow-card hover:bg-surface-2 sm:p-5"
        >
            <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent">
                <ListChecks className="size-5" aria-hidden="true" />
            </span>
            <span className="flex min-w-0 flex-1 flex-col gap-1.5">
                <span className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5">
                    <span className="text-callout font-semibold text-fg">{t('Finish setting up your shop')}</span>
                    <span className="text-footnote text-fg-3 tabular-nums">{t(':done of :total done', { done: setup.done, total: setup.total })}</span>
                </span>
                <span className="h-1.5 overflow-hidden rounded-full bg-surface-3" aria-hidden="true">
                    <span className="block h-full rounded-full bg-accent transition-[width] duration-300 ease-out" style={{ width: `${(setup.done / setup.total) * 100}%` }} />
                </span>
                {next && <span className="text-footnote text-pretty text-fg-2">{t('Next: :step', { step: t(next.title) })}</span>}
            </span>
            <ChevronRight className="size-5 shrink-0 text-fg-3" aria-hidden="true" />
        </Link>
    );
}
