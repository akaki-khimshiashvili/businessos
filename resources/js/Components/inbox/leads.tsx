import { router } from '@inertiajs/react';
import { Flame, Minus, Sun, UserCheck, type LucideIcon } from 'lucide-react';
import { MenuSelect } from '@/Components/ui/MenuSelect';
import { type GlossTone } from '@/Components/ui/Glass';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

/** Where a person stands (Customer::leadStatus on the server): already bought or booked, a hot lead, or a warm one. */
export type LeadStatus = 'customer' | 'hot' | 'warm';
export type LeadLevel = 'hot' | 'warm' | 'none';

const BADGES: Record<LeadStatus, { label: string; icon: LucideIcon; className: string }> = {
    hot: { label: 'Hot', icon: Flame, className: 'bg-danger-soft text-danger' },
    warm: { label: 'Warm', icon: Sun, className: 'bg-warning-soft text-warning' },
    customer: { label: 'Client', icon: UserCheck, className: 'bg-success-soft text-success' },
};

/** A small chip for a hot lead, a warm lead or a client; nothing for anyone else. */
export function LeadStatusBadge({ status, className }: { status: LeadStatus | null | undefined; className?: string }) {
    const t = useT();

    if (!status) {
        return null;
    }

    const { label, icon: Icon, className: tone } = BADGES[status];

    return (
        <span className={cn('inline-flex h-6 shrink-0 items-center gap-1 rounded-full px-2 text-caption font-semibold', tone, className)}>
            <Icon className="size-3.5" aria-hidden="true" />
            {t(label)}
        </span>
    );
}

/** Hot / Warm / Not a lead, saved as the team's own choice (automatic signals leave it alone afterwards). */
export function LeadLevelMenu({ level, url, method = 'post' }: { level: LeadLevel | null; url: string; method?: 'post' | 'patch' }) {
    const t = useT();
    const option = (value: LeadLevel, label: string, icon: LucideIcon, tone: GlossTone) => ({ value, label, icon, tone });

    return (
        <MenuSelect<LeadLevel>
            label={t('How interested')}
            value={level ?? 'none'}
            onChange={(next) => router[method](url, { level: next }, { preserveScroll: true })}
            groups={[{ options: [option('hot', t('Hot'), Flame, 'rose'), option('warm', t('Warm'), Sun, 'amber'), option('none', t('Not a lead'), Minus, 'slate')] }]}
        />
    );
}
