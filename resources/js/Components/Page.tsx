import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';

/**
 * The content column of a page inside the app shell. The shell sets the one page width for every section, so titles
 * line up from page to page. `narrow` keeps a single-column page (forms, settings, a single record) at a readable
 * width, still aligned to the same left edge, never centred.
 */
export function Page({ narrow = false, className, children }: { narrow?: boolean; className?: string; children: ReactNode }) {
    return (
        <div data-narrow={narrow || undefined} className={cn('w-full', narrow && 'max-w-3xl', className)}>{children}
        </div>
    );
}
