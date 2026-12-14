import { Bot } from 'lucide-react';
import { cn } from '@/lib/cn';

/**
 * The assistant's icon, the same robot as "AI assistant" in the menu: dark in light mode, light in dark mode. With
 * `interactive`, hovering or focusing the button around it (marked `group`) sends waves out from it; see app.css.
 */
export function AssistantIcon({ interactive = false, className }: { interactive?: boolean; className?: string }) {
    return (
        <span aria-hidden="true" className={cn('relative flex shrink-0 items-center justify-center text-black dark:text-white', className)}>
            {interactive && (
                <>
                    <span className="assistant-ring" />
                    <span className="assistant-ring" />
                </>
            )}
            <Bot className="relative size-4/5" strokeWidth={1.8} />
        </span>
    );
}
