import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';

/** Inset grouped list, the settings-style container. */
export function Group({ title, footer, children, className }: { title?: ReactNode; footer?: ReactNode; children: ReactNode; className?: string }) {
    return (
        <section className={cn('flex flex-col gap-2.5', className)}>
            {/* Normal case on purpose: uppercase turns Georgian into harder-to-read Mtavruli capitals. */}
            {title && <h2 className="px-1 text-footnote font-medium text-fg-3">{title}</h2>}
            <div className="overflow-hidden rounded-xl bg-surface shadow-card [&>*+*]:border-t [&>*+*]:border-line">{children}</div>
            {footer && <p className="px-1 text-footnote text-fg-3">{footer}</p>}
        </section>
    );
}

interface RowProps {
    icon?: ReactNode;
    /** Ignored: rows no longer show a tint. Kept so existing callers still type-check. */
    iconTint?: string;
    label: ReactNode;
    detail?: ReactNode;
    value?: ReactNode;
    href?: string;
    method?: 'get' | 'post';
    onClick?: () => void;
    danger?: boolean;
    trailing?: ReactNode;
}

export function Row({ icon, label, detail, value, href, method, onClick, danger, trailing }: RowProps) {
    const interactive = Boolean(href || onClick);

    const content = (
        <>
            {icon && (
                // Plain monochrome icon: no tint, so long lists stay calm.
                <span className={cn('flex size-8 shrink-0 items-center justify-center [&>svg]:size-5 [&>svg]:stroke-[1.8]', danger ? 'text-danger' : 'text-fg-3 transition-colors duration-150 group-hover:text-fg')}>
                    {icon}
                </span>
            )}
            <span className="flex min-w-0 flex-1 flex-col">
                <span className={cn('text-callout text-pretty', danger ? 'text-danger' : 'text-fg')}>{label}</span>
                {detail && <span className="text-footnote text-pretty text-fg-3">{detail}</span>}
            </span>
            {value && <span className="shrink-0 text-callout text-fg-3">{value}</span>}
            {trailing}
            {href && !trailing && <ChevronRight className="nudge size-4 shrink-0 text-fg-3" aria-hidden="true" />}
        </>
    );

    const classes = cn(
        'group flex min-h-13 w-full items-center gap-3 px-5 py-2.5 text-left',
        interactive && 'transition-colors duration-150 hover:bg-surface-2/70 active:bg-surface-2',
    );

    if (href) {
        return (
            <Link href={href} method={method} as={method === 'post' ? 'button' : 'a'} prefetch={method !== 'post'} className={classes}>
                {content}
            </Link>
        );
    }

    if (onClick) {
        return (
            <button type="button" onClick={onClick} className={classes}>
                {content}
            </button>
        );
    }

    return <div className={classes}>{content}</div>;
}
