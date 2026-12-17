import { router } from "@inertiajs/react";
import { ArrowUp, Bot, Hand, PackageCheck, RotateCcw, Zap } from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { Button } from "@/Components/ui/Button";
import { cn } from "@/lib/cn";
import { formatCount } from "@/lib/count";
import { useT } from "@/lib/i18n";
import { useIsClinic, useIsResponder } from "@/lib/shop";

interface Debug {
    seconds: number;
    /** False when the answer was one of the ready-made ones (a goodbye, "operator"), without asking the AI. */
    usedAi: boolean;
    /** Why a real chat would go to the team now; null when the assistant keeps it. */
    handoff: string | null;
    order: { items: string[]; phone: string | null; city: string | null; address: string | null } | null;
}

interface Message {
    fromShop: boolean;
    text: string;
    photos: string[];
    debug: Debug | null;
}

interface Props {
    messages: Message[];
    left: number;
    limit: number;
}

/**
 * The owner writes as a buyer and their own AI assistant answers, exactly as it would in Instagram or Messenger.
 * Under each answer: what would have happened behind it (a handover, the order it understood).
 */
export default function AiTest({ messages, left, limit }: Props) {
    const t = useT();
    const isClinic = useIsClinic();
    const isResponder = useIsResponder();

    const [text, setText] = useState("");
    /** The message on its way: shown at once, with the assistant "typing" under it. */
    const [sending, setSending] = useState<string | null>(null);
    const [resetting, setResetting] = useState(false);
    const scroller = useRef<HTMLDivElement>(null);

    useEffect(() => {
        scroller.current?.scrollTo({ top: scroller.current.scrollHeight });
    }, [messages.length, sending]);

    const send = (value: string) => {
        const message = value.trim();

        if (message === "" || sending !== null || left === 0) {
            return;
        }

        const before = messages.length;
        setSending(message);
        setText("");
        router.post(
            route("settings.ai.test.store"),
            { text: message },
            {
                preserveScroll: true,
                preserveState: true,
                // Not answered (an error, or the day's last message was already used): the words go back into the box.
                onSuccess: (page) => {
                    if ((page.props as unknown as Props).messages.length === before) {
                        setText(message);
                    }
                },
                onError: () => setText(message),
                onHttpException: () => setText(message),
                onNetworkError: () => setText(message),
                onFinish: () => setSending(null),
            },
        );
    };

    const reset = () => {
        setResetting(true);
        router.delete(route("settings.ai.test.destroy"), { preserveScroll: true, onFinish: () => setResetting(false) });
    };

    const starters = isClinic
        ? [t("Hi! What services do you have?"), t("How much is a visit?"), t("Can I book for tomorrow?")]
        : isResponder
          ? [t("Hi! What services do you have?"), t("What are your prices?"), t("Where are you located?")]
          : [t("Hi! What do you sell?"), t("How much is delivery?"), t("Can I return it if it doesn’t fit?")];

    return (
        <Page narrow>
            <PageHeader
                back={{ href: route("settings.ai"), label: t("AI assistant") }}
                title={t("Test your assistant")}
                subtitle={t("Write as if you were a buyer. It is the same assistant that answers your messages, and nothing here is real: no orders, no bookings, nothing is sent.")}
                actions={
                    messages.length > 0 && (
                        <Button variant="secondary" size="sm" icon={<RotateCcw className="size-4" aria-hidden="true" />} loading={resetting} disabled={sending !== null} onClick={reset}>
                            {t("Start over")}
                        </Button>
                    )
                }
            />

            <section className="overflow-hidden rounded-xl bg-surface shadow-card">
                <div ref={scroller} className="scroll-area flex h-[min(58dvh,34rem)] min-h-72 flex-col gap-4 overflow-y-auto p-4 sm:p-5" aria-live="polite">
                    {messages.length === 0 && sending === null ? (
                        <div className="m-auto flex max-w-sm flex-col items-center gap-5 py-6 text-center">
                            <span className="sheen flex size-14 items-center justify-center rounded-2xl bg-accent text-accent-fg" aria-hidden="true">
                                <Bot className="size-7" />
                            </span>
                            <div>
                                <p className="text-headline text-fg">{t("Ask it something a buyer would")}</p>
                                <p className="mt-1.5 text-footnote text-pretty text-fg-2">{t("If an answer is wrong or missing, add the information and ask again.")}</p>
                            </div>
                            <div className="flex flex-col items-stretch gap-2">
                                {starters.map((starter) => (
                                    <button
                                        key={starter}
                                        type="button"
                                        onClick={() => send(starter)}
                                        disabled={left === 0}
                                        className="pressable min-h-11 rounded-xl bg-surface-2 px-4 py-2 text-footnote font-medium text-fg shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3 disabled:pointer-events-none disabled:opacity-50"
                                    >
                                        {starter}
                                    </button>
                                ))}
                            </div>
                        </div>
                    ) : (
                        <>
                            {messages.map((message, index) => (
                                <Bubble key={index} message={message} />
                            ))}
                            {sending !== null && (
                                <>
                                    <Bubble message={{ fromShop: false, text: sending, photos: [], debug: null }} />
                                    <Typing />
                                </>
                            )}
                        </>
                    )}
                </div>

                <form
                    className="border-t border-line p-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        send(text);
                    }}
                >
                    <div className="flex items-end gap-2">
                        <textarea
                            value={text}
                            rows={Math.min(5, Math.max(1, text.split("\n").length))}
                            maxLength={1000}
                            disabled={left === 0}
                            placeholder={left === 0 ? t("No test messages left today") : t("Write as a buyer…")}
                            aria-label={t("Write as a buyer…")}
                            onChange={(event) => setText(event.target.value)}
                            onKeyDown={(event) => {
                                if (event.key === "Enter" && !event.shiftKey && !event.nativeEvent.isComposing) {
                                    event.preventDefault();
                                    send(text);
                                }
                            }}
                            className="scroll-area max-h-40 min-w-0 flex-1 resize-none rounded-xl border border-transparent bg-surface-2 px-3.5 py-2.5 text-[max(16px,0.9375rem)] leading-[1.45] text-fg shadow-[inset_0_0_0_1px_var(--line)] outline-none transition-[border-color,box-shadow] duration-150 placeholder:text-fg-3 focus:border-accent focus:shadow-[0_0_0_4px_var(--accent-soft)] disabled:opacity-50"
                        />
                        <button
                            type="submit"
                            disabled={text.trim() === "" || sending !== null || left === 0}
                            aria-label={t("Send")}
                            className="pressable sheen flex size-11 shrink-0 items-center justify-center rounded-full bg-accent text-accent-fg transition-opacity disabled:pointer-events-none disabled:opacity-40"
                        >
                            <ArrowUp className="size-5" strokeWidth={2.4} aria-hidden="true" />
                        </button>
                    </div>
                    <p className="px-1 pt-2 text-caption text-fg-3 tabular-nums">
                        {t(":left of :limit test messages left today. They don’t use your plan’s AI replies.", { left: formatCount(left), limit: formatCount(limit) })}
                    </p>
                </form>
            </section>
        </Page>
    );
}

