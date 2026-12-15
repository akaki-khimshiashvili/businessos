import { Link, usePage } from '@inertiajs/react';
import { Bot, CalendarDays, ChevronRight, ClipboardList, Megaphone, MessagesSquare, Package, Plug, Rocket, ShieldCheck, Sparkles, Store, Users, Wallet, type LucideIcon } from 'lucide-react';
import { HelpSearch } from '@/Components/help/HelpSearch';
import { StillStuck } from '@/Components/help/StillStuck';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { useLocale, useT } from '@/lib/i18n';
import { useBusinessType } from '@/lib/shop';
import { helpSectionsFor } from '@/lib/help';

const ICONS: Record<string, LucideIcon> = {
    clinic: CalendarDays,
    responder: Bot,
    'getting-started': Rocket,
    accounts: Plug,
    chats: MessagesSquare,
    orders: ClipboardList,
    products: Package,
    customers: Users,
    website: Store,
    marketing: Megaphone,
    money: Wallet,
    plan: Sparkles,
    'team-account': ShieldCheck,
};

export default function HelpIndex({ aiSearch }: { aiSearch: boolean }) {
    const businessType = useBusinessType();
    const isDoctor = usePage().props.shop?.role === 'doctor';
    const t = useT();
    const locale = useLocale() === 'ka' ? 'ka' : 'en';

    return (
        <Page>
            <PageHeader title={t('Help center')} subtitle={t('Answers to common questions, step by step.')} back={{ href: route('more'), label: t('More'), mobileOnly: true }} />
            <HelpSearch aiSearch={aiSearch}>
                <ul className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    {helpSectionsFor(businessType, isDoctor).map((section) => {
                        const Icon = ICONS[section.slug];

                        return (
                            <li key={section.slug} className="flex">
                                <Link
                                    prefetch
                                    href={route('help.show', section.slug)}
                                    className="pressable flex w-full items-center gap-3.5 rounded-xl bg-surface p-4 shadow-card transition-colors duration-100 hover:bg-surface-2"
                                >
                                    <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent">
                                        <Icon className="size-5" aria-hidden="true" />
                                    </span>
                                    <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                                        <span className="text-callout font-semibold text-pretty text-fg">{section.title[locale]}</span>
                                        <span className="text-footnote text-pretty text-fg-3">{section.summary[locale]}</span>
                                    </span>
                                    <ChevronRight className="size-5 shrink-0 text-fg-3" aria-hidden="true" />
                                </Link>
                            </li>
                        );
                    })}
                </ul>
            </HelpSearch>
            {!isDoctor && <StillStuck />}
        </Page>
    );
}
