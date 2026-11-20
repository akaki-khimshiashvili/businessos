import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';

export function EmptyState({ icon, title, description, action, className }: { icon: ReactNode; title: string; description?: string; action?: ReactNode; className?: string }) {
    return (
        <div className={cn('enter-fade flex flex-col items-center px-6 py-14 text-center', className)}>
            <div className="mb-4 flex size-16 items-center justify-center rounded-[20px] bg-accent-soft text-accent [&>svg]:size-7">{icon}</div>
            <h2 className="text-headline text-fg">{title}</h2>
            {description && <p className="mt-1.5 max-w-xs text-callout text-fg-2">{description}</p>}
            {action && <div className="mt-6">{action}</div>}
        </div>
    );
}
