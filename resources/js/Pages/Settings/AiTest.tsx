import { router } from "@inertiajs/react";
import { ArrowUp, Bot, Hand, ImagePlus, Images, PackageCheck, RotateCcw, ScanSearch, X, Zap } from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { Button } from "@/Components/ui/Button";
import { Sheet } from "@/Components/ui/Sheet";
import { cn } from "@/lib/cn";
import { formatCount } from "@/lib/count";
import { useT } from "@/lib/i18n";
import { useHasBookings, useIsResponder } from "@/lib/shop";

interface Debug {
    seconds: number;
    /** False when the answer was one of the ready-made ones (a goodbye, "operator"), without asking the AI. */
    usedAi: boolean;
    /** Why a real chat would go to the team now; null when the assistant keeps it. */
    handoff: string | null;
    /** What was recognised in the photos or the shared post; null for a message with words only. */
    recognised: { products: string[]; seen: string | null } | null;
    order: { items: string[]; phone: string | null; city: string | null; address: string | null } | null;
}

interface Message {
    fromShop: boolean;
    text: string;
    photos: string[];
    /** Set when the buyer shared one of the business's posts. */
    post: { caption: string | null } | null;
    debug: Debug | null;
}

interface Account {
    id: number;
    provider: string;
    name: string;
}

interface FeedPost {
    id: string;
    caption: string | null;
    imageUrl: string | null;
}

interface Props {
    messages: Message[];
    left: number;
    limit: number;
    accounts: Account[];
}

interface Photo {
    file: File;
    url: string;
}

const MAX_PHOTOS = 3;

/** A phone photo is often over the server's upload limit, and nothing here needs more than this. */
async function shrink(file: File): Promise<File> {
    const bitmap = await createImageBitmap(file);
    const scale = Math.min(1, 1280 / Math.max(bitmap.width, bitmap.height));
    const canvas = document.createElement("canvas");
    canvas.width = Math.round(bitmap.width * scale);
    canvas.height = Math.round(bitmap.height * scale);
    const context = canvas.getContext("2d");

    if (context === null) {
        return file;
    }

    context.fillStyle = "#fff";
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    bitmap.close();
    const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, "image/jpeg", 0.82));

    return blob === null ? file : new File([blob], "photo.jpg", { type: "image/jpeg" });
}

/**
 * The owner writes as a buyer and their own AI assistant answers, exactly as it would in Instagram or Messenger.
 * Under each answer: what would have happened behind it (a handover, the order it understood).
 */
