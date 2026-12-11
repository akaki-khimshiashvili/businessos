import { Link, router } from '@inertiajs/react';
import { Check, ChevronRight } from 'lucide-react';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { LanguageSwitcher } from '@/Components/Preferences';
import { SETUP_STEPS, type SetupStepKey } from '@/Components/setup/steps';
import { Button, LinkButton } from '@/Components/ui/Button';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

interface Props {
    steps: { key: SetupStepKey; done: boolean }[];
    /** The owner hid the guide (it stays reachable from More). */
    hidden: boolean;
    shopName: string;
}

/** The first steps of a new shop: what is done, what is next, each with the button that does it. */
export default function StartIndex({ steps, hidden, shopName }: Props) {
    const t = useT();
    const done = steps.filter((step) => step.done).length;
    const next = steps.find((step) => !step.done)?.key ?? null;
    const finished = next === null;

    return (
        <Page narrow>
            <PageHeader
                title={t('First steps')}
                subtitle={finished ? t('Your shop is ready to sell. You can come back here any time from More.') : t(':shop: a few steps to start selling. Each takes a few minutes.', { shop: shopName })}
                actions={<LanguageSwitcher className="w-32" />}
            />

            <div className="mb-6 flex flex-col gap-2">
                <div className="flex items-baseline justify-between gap-3 px-1">
                    <span className="text-footnote font-medium text-fg-2">{finished ? t('All done') : t(':done of :total done', { done, total: steps.length })}</span>
                </div>
                <div className="h-2 overflow-hidden rounded-full bg-surface-3" role="progressbar" aria-valuemin={0} aria-valuemax={steps.length} aria-valuenow={done} aria-label={t('First steps')}>
                    <div className="h-full rounded-full bg-accent transition-[width] duration-300 ease-out" style={{ width: `${(done / steps.length) * 100}%` }} />
                </div>
            </div>

            <ol className="flex flex-col gap-3">
                {steps.map((step, index) => {
                    const info = SETUP_STEPS[step.key];
                    const Icon = info.icon;
                    const current = step.key === next;

                    return (
                        <li
                            key={step.key}
                            className={cn('flex gap-4 rounded-xl bg-surface p-4 shadow-card sm:p-5', current && 'ring-2 ring-accent/60', step.done && 'opacity-80')}
                            aria-current={current ? 'step' : undefined}
                        >
                            <span
                                className={cn(
                                    'flex size-10 shrink-0 items-center justify-center rounded-lg',
                                    step.done ? 'bg-success text-white' : current ? 'bg-accent-soft text-accent' : 'glass-well text-fg-3',
                                )}
                            >
                                {step.done ? <Check className="size-5" strokeWidth={2.5} aria-hidden="true" /> : <Icon className="size-5" aria-hidden="true" />}
                            </span>
                            <div className="flex min-w-0 flex-1 flex-col gap-1">
                                <p className="text-caption font-medium text-fg-3">
                                    {t('Step :number', { number: index + 1 })}
                                    {step.done && <span className="text-success"> · {t('Done')}</span>}
                                </p>
                                <h2 className="text-callout font-semibold text-pretty text-fg">{t(info.title)}</h2>
                                {!step.done && <p className="text-footnote text-pretty text-fg-2">{t(info.text)}</p>}
                                {step.done ? (
                                    <Link href={info.href()} className="mt-1 flex w-fit items-center gap-0.5 text-footnote font-medium text-accent hover:underline">
                                        {t('Open')}
                                        <ChevronRight className="size-4" aria-hidden="true" />
                                    </Link>
                                ) : (
                                    <div className="mt-2 flex flex-wrap items-center gap-2">
                                        <LinkButton href={info.href()} size="sm" variant={current ? 'primary' : 'secondary'}>
                                            {t(info.action)}
                                        </LinkButton>
                                        {info.extra && (
                                            <LinkButton href={info.extra.href()} size="sm" variant="ghost">
                                                {t(info.extra.label)}
                                            </LinkButton>
                                        )}
                                    </div>
                                )}
                            </div>
                        </li>
                    );
                })}
            </ol>

            <div className="mt-8 flex flex-col items-start gap-2 border-t border-separator pt-5 sm:flex-row sm:items-center sm:justify-between">
                <p className="text-footnote text-pretty text-fg-3">{t('You can open this guide again any time from More → First steps.')}</p>
                {!hidden && !finished && (
                    <Button variant="ghost" size="sm" onClick={() => router.post(route('start.hide'))}>
                        {t('Hide the guide')}
                    </Button>
                )}
                {finished && (
                    <LinkButton href={route('orders.index')} size="sm">
                        {t('Go to orders')}
                    </LinkButton>
                )}
            </div>
        </Page>
    );
}
