import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

/* Constant motion uses linear timing; a quick spin makes waiting feel shorter. */
export function Spinner({ className }: { className?: string }) {
    const t = useT();

    return (
        <span
            role="status"
            aria-label={t('Loading')}
            className={cn('inline-block size-5 animate-spin rounded-full border-2 border-current border-r-transparent [animation-duration:600ms]', className)}
        />
    );
}