export default function AiTest({ messages, left, limit, accounts }: Props) {
    const t = useT();
    const isClinic = useHasBookings();
    const isResponder = useIsResponder();

    const [text, setText] = useState("");
    const [photos, setPhotos] = useState<Photo[]>([]);
    const [post, setPost] = useState<(FeedPost & { account: number }) | null>(null);
    const [picking, setPicking] = useState(false);
    const fileInput = useRef<HTMLInputElement>(null);
    /** The message on its way: shown at once, with the assistant "typing" under it. */
    const [sending, setSending] = useState<Message | null>(null);
    const [resetting, setResetting] = useState(false);
    const scroller = useRef<HTMLDivElement>(null);

    useEffect(() => {
        scroller.current?.scrollTo({ top: scroller.current.scrollHeight });
    }, [messages.length, sending]);

    const addPhotos = async (files: File[]) => {
        setPost(null);
        const images = files.filter((file) => file.type.startsWith("image/"));
        const ready = await Promise.all(images.map((file) => shrink(file).catch(() => file)));
        setPhotos((current) => [...current, ...ready.map((file) => ({ file, url: URL.createObjectURL(file) }))].slice(0, MAX_PHOTOS));
    };

    const send = (value: string) => {
        const message = value.trim();

        if ((message === "" && photos.length === 0 && post === null) || sending !== null || left === 0) {
            return;
        }

        const before = messages.length;
        const sent = { photos, post };
        const restore = () => {
            setText(message);
            setPhotos(sent.photos);
            setPost(sent.post);
        };
        setSending({
            fromShop: false,
            text: message,
            photos: [...photos.map((photo) => photo.url), ...(post?.imageUrl ? [post.imageUrl] : [])],
            post: post ? { caption: post.caption } : null,
            debug: null,
        });
        setText("");
        setPhotos([]);
        setPost(null);
        router.post(
            route("settings.ai.test.store"),
            {
                text: message,
                ...(sent.photos.length > 0 ? { photos: sent.photos.map((photo) => photo.file) } : {}),
                ...(sent.post ? { post: sent.post.id, account: sent.post.account } : {}),
            },
            {
                preserveScroll: true,
                preserveState: true,
                // Not answered (an error, or the day's last message was already used): the words go back into the box.
                onSuccess: (page) => {
                    if ((page.props as unknown as Props).messages.length === before) {
                        restore();
                    } else {
                        sent.photos.forEach((photo) => URL.revokeObjectURL(photo.url));
                    }
                },
                onError: restore,
                onHttpException: restore,
                onNetworkError: restore,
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
                            <span className="sheen flex size-14 items-center justify-center rounded-2xl bg-primary text-primary-fg" aria-hidden="true">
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
                                    <Bubble message={sending} />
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
                    {(photos.length > 0 || post !== null) && (
                        <div className="flex flex-wrap items-center gap-2 px-1 pb-3">
                            {photos.map((photo) => (
                                <Attached key={photo.url} src={photo.url} onRemove={() => setPhotos((current) => current.filter((other) => other.url !== photo.url))} />
                            ))}
                            {post !== null && (
                                <>
                                    <Attached src={post.imageUrl} onRemove={() => setPost(null)} />
                                    <p className="line-clamp-2 min-w-0 flex-1 text-footnote text-fg-2">{post.caption ?? t("Post without a caption")}</p>
                                </>
                            )}
                        </div>
                    )}
                    <div className="flex items-end gap-2">
                        <input
                            ref={fileInput}
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            multiple
                            hidden
                            onChange={(event) => {
                                void addPhotos(Array.from(event.target.files ?? []));
                                event.target.value = "";
                            }}
                        />
                        <button
                            type="button"
                            onClick={() => fileInput.current?.click()}
                            disabled={sending !== null || left === 0 || photos.length >= MAX_PHOTOS}
                            aria-label={t("Add a photo")}
                            title={t("Add a photo")}
                            className="pressable flex size-11 shrink-0 items-center justify-center rounded-full bg-surface-2 text-fg-2 shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3 disabled:pointer-events-none disabled:opacity-40"
                        >
                            <ImagePlus className="size-5" aria-hidden="true" />
                        </button>
                        {accounts.length > 0 && (
                            <button
                                type="button"
                                onClick={() => setPicking(true)}
                                disabled={sending !== null || left === 0}
                                aria-label={t("Share a post")}
                                title={t("Share a post")}
                                className="pressable flex size-11 shrink-0 items-center justify-center rounded-full bg-surface-2 text-fg-2 shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3 disabled:pointer-events-none disabled:opacity-40"
                            >
                                <Images className="size-5" aria-hidden="true" />
                            </button>
                        )}
                        <textarea
                            value={text}
                            rows={Math.min(5, Math.max(1, text.split("\n").length))}
                            maxLength={1000}
                            disabled={left === 0}
                            placeholder={left === 0 ? t("No test messages left today") : t("Write as a buyer…")}
                            aria-label={t("Write as a buyer…")}
                            onChange={(event) => setText(event.target.value)}
                            onPaste={(event) => {
                                const files = Array.from(event.clipboardData.files).filter((file) => file.type.startsWith("image/"));

                                if (files.length > 0) {
                                    event.preventDefault();
                                    void addPhotos(files);
                                }
                            }}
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
                            disabled={(text.trim() === "" && photos.length === 0 && post === null) || sending !== null || left === 0}
                            aria-label={t("Send")}
                            className="pressable sheen flex size-11 shrink-0 items-center justify-center rounded-full bg-primary text-primary-fg transition-opacity disabled:pointer-events-none disabled:opacity-40"
                        >
                            <ArrowUp className="size-5" strokeWidth={2.4} aria-hidden="true" />
                        </button>
                    </div>
                    <p className="px-1 pt-2 text-caption text-fg-3 tabular-nums">
                        {t(":left of :limit test messages left today. They don’t use your plan’s AI replies.", { left: formatCount(left), limit: formatCount(limit) })}
                    </p>
                </form>
            </section>

            <Sheet open={picking} onOpenChange={setPicking} title={t("Share a post")} description={t("Pick a post, as if a buyer sent it to you.")}>
                <PostPicker
                    accounts={accounts}
                    onPick={(picked) => {
                        setPhotos([]);
                        setPost(picked);
                        setPicking(false);
                    }}
                />
            </Sheet>
        </Page>
    );
}

function Attached({ src, onRemove }: { src: string | null; onRemove: () => void }) {
    const t = useT();

    return (
        <span className="relative size-16 shrink-0">
            {src ? <img src={src} alt="" className="size-full rounded-lg object-cover shadow-[inset_0_0_0_1px_var(--line)]" /> : <span className="flex size-full items-center justify-center rounded-lg bg-surface-2 text-fg-3"><Images className="size-5" aria-hidden="true" /></span>}
            <button type="button" onClick={onRemove} aria-label={t("Remove")} className="pressable absolute -top-2 -right-2 flex size-6 items-center justify-center rounded-full bg-fg text-surface after:absolute after:-inset-2.5">
                <X className="size-3.5" aria-hidden="true" />
            </button>
        </span>
    );
}

/** The posts of the connected accounts, newest first, a page at a time. */
function PostPicker({ accounts, onPick }: { accounts: Account[]; onPick: (post: FeedPost & { account: number }) => void }) {
    const t = useT();
    const [account, setAccount] = useState(accounts[0]?.id ?? 0);
    const [items, setItems] = useState<FeedPost[]>([]);
    const [after, setAfter] = useState<string | null>(null);
    const [next, setNext] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        setError(null);

        fetch(route("posts.feed", { account, limit: 24, ...(after ? { after } : {}) }, false), { headers: { Accept: "application/json" }, signal: controller.signal })
            .then(async (response) => {
                const body = (await response.json()) as { items?: FeedPost[]; next?: string | null; message?: string };

                if (!response.ok || !body.items) {
                    throw new Error(body.message ?? "");
                }

                const page = body.items;
                setItems((current) => (after ? [...current, ...page] : page));
                setNext(body.next ?? null);
            })
            .catch((failure: Error) => {
                if (failure.name !== "AbortError") {
                    setError(failure.message || t("Instagram or Facebook did not answer. Try again in a minute."));
                }
            })
            .finally(() => {
                if (!controller.signal.aborted) {
                    setLoading(false);
                }
            });

        return () => controller.abort();
    }, [account, after, t]);

    return (
        <div className="flex flex-col gap-4">
            {accounts.length > 1 && (
                <div className="flex flex-wrap gap-2">
                    {accounts.map((option) => (
                        <button
                            key={option.id}
                            type="button"
                            aria-pressed={option.id === account}
                            onClick={() => {
                                if (option.id !== account) {
                                    setItems([]);
                                    setNext(null);
                                    setAfter(null);
                                    setAccount(option.id);
                                }
                            }}
                            className={cn("pressable min-h-11 min-w-0 rounded-full px-4 text-footnote font-medium", option.id === account ? "bg-primary text-primary-fg" : "bg-surface-2 text-fg shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3")}
                        >
                            {option.provider === "instagram" ? "Instagram" : "Facebook"} · {option.name}
                        </button>
                    ))}
                </div>
            )}

            {error !== null && <p className="text-footnote text-fg-2" role="alert">{error}</p>}
            {!loading && error === null && items.length === 0 && <p className="text-footnote text-fg-2">{t("This account has no posts yet.")}</p>}

            <ul className="grid grid-cols-3 gap-2">
                {items.map((item) => (
                    <li key={item.id}>
                        <button type="button" onClick={() => onPick({ id: item.id, caption: item.caption, imageUrl: item.imageUrl, account })} className="pressable flex w-full flex-col gap-1.5 rounded-lg text-left">
                            {item.imageUrl ? (
                                <img src={item.imageUrl} alt="" loading="lazy" className="aspect-square w-full rounded-lg object-cover shadow-[inset_0_0_0_1px_var(--line)]" />
                            ) : (
                                <span className="flex aspect-square w-full items-center justify-center rounded-lg bg-surface-2 text-fg-3"><Images className="size-6" aria-hidden="true" /></span>
                            )}
                            <span className="line-clamp-2 px-0.5 text-caption text-fg-2">{item.caption ?? t("Post without a caption")}</span>
                        </button>
                    </li>
                ))}
                {loading && items.length === 0 && Array.from({ length: 6 }, (_, index) => <li key={index} className="aspect-square animate-pulse rounded-lg bg-surface-2" aria-hidden="true" />)}
            </ul>

            {next !== null && (
                <Button variant="secondary" size="sm" loading={loading} onClick={() => setAfter(next)}>
                    {t("Show more")}
                </Button>
            )}
        </div>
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
            {message.post && (
                <p className="flex max-w-full items-start gap-1.5 px-1 text-caption text-fg-3">
                    <Images className="mt-px size-3.5 shrink-0" aria-hidden="true" />
                    <span className="line-clamp-2 min-w-0">{t("Shared a post")}{message.post.caption ? `: ${message.post.caption}` : ""}</span>
                </p>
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
            {debug.recognised && (
                <div className="flex items-start gap-2 rounded-lg bg-surface-2 px-2.5 py-1.5 text-caption text-fg shadow-[inset_0_0_0_1px_var(--line)]">
                    <ScanSearch className="mt-px size-3.5 shrink-0 text-fg-2" aria-hidden="true" />
                    <div className="min-w-0">
                        <p>
                            <span className="font-semibold">{debug.recognised.products.length > 0 ? t("Product it recognised:") : t("It did not recognise a product from your catalog.")}</span> {debug.recognised.products.join(", ")}
                        </p>
                        {debug.recognised.seen && <p className="text-fg-2">{t("What it saw:")} {debug.recognised.seen}</p>}
                    </div>
                </div>
            )}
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
