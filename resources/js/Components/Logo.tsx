import type { CSSProperties } from 'react';
import { cn } from '@/lib/cn';

/**
 * The BusinessOS symbol: the monogram B, two folded bands cut by one diagonal. Drawn in the current text color on a
 * square canvas centred on the letter (the brand file is public/monogram-b.svg).
 */
export const MONOGRAM_VIEWBOX = '124 122 780 780';
export const MONOGRAM_PATH =
    'M 288 134 L 672 296 C 758 332 758 462 672 498 L 642 511 L 672 524 C 758 560 758 692 672 728 L 288 890 L 288 600 L 648 448 C 688 431 688 365 648 348 L 344 220 L 344 388 L 531 467 L 457 498 L 288 424 Z M 344 636 L 344 804 L 648 676 C 688 659 688 593 648 576 L 566 541 Z';

/**
 * The B alone. `animated`: its two bands light up in turn (the loader; styles in app.css, shared with the first-open
 * splash in app.blade.php).
 */
export function LogoSymbol({ className, animated = false }: { className?: string; animated?: boolean }) {
    if (!animated) {
        return (
            <svg viewBox={MONOGRAM_VIEWBOX} className={cn('size-8', className)} aria-hidden="true">
                <path d={MONOGRAM_PATH} fill="currentColor" fillRule="evenodd" />
            </svg>
        );
    }

    return (
        <svg viewBox={MONOGRAM_VIEWBOX} className={cn('size-8 loader-mark', className)} aria-hidden="true">
            {['inset(0 0 50% 0)', 'inset(50% 0 0 0)'].map((clip, index) => (
                <path
                    key={clip}
                    d={MONOGRAM_PATH}
                    fill="currentColor"
                    fillRule="evenodd"
                    className="loader-tile"
                    style={{ clipPath: clip, '--delay': `${index * 200}ms` } as CSSProperties}
                />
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

/** The wordmark: one color. */
export function Wordmark({ className }: { className?: string }) {
    return (
        <span className={cn('font-sans font-[750] tracking-[-0.042em] text-fg', className)}>
            BusinessOS
        </span>
    );
}

/** Symbol and wordmark side by side. */
export function Logo({ className }: { className?: string }) {
    return (
        <span className={cn('inline-flex items-center gap-1.5 text-fg', className)} aria-label="BusinessOS" role="img">
            <LogoSymbol className="size-9" />
            <Wordmark className="text-[1.375rem] leading-none" />
        </span>
    );
}
