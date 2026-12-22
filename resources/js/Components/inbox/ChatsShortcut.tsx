import { Link, usePage } from '@inertiajs/react';
import { MessagesSquare } from 'lucide-react';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

/** Small count pill for open chats, shared by the phone header shortcut and the desktop sidebar. */
export function ChatCountBadge({ count, className }: { count: number; className?: string }) {
    if (count <= 0) {
        return null;
    }

    return (
        <span
            className={cn(
                'flex h-4.5 min-w-4.5 items-center justify-center rounded-full bg-accent px-1 text-[0.6875rem] leading-none font-bold text-accent-fg tabular-nums',
                className,
            )}
            aria-hidden="true"
        >
            {count > 99 ? '99+' : count}
        </span>
    );
}

/**
 * Phones only: Chats has no tab of its own there (the tab bar keeps five items), so it sits next to the bell
 * at the top of every page, with the number of chats still waiting for an answer.
 */
export function ChatsShortcut({ className }: { className?: string }) {
    const t = useT();
    const { openChats, shop } = usePage().props;
    const count = openChats ?? 0;
    const here = route().current('inbox.*');

    // A clinic, an appointments business and an AI responder have Chats in their tab bar.
    if (shop?.businessType === 'clinic' || shop?.businessType === 'appointments' || shop?.businessType === 'responder') {
        return null;
    }

    return (
        <Link prefetch
            href={route('inbox.index')}
            aria-label={count > 0 ? t('Chats, :count waiting', { count }) : t('Chats')}
            aria-current={here ? 'page' : undefined}
            className={cn(
                'pressable relative flex size-10 shrink-0 items-center justify-center rounded-full hover:bg-fg/5 hover:text-fg',
                here ? 'text-accent' : 'text-fg-2',
                className,
            )}
        >
            <MessagesSquare className="size-5.5" strokeWidth={count > 0 || here ? 2.1 : 1.8} aria-hidden="true" />
            <ChatCountBadge count={count} className="absolute top-1 right-0 shadow-[0_0_0_2px_var(--surface)]" />
        </Link>
    );
}
