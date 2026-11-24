import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';

/** Inset grouped list, the settings-style container. */
export function Group({ title, footer, children, className }: { title?: ReactNode; footer?: ReactNode; children: ReactNode; className?: string }) {
    return (
        <section className={cn('flex flex-col gap-2.5', className)}>
            {/* Normal case on purpose: uppercase turns Georgian into harder-to-read Mtavruli capitals. */}
            {title && <h2 className="px-5 text-footnote font-semibold text-fg-2">{title}</h2>}
            <div className="overflow-hidden rounded-3xl bg-surface shadow-card [&>*+*]:border-t [&>*+*]:border-separator">{children}</div>
            {footer && <p className="px-5 text-footnote text-fg-3">{footer}</p>}
        </section>
    );
}

interface RowProps {
    icon?: ReactNode;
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

export function Row({ icon, iconTint = 'bg-accent', label, detail, value, href, method, onClick, danger, trailing }: RowProps) {
    const interactive = Boolean(href || onClick);

    const content = (
        <>
            {icon && (
                // Plain icon; the tint is a small dot, not a filled tile.
                <span className={cn('relative flex size-8 shrink-0 items-center justify-center [&>svg]:size-5 [&>svg]:stroke-[1.8]', danger ? 'text-danger' : 'text-fg-2')}>
                    {icon}
                    <span className={cn('absolute top-0.5 right-0.5 size-1.5 rounded-full', iconTint)} aria-hidden="true" />
                </span>
            )}
            <span className="flex min-w-0 flex-1 flex-col">
                <span className={cn('line-clamp-2 text-callout', danger ? 'text-danger' : 'text-fg')}>{label}</span>
                {detail && <span className="line-clamp-2 text-footnote text-fg-3">{detail}</span>}
            </span>
            {value && <span className="shrink-0 text-callout text-fg-3">{value}</span>}
            {trailing}
            {href && !trailing && <ChevronRight className="size-5 shrink-0 text-fg-3" aria-hidden="true" />}
        </>
    );

    const classes = cn(
        'flex min-h-14 w-full items-center gap-3.5 px-5 py-3 text-left',
        interactive && 'transition-colors duration-100 active:bg-surface-2 hover:bg-surface-2/60',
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