function Bubble({ message }: { message: Message }) {
    const t = useT();
    // The owner plays the buyer, so their own messages are on the right and the assistant's on the left.
    const mine = !message.fromShop;

    return (
        <div className={cn("flex max-w-[min(88%,30rem)] min-w-0 flex-col gap-1.5", mine ? "items-end self-end" : "items-start self-start")}>
            {!mine && (
                <span className="inline-flex items-center gap-1 rounded-full bg-accent-soft px-2 py-0.5 text-caption font-semibold text-accent">
                    <Bot className="size-3" aria-hidden="true" />
                    {t("Your assistant")}
                </span>
            )}
            {message.text !== "" && (
                <p className={cn("max-w-full rounded-xl px-3.5 py-2 text-[0.9375rem] leading-[1.45] wrap-break-word whitespace-pre-line", mine ? "sheen bg-accent text-accent-fg" : "bg-surface-2 text-fg shadow-[inset_0_0_0_1px_var(--line)]")}>
                    {message.text}
                </p>
            )}
            {message.photos.map((photo) => (
                <img key={photo} src={photo} alt="" className="max-h-56 max-w-48 rounded-xl object-cover shadow-[inset_0_0_0_1px_var(--line)]" />
            ))}
            {message.debug && <Behind debug={message.debug} silent={message.text === ""} />}
        </div>
    );
}

/** What happened behind an answer, for the owner only: a buyer never sees this. */
function Behind({ debug, silent }: { debug: Debug; silent: boolean }) {
    const t = useT();
    const contact = debug.order ? [debug.order.phone, debug.order.city, debug.order.address].filter(Boolean).join(", ") : "";

    return (
        <div className="flex w-full flex-col items-start gap-1.5">
            {silent && <p className="px-1 text-footnote text-fg-2">{t("It would not reply to this message.")}</p>}
            {debug.handoff && (
                <p className="flex items-start gap-2 rounded-lg bg-accent-soft px-2.5 py-1.5 text-caption text-fg">
                    <Hand className="mt-px size-3.5 shrink-0 text-accent" aria-hidden="true" />
                    <span>
                        <span className="font-semibold">{t("In a real chat this would go to you:")}</span> {debug.handoff}
                    </span>
                </p>
            )}
            {debug.order && (
                <div className="flex items-start gap-2 rounded-lg bg-success-soft px-2.5 py-1.5 text-caption text-fg">
                    <PackageCheck className="mt-px size-3.5 shrink-0 text-success" aria-hidden="true" />
                    <div className="min-w-0">
                        <p className="font-semibold">{t("Order it understood")}</p>
                        {debug.order.items.map((item, index) => (
                            <p key={index}>{item}</p>
                        ))}
                        {contact !== "" && <p className="text-fg-2">{contact}</p>}
                    </div>
                </div>
            )}
            <p className="flex items-center gap-1 px-1 text-caption text-fg-3 tabular-nums">
                <Zap className="size-3" aria-hidden="true" />
                {debug.usedAi ? t("Answered by AI in :seconds s", { seconds: String(debug.seconds) }) : t("Ready-made answer, no AI needed")}
            </p>
        </div>
    );
}

function Typing() {
    const t = useT();

    return (
        <div className="flex items-center gap-1 self-start rounded-xl bg-surface-2 px-4 py-3.5 shadow-[inset_0_0_0_1px_var(--line)]" role="status" aria-label={t("Your assistant is writing…")}>
            {[0, 1, 2].map((dot) => (
                <span key={dot} className="size-1.5 rounded-full bg-fg-3 motion-safe:animate-bounce" style={{ animationDelay: `${dot * 140}ms` }} />
            ))}
        </div>
    );
}
