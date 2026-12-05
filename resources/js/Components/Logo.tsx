import type { CSSProperties } from 'react';
import { cn } from '@/lib/cn';

/**
 * The BusinessOS symbol: a shopping bag with two motion accents, drawn in the current text color. Square, centred on
 * the bag (the brand file draws it at translate(105 92) beside the wordmark).
 */
const SYMBOL_VIEWBOX = '-9 -16 366 366';
const HANDLE = 'M125 115V79a58 58 0 0 1 116 0v36';
const BAG = 'M78 115h210c15 0 27 10 30 25l34 150c4 18-9 35-28 35H112c-18 0-31-16-27-34l22-119H63c-9 0-16-7-16-16v-25c0-9 7-16 16-16h15z';
const MOTION = ['M31 190h117l-27 27H18c-10 0-16-11-11-19l10-16c3-5 8-8 14-8z', 'M17 260h75l-26 27H7c-10 0-16-11-11-19l8-13c3-5 8-8 13-8z'];

/**
 * The bag alone. `animated`: the motion accents light up in turn (the loader; styles in app.css, shared with the
 * first-open splash in app.blade.php).
 */
export function LogoSymbol({ className, animated = false }: { className?: string; animated?: boolean }) {
    return (
        <svg viewBox={SYMBOL_VIEWBOX} className={cn('size-8', animated && 'loader-mark', className)} aria-hidden="true">
            <path d={HANDLE} fill="none" stroke="currentColor" strokeWidth="22" strokeLinecap="round" strokeLinejoin="round" />
            <path d={BAG} fill="currentColor" />
            {MOTION.map((d, index) => (
                <path key={d} d={d} fill="currentColor" className={animated ? 'loader-tile' : undefined} style={animated ? ({ '--delay': `${index * 200}ms` } as CSSProperties) : undefined} />
            ))}
        </svg>
    );
}

/** The app icon: the bag on a solid tile (dark in light mode, light in dark mode). */
export function LogoMark({ className, animated = false }: { className?: string; animated?: boolean }) {
    return (
        <span className={cn('inline-flex size-8 shrink-0 items-center justify-center rounded-[28%] bg-fg text-canvas', className)} aria-hidden="true">
            <LogoSymbol className="size-[66%]" animated={animated} />
        </span>
    );
}

/** The wordmark: "Business" in the text color, "OS" a step lighter, as in the brand file. */
export function Wordmark({ className }: { className?: string }) {
    return (
        <span className={cn('font-sans font-[750] tracking-[-0.042em] text-fg', className)}>
            Business<span className="text-fg-3">OS</span>
        </span>
    );
}

/** Symbol and wordmark side by side. */
export function Logo({ className }: { className?: string }) {
    return (
        <span className={cn('inline-flex items-center gap-1.5 text-fg', className)} aria-label="BusinessOS" role="img">
            <LogoSymbol className="size-8" />
            <Wordmark className="text-[1.375rem] leading-none" />
        </span>
    );
}
