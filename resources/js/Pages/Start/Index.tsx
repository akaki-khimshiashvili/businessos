import { router } from '@inertiajs/react';
import { ArrowRight, Bot, Check, ChevronDown, CircleHelp, LifeBuoy } from 'lucide-react';
import { useId, useState } from 'react';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { LanguageSwitcher } from '@/Components/Preferences';
import { setupStep, type SetupStepInfo, type SetupStepKey } from '@/Components/setup/steps';
import { Button, LinkButton } from '@/Components/ui/Button';
import { Group, Row } from '@/Components/ui/Group';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import { useBusinessType } from '@/lib/shop';
import type { BusinessType } from '@/types/global';

interface Props {
    steps: { key: SetupStepKey; done: boolean }[];
    /** The owner hid the guide (it stays reachable from More). */
    hidden: boolean;
    shopName: string;
}

interface Step {
    key: SetupStepKey;
    number: number;
    done: boolean;
    info: SetupStepInfo;
}

const SUBTITLES: Record<BusinessType, string> = {
    shop: ':shop: a few steps to start selling. Each takes a few minutes.',
    clinic: ':shop: a few steps to start taking bookings. Each takes a few minutes.',
    appointments: ':shop: a few steps to start taking bookings. Each takes a few minutes.',
    responder: ':shop: a few steps and the AI answers your customers. Each takes a few minutes.',
};

/** The first steps of a new business: what is done, what is next and exactly how to do it, one step open at a time. */
export default function StartIndex({ steps, hidden, shopName }: Props) {
    const t = useT();
    const type = useBusinessType();
    const all: Step[] = steps.map((step, index) => ({ ...step, number: index + 1, info: setupStep(step.key, type) }));
    const done = all.filter((step) => step.done).length;
    const next = all.find((step) => !step.done)?.key ?? null;
    const finished = next === null;
    const [open, setOpen] = useState<SetupStepKey | null>(next);

    const groups = [
        { title: t('To get started'), steps: all.filter((step) => !step.info.later) },
        { title: t('When you are ready'), steps: all.filter((step) => step.info.later) },
    ].filter((group) => group.steps.length > 0);

    return (
        <Page>
            <PageHeader
                title={t('First steps')}
                subtitle={finished ? t('Everything is set up. You can come back here any time from More.') : t(SUBTITLES[type], { shop: shopName })}
                actions={<LanguageSwitcher className="w-32" />}
            />

            <div className="grid gap-8 lg:grid-cols-[minmax(0,1fr)_18rem] lg:items-start xl:grid-cols-[minmax(0,1fr)_20rem]">
                <div className="flex min-w-0 flex-col gap-8">
                    <div
                        className="flex flex-col gap-2.5"
                        role="progressbar"
                        aria-valuemin={0}
                        aria-valuemax={all.length}
                        aria-valuenow={done}
                        aria-valuetext={t(':done of :total done', { done, total: all.length })}
                        aria-label={t('First steps')}
                    >
                        <p className="text-footnote font-medium text-fg-2 tabular-nums">{finished ? t('All done') : t(':done of :total done', { done, total: all.length })}</p>
                        <div className="flex gap-1.5" aria-hidden="true">
                            {all.map((step) => (
                                <span key={step.key} className={cn('h-1.5 flex-1 rounded-full', step.done ? 'bg-success' : 'bg-surface-3')} />
                            ))}
                        </div>
                    </div>

                    {finished && (
                        <div className="flex flex-col items-start gap-4 rounded-xl bg-surface p-5 shadow-card sm:flex-row sm:items-center sm:p-6">
                            <span className="flex size-11 shrink-0 items-center justify-center rounded-full bg-success text-white">
                                <Check className="size-5.5" strokeWidth={2.5} aria-hidden="true" />
                            </span>
                            <div className="min-w-0 flex-1">
                                <h2 className="text-headline text-fg">{t('You are ready')}</h2>
                                <p className="mt-0.5 text-footnote text-pretty text-fg-2">{t('Every step is done. Change anything later in its own section.')}</p>
                            </div>
                            <LinkButton href={route('home')}>{t('Start working')}</LinkButton>
                        </div>
                    )}

                    {groups.map((group) => (
                        <section key={group.title} className="flex flex-col gap-3">
                            <h2 className="px-1 text-footnote font-semibold text-fg-2">{group.title}</h2>
                            <ol className="divide-y divide-separator overflow-hidden rounded-xl bg-surface shadow-card">
                                {group.steps.map((step) => (
                                    <StepRow
                                        key={step.key}
                                        step={step}
                                        current={step.key === next}
                                        open={open === step.key}
                                        onToggle={() => setOpen(open === step.key ? null : step.key)}
                                    />
                                ))}
                            </ol>
                        </section>
                    ))}
                </div>

                <aside className="flex flex-col gap-4 lg:sticky lg:top-8">
                    <Group title={t('Need a hand?')}>
                        <Row icon={<Bot />} label={t('Test your assistant')} href={route('settings.ai.test')} />
                        <Row icon={<CircleHelp />} label={t('Help center')} href={route('help.index')} />
                        <Row icon={<LifeBuoy />} label={t('Write to support')} href={route('support.index')} />
                    </Group>
                    <div className="flex flex-col items-start gap-1 px-1">
                        <p className="text-footnote text-pretty text-fg-3">{t('You can open this guide again any time from More → First steps.')}</p>
                        {!hidden && !finished && (
                            <Button variant="ghost" size="sm" className="-ml-3.5" onClick={() => router.post(route('start.hide'))}>
                                {t('Hide the guide')}
                            </Button>
                        )}
                    </div>
                </aside>
            </div>
        </Page>
    );
}

