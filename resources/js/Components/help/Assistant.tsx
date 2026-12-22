import { Link, router, useHttp, usePage } from '@inertiajs/react';
import { ArrowUp, History, SquarePen, Trash2, X } from 'lucide-react';
import { AnimatePresence, motion, useReducedMotion } from 'motion/react';
import { useEffect, useRef, useState, type FormEvent, type KeyboardEvent, type ReactNode } from 'react';
import { AssistantIcon } from '@/Components/help/AssistantIcon';
import { Button } from '@/Components/ui/Button';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import { useIsPhone, useVisibleViewport } from '@/lib/viewport';

type SupportDraft = { category: string; subject: string; message: string };
type Message = { role: 'user' | 'assistant'; text: string; support?: SupportDraft | null; sent?: boolean };
type Answer = { chat: number | null; reply: string | null; support: SupportDraft | null };
type Listed = { id: number; title: string; at: string };

const iconButton = 'pressable flex size-9 shrink-0 items-center justify-center rounded-full text-fg-2 hover:bg-surface-2 hover:text-fg';

/** Links to pages of the app and bold words; everything else is shown as written. */
function formatted(text: string, onFollow: () => void): ReactNode[] {
    return text.split(/(\[[^\]\n]+\]\(\/(?!\/)[^)\s\\]*\)|\*\*[^*\n]+\*\*)/g).map((part, index) => {
        // Only the pieces the split captured can be links, and only to a page of this app ("/path", never "//host" or "/\host").
        const link = index % 2 === 1 ? /^\[([^\]]+)\]\((\/(?![/\\])[^)\s]*)\)$/.exec(part) : null;

        if (link) {
            return (
                <Link key={index} href={link[2]} onClick={onFollow} className="font-semibold text-accent underline underline-offset-2">
                    {link[1]}
                </Link>
            );
        }

        return part.startsWith('**') && part.endsWith('**') && part.length > 4 ? <strong key={index}>{part.slice(2, -2)}</strong> : part;
    });
}

/**
 * The assistant's button and chat window. The window does not block the page: it stays open while moving around
 * the app. Chats are saved, and the one last open comes back after a reload.
 */
