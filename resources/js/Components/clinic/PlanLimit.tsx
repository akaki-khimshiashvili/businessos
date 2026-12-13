import { ArrowUpRight } from 'lucide-react';
import { Notice } from '@/Components/clinic/shared';
import { LinkButton } from '@/Components/ui/Button';
import { useT } from '@/lib/i18n';

/** The plan's doctor limit is reached: says so, with the way to a bigger plan. */
export function PlanLimit({ message }: { message: string }) {
    const t = useT();

    return (
        <Notice
            action={
                <LinkButton href={route('settings.plan')} size="sm" className="self-start" icon={<ArrowUpRight className="size-4" />}>
                    {t('See plans')}
                </LinkButton>
            }
        >
            {message}
        </Notice>
    );
}
