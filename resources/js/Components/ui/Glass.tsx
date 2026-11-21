import type { CSSProperties, ReactNode } from 'react';
import { cn } from '@/lib/cn';

/** Gloss colors for icon tiles. Identity only; chart series keep their own validated tokens. */
export const GLOSS = {
    green: '#16a36b',
    violet: '#5746e5',
    amber: '#f59e0b',
    blue: '#2a78d6',
    rose: '#e0457b',
    teal: '#0ea5a4',
    slate: '#64748b',
} as const;

export type GlossTone = keyof typeof GLOSS;

/** A glass panel: the dashboard's tile. */
export function GlassPanel({ children, className, as: Tag = 'section' }: { children: ReactNode; className?: string; as?: 'section' | 'div' }) {
    return <Tag className={cn('glass flex flex-col rounded-[28px] p-5 sm:p-6', className)}>{children}</Tag>;
}

/** Glossy icon tile, like an app icon. */
export function GlossIcon({ tone, size = 'md', children, className }: { tone: GlossTone; size?: 'sm' | 'md' | 'lg'; children: ReactNode; className?: string }) {
    const sizes = {
        sm: 'size-8 rounded-[10px] [&>svg]:size-4',
        md: 'size-10 rounded-xl [&>svg]:size-5',
        lg: 'size-14 rounded-[18px] [&>svg]:size-7',
    };

    return (
        <span className={cn('gloss-icon flex shrink-0 items-center justify-center', sizes[size], className)} style={{ '--gloss': GLOSS[tone] } as CSSProperties} aria-hidden="true">
            {children}
        </span>
    );
}

/** Panel heading: glossy icon + label (+ optional trailing action). */
export function PanelHeader({ icon, tone, title, trailing }: { icon: ReactNode; tone: GlossTone; title: ReactNode; trailing?: ReactNode }) {
    return (
        <div className="flex items-center gap-3">
            <GlossIcon tone={tone} size="sm">
                {icon}
            </GlossIcon>
            <h2 className="min-w-0 flex-1 truncate text-callout font-semibold text-fg">{title}</h2>
            {trailing}
        </div>
    );
}

/** Soft colored light behind a dashboard page. Fixed, decorative, never interactive. */
export function Ambient() {
    return <div className="ambient pointer-events-none fixed inset-0 -z-10" aria-hidden="true" />;
}
