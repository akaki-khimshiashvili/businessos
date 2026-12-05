import type { CSSProperties, ReactNode } from 'react';
import { cn } from '@/lib/cn';

/** Gloss colors for icon tiles. Identity only; chart series keep their own validated tokens. */
export const GLOSS = {
    green: '#16a36b',
    steel: '#7088b0',
    amber: '#f59e0b',
    blue: '#2a78d6',
    rose: '#e0457b',
    teal: '#0ea5a4',
    slate: '#64748b',
} as const;

export type GlossTone = keyof typeof GLOSS;

/** A glass panel: the dashboard's tile. `gloss` makes it the see-through glossy pane (blurred backdrop, sheen). */
export function GlassPanel({
    children,
    className,
    as: Tag = 'section',
    gloss = false,
    compact = false,
}: {
    children: ReactNode;
    className?: string;
    as?: 'section' | 'div';
    gloss?: boolean;
    /** Less padding, for small stat tiles. */
    compact?: boolean;
}) {
    return (
        <Tag className={cn(gloss ? 'glass-gloss' : 'glass', 'flex flex-col', compact ? 'rounded-xl p-4 sm:p-5' : 'rounded-xl p-5 sm:p-6', className)}>
            {children}
        </Tag>
    );
}

/**
 * A plain line icon. In navigation a small colored dot identifies the item.
 *
 * - static (default): quiet monochrome icon, no dot (widgets stay calm; the data carries the color).
 * - interactive: sits in a `group` row; the icon brightens and the dot grows on hover.
 * - active: the icon takes the color and the dot gets a soft halo.
 */
export function GlossIcon({
    tone,
    size = 'md',
    children,
    className,
    active = false,
    interactive = false,
}: {
    tone: GlossTone;
    size?: 'sm' | 'md' | 'lg';
    children: ReactNode;
    className?: string;
    active?: boolean;
    interactive?: boolean;
}) {
    const sizes = {
        sm: 'size-7 [&_svg]:size-[18px]',
        md: 'size-9 [&_svg]:size-5',
        lg: 'size-12 [&_svg]:size-7',
    };

    return (
        <span className={cn('relative flex shrink-0 items-center justify-center', sizes[size], className)} style={{ '--tone': GLOSS[tone] } as CSSProperties} aria-hidden="true">
            <span
                className={cn(
                    'contents [&>svg]:transition-colors [&>svg]:duration-150',
                    active ? '[&>svg]:text-(--tone)' : interactive ? '[&>svg]:text-fg-3 group-hover:[&>svg]:text-fg' : '[&>svg]:text-fg-2',
                )}
            >
                {children}
            </span>
            {(active || interactive) && (
            <span
                className={cn(
                    'absolute top-0.5 right-0.5 rounded-full bg-(--tone) transition-[transform,box-shadow] duration-200 ease-out',
                    size === 'lg' ? 'size-2' : 'size-1.5',
                    active ? 'scale-125 shadow-[0_0_0_3px_color-mix(in_oklab,var(--tone)_22%,transparent)]' : interactive && 'group-hover:scale-125',
                )}
            />
            )}
        </span>
    );
}

/** A colored dot on its own, for labels and filter chips. */
export function ToneDot({ tone, className }: { tone: GlossTone; className?: string }) {
    return <span className={cn('size-2 shrink-0 rounded-full', className)} style={{ background: GLOSS[tone] }} aria-hidden="true" />;
}

/**
 * Panel heading: a small quiet icon + label (+ optional trailing action).
 * `tone` is kept for callers; the heading itself stays monochrome so the data carries the color.
 */
export function PanelHeader({ icon, title, trailing }: { icon: ReactNode; tone?: GlossTone; title: ReactNode; trailing?: ReactNode }) {
    return (
        <div className="flex items-center gap-2">
            <span className="flex shrink-0 text-fg-3 [&_svg]:size-4" aria-hidden="true">
                {icon}
            </span>
            <h2 className="line-clamp-2 min-w-0 flex-1 text-footnote leading-snug font-semibold text-fg-2">{title}</h2>
            {trailing}
        </div>
    );
}

/** Soft colored light behind a dashboard page. Fixed, decorative, never interactive. */
export function Ambient() {
    return <div className="ambient pointer-events-none fixed inset-0 -z-10" aria-hidden="true" />;
}
