import { Link, router, usePage } from '@inertiajs/react';
import { ChevronRight, CircleAlert, Download, Plug, RefreshCw, Search } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { Button, LinkButton } from '@/Components/ui/Button';
import { Sheet } from '@/Components/ui/Sheet';
import { Spinner } from '@/Components/ui/Spinner';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { useIsClinic } from '@/lib/shop';

interface ImportableChat {
    key: string;
    connectionId: number;
    conversationId: string;
    provider: 'instagram' | 'facebook';
    account: string;
    name: string;
    preview: string | null;
    fromShop: boolean;
    at: string | null;
    chatId: number | null;
}

interface ImportList {
    chats: ImportableChat[];
    failed: string[];
    hasConnections: boolean;
}

/**
 * "Import a chat": the latest Instagram and Messenger conversations of the connected accounts, read live from Meta.
 * Tapping one brings it in with its messages; the app reads it (topic, items, phone, address) and opens it,
 * or goes on to the order form when `forOrder`. Nothing is copied by hand and nothing is sent to the buyer.
 */
export function ImportChatSheet({ open, onOpenChange, forOrder = false }: { open: boolean; onOpenChange: (open: boolean) => void; forOrder?: boolean }) {
    const t = useT();
    const isClinic = useIsClinic();
    const { can, errors } = usePage<{ can: { manageShop: boolean }; errors: Record<string, string> }>().props;
    const [list, setList] = useState<ImportList | null>(null);
    const [failedToLoad, setFailedToLoad] = useState(false);
    const [query, setQuery] = useState('');
    const [importing, setImporting] = useState<string | null>(null);
    const timeAgo = useTimeAgo();

    const load = useCallback(async (signal?: AbortSignal) => {
        setFailedToLoad(false);
        setList(null);

        try {
            const response = await fetch(route('inbox.import.index'), { headers: { Accept: 'application/json' }, signal });

            if (!response.ok) {
                throw new Error(String(response.status));
            }

            setList((await response.json()) as ImportList);
        } catch (error) {
            if (!(error instanceof DOMException && error.name === 'AbortError')) {
                setFailedToLoad(true);
            }
        }
    }, []);

    // Read fresh each time the sheet opens: new messages may have come in since.
    useEffect(() => {
        if (!open) {
            return;
        }

        const controller = new AbortController();
        setQuery('');
        void load(controller.signal);

        return () => controller.abort();
    }, [open, load]);

    const shown = useMemo(() => {
        const needle = query.trim().toLocaleLowerCase();

        return (list?.chats ?? []).filter((chat) => needle === '' || `${chat.name} ${chat.preview ?? ''}`.toLocaleLowerCase().includes(needle));
    }, [list, query]);

    const importChat = (chat: ImportableChat) => {
        setImporting(chat.key);
        router.post(
            route('inbox.import.store'),
            { connection_id: chat.connectionId, conversation_id: chat.conversationId, ...(forOrder ? { then: 'order' } : {}) },
            { preserveScroll: true, onSuccess: () => onOpenChange(false), onFinish: () => setImporting(null) },
        );
    };

    return (
        <Sheet
            open={open}
            onOpenChange={onOpenChange}
            title={t('Import a chat')}
            description={t('Pick a conversation from Instagram or Facebook. We bring in its messages and read the order details.')}
        >
            <div className="flex flex-col gap-3 pt-2">
                {errors.conversation_id && (
                    <p role="alert" className="flex items-start gap-2 rounded-lg bg-danger-soft px-3.5 py-3 text-footnote font-medium text-danger">
                        <CircleAlert className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                        {errors.conversation_id}
                    </p>
                )}

                {failedToLoad ? (
                    <div className="flex flex-col items-center gap-3 py-8 text-center">
                        <p className="text-callout text-fg-2">{t('Could not load your chats. Check the connection and try again.')}</p>
                        <Button variant="secondary" size="sm" onClick={() => void load()} icon={<RefreshCw className="size-4" />}>
                            {t('Try again')}
                        </Button>
                    </div>
                ) : list === null ? (
                    <ul className="flex flex-col gap-1" aria-busy="true" aria-label={t('Loading chats')}>
                        {Array.from({ length: 6 }, (_, index) => (
                            <li key={index} className="flex items-center gap-3 rounded-xl px-2 py-2.5">
                                <span className="size-11 shrink-0 animate-pulse rounded-full bg-surface-2" />
                                <span className="flex flex-1 flex-col gap-2">
                                    <span className="h-3.5 w-2/5 animate-pulse rounded-full bg-surface-2" />
                                    <span className="h-3 w-4/5 animate-pulse rounded-full bg-surface-2" />
                                </span>
                            </li>
                        ))}
                    </ul>
                ) : !list.hasConnections ? (
                    <div className="flex flex-col items-center gap-3 py-8 text-center">
                        <span className="flex size-12 items-center justify-center rounded-xl bg-[linear-gradient(135deg,#f9a03f,#e0457b_55%,#8a3ab9)] text-white" aria-hidden="true">
                            <Plug className="size-5" />
                        </span>
                        <p className="max-w-xs text-callout text-fg-2">{t('Connect Instagram or Facebook first, then pick any chat to import it.')}</p>
                        {can.manageShop && (
                            <LinkButton href={route('settings.channels')} size="sm" icon={<Plug className="size-4" />}>
                                {t('Connect accounts')}
                            </LinkButton>
                        )}
                    </div>
                ) : (
                    <>
                        <label className="glass-well flex h-11 items-center gap-2 rounded-lg px-3">
                            <Search className="size-4.5 shrink-0 text-fg-3" aria-hidden="true" />
                            <span className="sr-only">{t('Search chats')}</span>
                            <input
                                type="search"
                                value={query}
                                onChange={(event) => setQuery(event.target.value)}
                                placeholder={t('Search by name or message')}
                                className="h-full min-w-0 flex-1 bg-transparent text-callout text-fg outline-none placeholder:text-fg-3"
                            />
                        </label>

                        {list.failed.length > 0 && (
                            <p className="flex items-start gap-2 rounded-lg bg-warning-soft px-3.5 py-2.5 text-footnote text-warning">
                                <CircleAlert className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                                {t('Could not load chats from :accounts.', { accounts: list.failed.join(', ') })}
                            </p>
                        )}

                        {shown.length === 0 ? (
                            <p className="py-8 text-center text-callout text-fg-2">{query ? t('No chats match your search.') : t('No conversations on your accounts yet.')}</p>
                        ) : (
                            <ul className="-mx-2 flex flex-col">
                                {shown.map((chat) => (
                                    <li key={chat.key}>
                                        <button
                                            type="button"
                                            onClick={() => importChat(chat)}
                                            disabled={importing !== null}
                                            className={cn(
                                                'pressable group flex w-full items-center gap-3 rounded-xl px-2 py-2.5 text-left transition-colors hover:bg-surface-2 disabled:opacity-60',
                                                importing === chat.key && 'bg-surface-2 disabled:opacity-100',
                                            )}
                                        >
                                            <Avatar name={chat.name} provider={chat.provider} />
                                            <span className="flex min-w-0 flex-1 flex-col">
                                                <span className="flex items-baseline gap-2">
                                                    <span className="truncate text-callout font-semibold text-fg">{chat.name}</span>
                                                    {chat.at && <span className="ml-auto shrink-0 text-caption text-fg-3">{timeAgo(chat.at)}</span>}
                                                </span>
                                                <span className="truncate text-footnote text-fg-2">
                                                    {chat.fromShop && <span className="text-fg-3">{t('You')}: </span>}
                                                    {chat.preview ?? '…'}
                                                </span>
                                                <span className="mt-0.5 flex items-center gap-1.5 text-caption text-fg-3">
                                                    <span className={cn('size-1.5 rounded-full', chat.provider === 'instagram' ? 'bg-[#e0457b]' : 'bg-[#2a78d6]')} aria-hidden="true" />
                                                    {chat.account}
                                                    {chat.chatId !== null && <span className="rounded-full bg-surface-2 px-1.5 py-px font-medium text-fg-2">{t('Already in chats')}</span>}
                                                </span>
                                            </span>
                                            {importing === chat.key ? (
                                                <Spinner className="size-5 shrink-0 text-fg-2" />
                                            ) : (
                                                <span className="flex shrink-0 items-center gap-1 text-footnote font-semibold text-accent">
                                                    <Download className="size-4 max-sm:hidden" aria-hidden="true" />
                                                    <span className="max-sm:sr-only">{forOrder ? t('Use') : t('Import')}</span>
                                                    <ChevronRight className="size-4 sm:hidden" aria-hidden="true" />
                                                </span>
                                            )}
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </>
                )}

                {!forOrder && (
                    <p className="px-1 text-footnote text-fg-3">
                        {t('New messages arrive by themselves. Import is for older chats, from before the account was connected.')}{' '}
                        {!isClinic && (
                            <Link href={route('orders.create')} className="font-medium text-accent hover:underline">
                                {t('Or add an order directly')}
                            </Link>
                        )}
                    </p>
                )}
            </div>
        </Sheet>
    );
}

function Avatar({ name, provider }: { name: string; provider: 'instagram' | 'facebook' }) {
    return (
        <span
            className={cn(
                'flex size-11 shrink-0 items-center justify-center rounded-full text-callout font-semibold text-white uppercase',
                provider === 'instagram' ? 'bg-[linear-gradient(135deg,#f9a03f,#e0457b_55%,#8a3ab9)]' : 'bg-[#2a78d6]',
            )}
            aria-hidden="true"
        >
            {name.replace(/^@/, '').slice(0, 1)}
        </span>
    );
}

/** "5 min ago", "yesterday", in the reader's language. */
function useTimeAgo() {
    const locale = useLocale();

    return useMemo(() => {
        const format = new Intl.RelativeTimeFormat(locale, { numeric: 'auto', style: 'short' });

        return (iso: string) => {
            const seconds = Math.round((new Date(iso).getTime() - Date.now()) / 1000);
            const abs = Math.abs(seconds);

            if (abs < 3600) {
                return format.format(Math.round(seconds / 60), 'minute');
            }

            if (abs < 86_400) {
                return format.format(Math.round(seconds / 3600), 'hour');
            }

            return format.format(Math.round(seconds / 86_400), 'day');
        };
    }, [locale]);
}