export function Assistant({ hideButton }: { hideButton: boolean }) {
    const t = useT();
    const { shop, auth } = usePage().props;
    const lastKey = `assistant-chat:${auth.user?.id}:${shop?.id}`;
    const greetedKey = `assistant-greeted:${auth.user?.id}`;
    const reduceMotion = useReducedMotion();

    const [open, setOpen] = useState(false);
    // The hello for someone who has not met the assistant in this browser; it stays until closed or the chat is opened.
    const [greeting, setGreeting] = useState(false);
    const [view, setView] = useState<'chat' | 'history'>('chat');
    const [chatId, setChatId] = useState<number | null>(null);
    const [messages, setMessages] = useState<Message[]>([]);
    const [chats, setChats] = useState<Listed[] | null>(null);
    const [text, setText] = useState('');
    const [failed, setFailed] = useState(false);
    const asker = useHttp<Record<string, never>, Answer>({});
    const reader = useHttp<Record<string, never>, { chats: Listed[] }>({});
    const opener = useHttp<Record<string, never>, { id: number; messages: Message[] }>({});
    const writer = useHttp<Record<string, never>, { id: number }>({});
    const end = useRef<HTMLDivElement>(null);
    const restored = useRef(false);
    // Counts switches between chats, so an answer arriving after a switch is not shown in the wrong one.
    const shown = useRef(0);
    // On a phone the window takes the whole screen and follows the keyboard.
    const phone = useIsPhone();
    const visible = useVisibleViewport(open && phone);

    useEffect(() => {
        if (localStorage.getItem(greetedKey) !== null) {
            return;
        }

        // A moment after the page, so it is noticed.
        const timer = window.setTimeout(() => setGreeting(true), 1200);

        return () => window.clearTimeout(timer);
    }, [greetedKey]);

    useEffect(() => {
        if (open && view === 'chat') {
            requestAnimationFrame(() => end.current?.scrollIntoView({ block: 'end' }));
        }
    }, [open, view, messages, asker.processing, failed, visible?.height]);

    // The page behind a full-screen window must not scroll under the finger.
    useEffect(() => {
        if (!open || !phone) {
            return;
        }

        const root = document.documentElement;
        const before = root.style.overflow;
        root.style.overflow = 'hidden';

        return () => {
            root.style.overflow = before;
        };
    }, [open, phone]);

    const remember = (id: number | null) => {
        setChatId(id);

        if (id === null) {
            sessionStorage.removeItem(lastKey);
        } else {
            sessionStorage.setItem(lastKey, String(id));
        }
    };

    const load = async (id: number) => {
        const version = ++shown.current;
        setView('chat');
        setFailed(false);

        try {
            const chat = await opener.get(route('help.assistant.show', id));

            if (version === shown.current) {
                remember(chat.id);
                setMessages(chat.messages);
            }
        } catch {
            // Deleted or no longer theirs: start fresh.
            remember(null);
        }
    };

    const startNew = () => {
        shown.current++;
        remember(null);
        setMessages([]);
        setFailed(false);
        setView('chat');
    };

    const showHistory = async () => {
        setView('history');

        try {
            setChats((await reader.get(route('help.assistant.index'))).chats);
        } catch {
            setChats([]);
        }
    };

    const remove = async (id: number) => {
        await writer.delete(route('help.assistant.destroy', id));
        setChats((current) => current?.filter((chat) => chat.id !== id) ?? null);

        if (id === chatId) {
            shown.current++;
            remember(null);
            setMessages([]);
        }
    };

    const dismissGreeting = () => {
        setGreeting(false);
        localStorage.setItem(greetedKey, '1');
    };

    const openChat = () => {
        dismissGreeting();
        setOpen(true);

        const last = Number(sessionStorage.getItem(lastKey));

        if (!restored.current && last > 0) {
            void load(last);
        }

        restored.current = true;
    };

    const ask = async (question: string) => {
        const asked = question.trim();

        if (asked === '' || asker.processing || opener.processing) {
            return;
        }

        const before = messages;
        const version = shown.current;
        setMessages([...before, { role: 'user', text: asked }]);
        setText('');
        setFailed(false);
        asker.transform(() => ({ message: asked, chat: chatId, page: window.location.pathname }));

        try {
            const answer = await asker.post(route('help.assistant.store'));

            if (answer.reply === null) {
                throw new Error('unavailable');
            }

            if (version === shown.current) {
                remember(answer.chat);
                setMessages([...before, { role: 'user', text: asked }, { role: 'assistant', text: answer.reply, support: answer.support }]);
            }
        } catch {
            if (version === shown.current) {
                // The question goes back into the field, to send again.
                setMessages(before);
                setText(asked);
                setFailed(true);
            }
        }
    };

    const send = (event: FormEvent) => {
        event.preventDefault();
        void ask(text);
    };

    const sendOnEnter = (event: KeyboardEvent<HTMLTextAreaElement>) => {
        // On touch screens Enter makes a new line; the button sends.
        if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing && window.matchMedia('(pointer: fine)').matches) {
            event.preventDefault();
            void ask(text);
        }
    };

    const sendToTeam = (index: number, draft: SupportDraft) => {
        router.post(route('support.store'), { ...draft, page_url: window.location.href }, {
            onSuccess: () => {
                setMessages((current) => current.map((message, at) => (at === index ? { ...message, sent: true } : message)));

                if (chatId !== null) {
                    writer.transform(() => ({ index }));
                    void writer.post(route('help.assistant.sent', chatId));
                }
            },
        });
    };

    // On a phone the window covers the screen, so it steps aside to show the page a link leads to.
    const followed = () => {
        if (phone) {
            setOpen(false);
        }
    };

    const suggestions = [t('How do I connect Instagram?'), t('Why are messages not arriving?'), t('What can you help me with?')];
    const anchor = 'bottom-[calc(var(--tabbar-height)+var(--safe-bottom)+1.5rem)] lg:bottom-6';

    return (
        <>
            <AnimatePresence>
                {open && (
                    <motion.section
                        aria-label={t('Assistant')}
                        initial={reduceMotion ? { opacity: 0 } : phone ? { opacity: 0, y: 32 } : { opacity: 0, scale: 0.94, y: 12 }}
                        animate={{ opacity: 1, scale: 1, y: 0 }}
                        exit={reduceMotion ? { opacity: 0 } : phone ? { opacity: 0, y: 24 } : { opacity: 0, scale: 0.96, y: 8 }}
                        transition={{ duration: 0.22, ease: [0.23, 1, 0.32, 1] }}
                        onKeyDown={(event) => event.key === 'Escape' && setOpen(false)}
                        style={phone && visible ? { top: visible.top, height: visible.height } : undefined}
                        className={cn(
                            'fixed flex flex-col overflow-hidden bg-surface',
                            phone
                                ? 'inset-x-0 top-0 z-50 h-dvh pr-[env(safe-area-inset-right)] pl-[env(safe-area-inset-left)]'
                                : cn('right-2 z-40 h-[min(34rem,65dvh)] w-96 origin-bottom-right rounded-xl shadow-[0_0_0_1px_var(--line),0_24px_60px_-18px_rgb(0_0_0/0.4)] lg:right-6 lg:h-[min(36rem,calc(100dvh-3rem))]', anchor),
                        )}
                    >
                        <header className={cn('flex shrink-0 items-center gap-2 border-b border-separator py-2 pr-2 pl-3', phone && 'pt-[max(0.5rem,var(--safe-top))]')}>
                            <AssistantIcon className="size-9" />
                            <div className="min-w-0 flex-1">
                                <h2 className="truncate text-callout font-semibold text-fg">{view === 'history' ? t('Past chats') : t('Assistant')}</h2>
                                <p className="truncate text-footnote text-fg-3">{t('It can make mistakes.')}</p>
                            </div>
                            <button type="button" onClick={view === 'history' ? () => setView('chat') : () => void showHistory()} aria-label={t('Past chats')} aria-pressed={view === 'history'} className={cn(iconButton, view === 'history' && 'bg-surface-2 text-fg')}>
                                <History className="size-4.5" aria-hidden="true" />
                            </button>
                            <button type="button" onClick={startNew} aria-label={t('New chat')} className={iconButton}>
                                <SquarePen className="size-4.5" aria-hidden="true" />
                            </button>
                            <button type="button" onClick={() => setOpen(false)} aria-label={t('Close')} className={iconButton}>
                                <X className="size-4.5" aria-hidden="true" />
                            </button>
                        </header>

                        {view === 'history' ? (
                            <div className={cn('scroll-area min-h-0 flex-1 overflow-y-auto overscroll-contain p-2', phone && 'pb-[max(0.5rem,var(--safe-bottom))]')}>
                                {chats === null ? (
                                    <p className="animate-pulse p-3 text-callout text-fg-3">{t('Loading…')}</p>
                                ) : chats.length === 0 ? (
                                    <p className="p-3 text-callout text-fg-3">{t('No chats yet.')}</p>
                                ) : (
                                    <ul className="flex flex-col gap-1">
                                        {chats.map((chat) => (
                                            <li key={chat.id} className={cn('flex items-center rounded-lg hover:bg-surface-2', chat.id === chatId && 'bg-surface-2')}>
                                                <button type="button" onClick={() => void load(chat.id)} className="min-w-0 flex-1 px-3 py-2 text-left">
                                                    <span className="block truncate text-callout text-fg">{chat.title}</span>
                                                    <span className="block text-footnote text-fg-3">{chat.at}</span>
                                                </button>
                                                <button type="button" onClick={() => void remove(chat.id)} aria-label={t('Delete chat')} className={iconButton}>
                                                    <Trash2 className="size-4" aria-hidden="true" />
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        ) : (
                            <>
                                <div className="scroll-area flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto overscroll-contain p-3">
                                    {messages.length === 0 && !opener.processing && (
                                        <div className="flex flex-col items-start gap-2">
                                            <div className="mb-2 flex items-center gap-3">
                                                <AssistantIcon className="size-12" />
                                                <p className="text-callout text-pretty text-fg">{t('Hello! I’m here to help. Ask me anything about the app or your business.')}</p>
                                            </div>
                                            {suggestions.map((suggestion) => (
                                                <Button key={suggestion} variant="secondary" size="sm" onClick={() => void ask(suggestion)}>
                                                    {suggestion}
                                                </Button>
                                            ))}
                                        </div>
                                    )}
                                    <div role="log" aria-live="polite" className="flex flex-col gap-3">
                                        {messages.map((message, index) => (
                                            <div key={index} className={cn('flex max-w-[88%] flex-col gap-2', message.role === 'user' ? 'self-end' : 'self-start')}>
                                                <p className={cn('rounded-xl px-4 py-2.5 text-callout wrap-break-word whitespace-pre-wrap', message.role === 'user' ? 'bg-accent text-accent-fg' : 'bg-surface-2 text-fg')}>
                                                    {message.role === 'user' ? message.text : formatted(message.text, followed)}
                                                </p>
                                                {message.support && (
                                                    <div className="flex flex-col gap-1.5 rounded-xl border border-separator p-3">
                                                        <p className="text-footnote font-semibold text-fg-2">{t('Message to the BusinessOS team')}</p>
                                                        <p className="text-callout font-semibold text-fg">{message.support.subject}</p>
                                                        <p className="text-callout whitespace-pre-wrap text-fg-2">{message.support.message}</p>
                                                        {message.sent ? (
                                                            <p className="text-footnote text-fg-3">{t('Sent. We will answer on Help and ideas.')}</p>
                                                        ) : (
                                                            <Button size="sm" className="self-start" onClick={() => sendToTeam(index, message.support!)}>
                                                                {t('Send')}
                                                            </Button>
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                        ))}
                                        {(asker.processing || opener.processing) && <p className="animate-pulse self-start rounded-xl bg-surface-2 px-4 py-2.5 text-callout text-fg-3">{t(opener.processing ? 'Loading…' : 'Thinking…')}</p>}
                                    </div>
                                    {failed && <p role="alert" className="text-footnote text-danger">{t('The assistant is not available right now. Try again, or write to us on Help and ideas.')}</p>}
                                    <div ref={end} />
                                </div>
                                <form onSubmit={send} className={cn('flex shrink-0 items-end gap-2 border-t border-separator p-2', phone && !visible?.keyboard && 'pb-[max(0.5rem,var(--safe-bottom))]')}>
                                    <textarea
                                        value={text}
                                        onChange={(event) => setText(event.target.value)}
                                        onKeyDown={sendOnEnter}
                                        rows={1}
                                        maxLength={1000}
                                        aria-label={t('Your question')}
                                        placeholder={t('Your question')}
                                        className="field-sizing-content max-h-32 min-h-11 flex-1 resize-none rounded-lg border border-transparent bg-surface-2 px-4 py-2.5 text-[length:max(16px,1rem)]/normal text-fg outline-none placeholder:text-fg-3 focus:border-accent focus:bg-surface"
                                    />
                                    <Button type="submit" onPointerDown={(event) => event.preventDefault()} aria-label={t('Send')} disabled={text.trim() === ''} loading={asker.processing} icon={<ArrowUp className="size-4.5" />} />
                                </form>
                            </>
                        )}
                    </motion.section>
                )}
            </AnimatePresence>

            {/* While the window is open the button steps out of its way; the window has its own close button. */}
            {!hideButton && (
                <div data-help-button className={cn('fixed right-3 z-30 flex flex-col items-end gap-3 lg:right-5', anchor, open && 'invisible')}>
                    <AnimatePresence>
                        {greeting && (
                            <motion.div
                                role="status"
                                initial={reduceMotion ? { opacity: 0 } : { opacity: 0, scale: 0.92, y: 6 }}
                                animate={{ opacity: 1, scale: 1, y: 0 }}
                                exit={reduceMotion ? { opacity: 0 } : { opacity: 0, scale: 0.95 }}
                                transition={{ duration: 0.22, ease: [0.23, 1, 0.32, 1] }}
                                className="flex max-w-64 origin-bottom-right items-start gap-1 rounded-xl rounded-br-sm bg-surface py-1.5 pr-1.5 pl-4 shadow-[0_0_0_1px_var(--line),0_14px_34px_-12px_rgb(0_0_0/0.35)]"
                            >
                                <button type="button" onClick={openChat} className="py-1.5 text-left text-callout text-pretty text-fg">
                                    {t('Hi! If you need any help, I’m always here.')}
                                </button>
                                <button type="button" onClick={dismissGreeting} aria-label={t('Close')} className="pressable flex size-9 shrink-0 items-center justify-center rounded-full text-fg-3 hover:text-fg">
                                    <X className="size-4" aria-hidden="true" />
                                </button>
                            </motion.div>
                        )}
                    </AnimatePresence>
                    <button type="button" onClick={openChat} aria-label={t('Ask the assistant')} className="group pressable rounded-full bg-surface text-fg shadow-raised outline-offset-4 hover:bg-primary hover:text-primary-fg">
                        <AssistantIcon interactive className="size-12" />
                    </button>
                </div>
            )}
        </>
    );
}
