import { Link, usePage } from '@inertiajs/react';
import { ClipboardList, Ellipsis, Package, Plus, Users, Wallet, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { LogoMark } from '@/Components/Logo';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

interface NavItem {
    key: string;
    label: string;
    href: string;
    icon: LucideIcon;
    active: boolean;
    primary?: boolean;
    /** Sidebar only; on phones it lives under More so the tab bar keeps five items. */
    desktopOnly?: boolean;
}

function useNavItems(): NavItem[] {
    const t = useT();
    const { can } = usePage().props;
    const is = (...names: string[]) => names.some((name) => route().current(name));

    const items: NavItem[] = [
        { key: 'orders', label: t('Orders'), href: route('orders.index'), icon: ClipboardList, active: is('orders.index', 'orders.show') },
        { key: 'products', label: t('Products'), href: route('products.index'), icon: Package, active: is('products.*') },
        { key: 'customers', label: t('Customers'), href: route('customers.index'), icon: Users, active: is('customers.*'), desktopOnly: true },
        { key: 'new', label: t('New'), href: route('orders.create'), icon: Plus, active: is('orders.create'), primary: true },
        { key: 'money', label: t('Money'), href: route('money.index'), icon: Wallet, active: is('money.*') },
        { key: 'more', label: t('More'), href: route('more'), icon: Ellipsis, active: is('more', 'customers.*', 'team.*', 'settings.*', 'account') },
    ];

    // Staff never see money (cost prices, profit).
    return items.filter((item) => item.key !== 'money' || can.viewFinancials);
}

/**
 * App frame: bottom tab bar on phones, sidebar on desktop. Tab switches are not animated —
 * they happen dozens of times a day and must feel instant.
 */
export default function AppShell({ children }: { children: ReactNode }) {
    const items = useNavItems();
    const { shop, auth } = usePage().props;
    const t = useT();
    // Dashboards use the whole desktop width; forms and lists stay at a comfortable reading width.
    const wide = route().current('money.*');

    return (
        <div className="min-h-dvh lg:flex">
            {/* Desktop sidebar */}
            <aside className="sticky top-0 hidden h-dvh w-64 shrink-0 flex-col border-r border-line bg-canvas px-3 py-5 lg:flex">
                <div className="mb-6 flex items-center gap-3 px-3">
                    <LogoMark className="size-9" />
                    <div className="min-w-0">
                        <p className="truncate text-callout font-semibold text-fg">{shop?.name}</p>
                        <p className="text-footnote text-fg-3">{shop?.role === 'owner' ? t('Owner') : t('Staff')}</p>
                    </div>
                </div>
                <nav className="flex flex-col gap-0.5" aria-label={t('Main')}>
                    {items.map((item) =>
                        item.primary ? (
                            <Link
                                key={item.key}
                                href={item.href}
                                className="pressable mb-3 flex h-11 items-center justify-center gap-2 rounded-xl bg-accent text-callout font-semibold text-accent-fg hover:bg-accent-hover"
                            >
                                <item.icon className="size-5" strokeWidth={2.4} />
                                {t('New order')}
                            </Link>
                        ) : (
                            <Link
                                key={item.key}
                                href={item.href}
                                aria-current={item.active ? 'page' : undefined}
                                className={cn(
                                    'flex h-10 items-center gap-3 rounded-[10px] px-3 text-callout font-medium transition-colors duration-100',
                                    item.active ? 'bg-accent-soft text-accent' : 'text-fg-2 hover:bg-surface-2 hover:text-fg',
                                )}
                            >
                                <item.icon className="size-5" strokeWidth={item.active ? 2.3 : 1.9} />
                                {item.label}
                            </Link>
                        ),
                    )}
                </nav>
                <div className="mt-auto truncate px-3 text-footnote text-fg-3">{auth.user?.email}</div>
            </aside>

            <main className="min-w-0 flex-1 pb-[calc(var(--tabbar-height)+var(--safe-bottom)+1.5rem)] lg:pb-10">
                <div className={cn('mx-auto w-full px-4 sm:px-6 lg:px-10', wide ? 'max-w-[1600px] 2xl:px-14' : 'max-w-3xl')}>{children}</div>
            </main>

            {/* Phone tab bar: translucent material, content scrolls underneath. */}
            <nav
                aria-label={t('Main')}
                className="material safe-bottom fixed inset-x-0 bottom-0 z-40 border-t border-[var(--material-edge)] lg:hidden"
            >
                <ul className="mx-auto flex h-[var(--tabbar-height)] max-w-lg items-stretch">
                    {items.filter((item) => !item.desktopOnly).map((item) => (
                        <li key={item.key} className="flex flex-1">
                            {item.primary ? (
                                <Link href={item.href} aria-label={t('New order')} className="flex flex-1 items-center justify-center">
                                    <span className="pressable flex size-11 items-center justify-center rounded-full bg-accent text-accent-fg shadow-[0_4px_14px_var(--accent-soft)]">
                                        <item.icon className="size-6" strokeWidth={2.5} />
                                    </span>
                                </Link>
                            ) : (
                                <Link
                                    href={item.href}
                                    aria-current={item.active ? 'page' : undefined}
                                    className={cn(
                                        'flex flex-1 flex-col items-center justify-center gap-0.5 text-[0.6875rem] font-medium tracking-[0.01em]',
                                        item.active ? 'text-accent' : 'text-fg-3',
                                    )}
                                >
                                    <item.icon className="size-6" strokeWidth={item.active ? 2.2 : 1.8} />
                                    <span className="max-w-full truncate px-1">{item.label}</span>
                                </Link>
                            )}
                        </li>
                    ))}
                </ul>
            </nav>
        </div>
    );
}