/** One step: a row that opens to why it matters, what to do in order, and the button that takes you there. */
function StepRow({ step, current, open, onToggle }: { step: Step; current: boolean; open: boolean; onToggle: () => void }) {
    const t = useT();
    const panel = useId();
    const { info, done, number } = step;
    const Icon = info.icon;

    return (
        <li aria-current={current ? 'step' : undefined}>
            <h3>
                <button
                    type="button"
                    onClick={onToggle}
                    aria-expanded={open}
                    aria-controls={panel}
                    className="flex min-h-16 w-full items-center gap-4 px-4 py-3 text-left transition-colors duration-150 hover:bg-fg/[0.025] focus-visible:-outline-offset-2 sm:px-5"
                >
                    <span
                        className={cn(
                            'flex size-9 shrink-0 items-center justify-center rounded-full text-callout font-semibold tabular-nums',
                            done ? 'bg-success text-white' : current ? 'bg-accent-soft text-accent' : 'icon-tile',
                        )}
                    >
                        {done ? <Check className="size-4.5" strokeWidth={2.75} aria-hidden="true" /> : number}
                    </span>
                    <span className="flex min-w-0 flex-1 flex-col">
                        <span className={cn('text-callout font-semibold text-pretty', done && !open ? 'text-fg-2' : 'text-fg')}>{t(info.title)}</span>
                        {done ? <span className="text-footnote text-success">{t('Done')}</span> : current && <span className="text-footnote text-accent">{t('Do this next')}</span>}
                    </span>
                    <ChevronDown className={cn('size-5 shrink-0 text-fg-3 transition-transform duration-200 ease-out motion-reduce:transition-none', open && 'rotate-180')} aria-hidden="true" />
                </button>
            </h3>
            {/* Opens by its own height; closed, nothing inside can be reached. */}
            <div
                id={panel}
                inert={!open}
                className={cn('grid transition-[grid-template-rows,opacity] duration-200 ease-out motion-reduce:transition-none', open ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0')}
            >
                <div className="min-h-0 overflow-hidden">
                    <div className="flex flex-col gap-5 px-4 pt-1 pb-5 sm:pr-6 sm:pb-6 sm:pl-[4.75rem]">
                        <p className="flex items-start gap-2.5 text-callout text-pretty text-fg-2">
                            <Icon className="mt-0.5 size-4.5 shrink-0 text-fg-3" aria-hidden="true" />
                            {t(info.text)}
                        </p>
                        <ul className="flex flex-col gap-2.5">
                            {info.how.map((line) => (
                                <li key={line} className="flex items-start gap-2.5 text-callout text-pretty text-fg">
                                    <span className="flex h-[1.5em] w-4.5 shrink-0 items-center justify-center" aria-hidden="true">
                                        <span className="size-1.5 rounded-full bg-fg-3" />
                                    </span>
                                    {t(line)}
                                </li>
                            ))}
                        </ul>
                        <div className="flex flex-wrap items-center gap-2">
                            <LinkButton href={info.href()} variant={done || !current ? 'secondary' : 'primary'}>
                                {done ? t('Open') : t(info.action)}
                                {!done && <ArrowRight className="size-4.5" aria-hidden="true" />}
                            </LinkButton>
                            {info.extra && !done && (
                                <LinkButton href={info.extra.href()} variant="ghost">
                                    {t(info.extra.label)}
                                </LinkButton>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </li>
    );
}
