import { router } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Flame, Minus, Snowflake, Sun, UserCheck, type LucideIcon } from 'lucide-react';
import { MenuSelect } from '@/Components/ui/MenuSelect';
import { type GlossTone } from '@/Components/ui/Glass';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import { useIsShop } from '@/lib/shop';

/** Where a person stands (Customer::leadStatus on the server): already bought or booked, or a hot, warm or cold lead. */
export type LeadStatus = 'customer' | 'hot' | 'warm' | 'cold';
export type LeadLevel = 'hot' | 'warm' | 'cold' | 'none';

const BADGES: Record<LeadStatus, { label: string; icon: LucideIcon; className: string }> = {
    hot: { label: 'Hot', icon: Flame, className: 'bg-danger-soft text-danger' },
    warm: { label: 'Warm', icon: Sun, className: 'bg-warning-soft text-warning' },
    cold: { label: 'Cold', icon: Snowflake, className: 'bg-surface-2 text-fg-2' },
    customer: { label: 'Client', icon: UserCheck, className: 'bg-success-soft text-success' },
};

/** A small chip for a lead or a client, with an arrow when the interest is changing; nothing for anyone else. */
export function LeadStatusBadge({ status, trend, className }: { status: LeadStatus | null | undefined; trend?: 'up' | 'down' | null; className?: string }) {
    const t = useT();

    if (!status) {
        return null;
    }

    const { label, icon: Icon, className: tone } = BADGES[status];

    return (
        <span className={cn('inline-flex h-6 shrink-0 items-center gap-1 rounded-full px-2 text-caption font-semibold', tone, className)}>
            <Icon className="size-3.5" aria-hidden="true" />
            {t(label)}
            {trend && (
                <>
                    {trend === 'up' ? <ArrowUp className="size-3" aria-hidden="true" /> : <ArrowDown className="size-3" aria-hidden="true" />}
                    <span className="sr-only">{trend === 'up' ? t('Getting warmer') : t('Cooling down')}</span>
                </>
            )}
        </span>
    );
}

/** Hot / Warm / Cold (online shops only) / Not a lead, saved as the team's own choice (automatic signals leave it alone afterwards). */
export function LeadLevelMenu({ level, url, method = 'post' }: { level: LeadLevel | null; url: string; method?: 'post' | 'patch' }) {
    const t = useT();
    const isShop = useIsShop();
    const option = (value: LeadLevel, label: string, icon: LucideIcon, tone: GlossTone) => ({ value, label, icon, tone });

    return (
        <MenuSelect<LeadLevel>
            label={t('How interested')}
            value={level ?? 'none'}
            onChange={(next) => router[method](url, { level: next }, { preserveScroll: true })}
            groups={[
                {
                    options: [
                        option('hot', t('Hot'), Flame, 'rose'),
                        option('warm', t('Warm'), Sun, 'amber'),
                        ...(isShop ? [option('cold', t('Cold'), Snowflake, 'steel')] : []),
                        option('none', t('Not a lead'), Minus, 'slate'),
                    ],
                },
            ]}
        />
    );
}
