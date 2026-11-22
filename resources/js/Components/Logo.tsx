import { cn } from '@/lib/cn';

/** Mark: four bento tiles, one lit — the shop's pieces in one place. */
export function LogoMark({ className }: { className?: string }) {
    return (
        <svg viewBox="0 0 32 32" className={cn('size-8', className)} aria-hidden="true">
            <rect width="32" height="32" rx="9" className="fill-accent" />
            <rect x="7" y="7" width="10" height="10" rx="3" className="fill-accent-fg" />
            <rect x="19" y="7" width="6" height="10" rx="2.5" className="fill-accent-fg" fillOpacity="0.55" />
            <rect x="7" y="19" width="6" height="6" rx="2.5" className="fill-accent-fg" fillOpacity="0.55" />
            <rect x="15" y="19" width="10" height="6" rx="2.5" className="fill-accent-fg" fillOpacity="0.55" />
        </svg>
    );
}

export function Logo({ className }: { className?: string }) {
    return (
        <span className={cn('inline-flex items-center gap-2.5', className)}>
            <LogoMark />
            <span className="text-headline font-bold tracking-[-0.02em] text-fg">BusinessOS</span>
        </span>
    );
}
