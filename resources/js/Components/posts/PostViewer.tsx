import { confirmDialog } from "@/Components/ui/Dialogs";
import * as Dialog from "@radix-ui/react-dialog";
import * as DropdownMenu from "@radix-ui/react-dropdown-menu";
import { Link } from "@inertiajs/react";
import {
    ChartColumn,
    Check,
    ChevronLeft,
    ChevronRight,
    ExternalLink,
    Heart,
    Mail,
    Link2,
    MessageCircle,
    MessageCircleOff,
    MoreHorizontal,
    Pencil,
    Send,
    ThumbsUp,
    Trash2,
    X,
} from "lucide-react";
import { motion, useReducedMotion } from "motion/react";
import { useCallback, useEffect, useRef, useState, type ReactNode } from "react";
import { Button } from "@/Components/ui/Button";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { spring } from "@/lib/motion";
import type { FeedAccount, FeedPost, FeedProduct } from "./AccountFeed";
import { PostStatsSheet } from "./PostStatsSheet";
import { PrivateMessageSheet } from "./PrivateMessageSheet";
import { ProductPicker } from "./ProductPicker";
import { send } from "./request";
import { Avatar, relativeTime } from "./shared";

export interface Comment {
    id: string;
    author: string | null;
    avatar: string | null;
    text: string;
    time: string | null;
    likes: number;
    liked: boolean | null;
    hidden: boolean;
    own: boolean;
    /** Whether they were sent a direct message; missing on the shop's own comments and for a team member without chats. */
    dm?: {
        state: "sent" | "open" | "late";
        at: string | null;
        automatic: boolean;
        chat: number | null;
    } | null;
    replies: Comment[];
}

interface Media {
    type: "image" | "video";
    url: string;
    poster: string | null;
}

interface Opened {
    media: Media[];
    liked: boolean | null;
    commentsEnabled: boolean | null;
    comments: Comment[];
    next: string | null;
}

/**
 * One post opened in a window, laid out as Instagram and Facebook show it: the photos or video, the text, the
 * comments with their replies, and everything Meta lets an app do with them. What Meta keeps to its own apps opens
 * there.
 */
export function PostViewer({
    post,
    account,
    picture,
    products,
    canDelete,
    onClose,
    onChange,
    onRemoved,
}: {
    post: FeedPost;
    account: FeedAccount;
    picture: string | null;
    products: FeedProduct[];
    canDelete: boolean;
    onClose: () => void;
    onChange: (change: Partial<FeedPost>) => void;
    onRemoved: () => void;
}) {
    const t = useT();
    const locale = useLocale();
    const reduceMotion = useReducedMotion();
    const isInstagram = account.provider === "instagram";
    const [opened, setOpened] = useState<Opened | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState("");
    const [replyTo, setReplyTo] = useState<Comment | null>(null);
    /** The commenter being written to privately, in a window of its own; kept while it closes. */
    const [writeTo, setWriteTo] = useState<Comment | null>(null);
    const [writeOpen, setWriteOpen] = useState(false);
    const [editing, setEditing] = useState<string | null>(null);
    const [statsOpen, setStatsOpen] = useState(false);
    const [slide, setSlide] = useState(0);
    const [copied, setCopied] = useState(false);
    const composer = useRef<HTMLTextAreaElement>(null);
    const caption = post.caption?.trim() ?? "";
    const target = { account: account.id, post: post.id };
    const commentsOff = opened?.commentsEnabled === false;
    // Meta lets an app delete only the Facebook posts it made itself, and Instagram posts only with a permission we do
    // not ask for (instagram_manage_contents).
    const deletable = canDelete && (account.isDemo || (!isInstagram && post.fromApp));

    const fail = useCallback(
        (problem: unknown) =>
            setError(
                problem instanceof Error && problem.message
                    ? problem.message
                    : t("That did not work. Try again."),
            ),
        [t],
    );

    const load = useCallback(
        async (after: string | null) => {
            setLoading(true);
            setError(null);

            try {
                const body = await send<Opened>(
                    "GET",
                    route("posts.open", {
                        account: account.id,
                        post: post.id,
                        ...(after ? { after } : {}),
                    }),
                );

                setOpened((current) =>
                    after && current
                        ? {
                              ...current,
                              comments: [...current.comments, ...body.comments],
                              next: body.next,
                          }
                        : body,
                );
            } catch (problem) {
                fail(problem);
            } finally {
                setLoading(false);
            }
        },
        [account.id, post.id, fail],
    );

    useEffect(() => {
        void load(null);
    }, [load]);

    /** Runs one action; true when it worked. */
    const act = async (action: () => Promise<void>) => {
        setBusy(true);
        setError(null);

        try {
            await action();

            return true;
        } catch (problem) {
            fail(problem);

            return false;
        } finally {
            setBusy(false);
        }
    };

    const submit = async () => {
        const text = message.trim();

        if (text === "" || busy) {
            return;
        }

        const sent = await act(async () => {
            const body = await send<{
                comments: Comment[];
                next: string | null;
            }>(
                "POST",
                route("posts.comments.store"),
                {
                    ...target,
                    comment: replyTo?.id ?? null,
                    message: text,
                },
            );
            setOpened((current) => current && { ...current, ...body });
        });

        if (sent) {
            setMessage("");
            setReplyTo(null);

            if (post.comments !== null) {
                onChange({ comments: post.comments + 1 });
            }
        }
    };

    const reply = (parent: Comment, to: Comment) => {
        setReplyTo(parent);
        // Instagram threads are one level deep: answering a reply names its writer.
        setMessage(
            isInstagram && to.id !== parent.id && to.author
                ? `@${to.author} `
                : "",
        );
        composer.current?.focus();
    };

    const writePrivately = (to: Comment) => {
        setWriteTo(to);
        setWriteOpen(true);
    };

    const rewriteComments = (change: (comment: Comment) => Comment | null) => {
        const walk = (list: Comment[]): Comment[] =>
            list.flatMap((comment) => {
                const next = change(comment);

                return next ? [{ ...next, replies: walk(next.replies) }] : [];
            });

        setOpened(
            (current) =>
                current && { ...current, comments: walk(current.comments) },
        );
    };

    const changeComment = (
        comment: Comment,
        change: { hidden?: boolean; liked?: boolean },
    ) =>
        act(async () => {
            await send("PATCH", route("posts.comments.update"), {
                ...target,
                comment: comment.id,
                ...change,
            });
            rewriteComments((item) =>
                item.id === comment.id
                    ? {
                          ...item,
                          ...change,
                          likes:
                              change.liked === undefined
                                  ? item.likes
                                  : item.likes + (change.liked ? 1 : -1),
                      }
                    : item,
            );
        });

    const deleteComment = async (comment: Comment) => {
        if (
            await confirmDialog({
                message: t("Delete this comment? It cannot be undone."),
                confirmLabel: t("Delete"),
            })
        ) {
            void act(async () => {
                await send("DELETE", route("posts.comments.destroy"), {
                    ...target,
                    comment: comment.id,
                });
                rewriteComments((item) =>
                    item.id === comment.id ? null : item,
                );

                if (post.comments !== null) {
                    onChange({
                        comments: Math.max(
                            0,
                            post.comments - 1 - comment.replies.length,
                        ),
                    });
                }
            });
        }
    };

    const changePost = (change: {
        liked?: boolean;
        commentsEnabled?: boolean;
        caption?: string;
    }) =>
        act(async () => {
            await send("PATCH", route("posts.change"), {
                ...target,
                ...change,
            });

            if (change.caption !== undefined) {
                onChange({ caption: change.caption });
            }

            if (change.liked !== undefined && post.likes !== null) {
                onChange({ likes: post.likes + (change.liked ? 1 : -1) });
            }

            setOpened((current) => current && { ...current, ...change });
        });

    const deletePost = async () => {
        const question = isInstagram
            ? t("Delete this post from Instagram? It cannot be undone.")
            : t("Delete this post from Facebook? It cannot be undone.");

        if (await confirmDialog({ message: question, confirmLabel: t("Delete") })) {
            void act(async () => {
                await send("DELETE", route("posts.remove"), target);
                onRemoved();
            });
        }
    };

    const copyLink = async () => {
        if (post.permalink) {
            await navigator.clipboard.writeText(post.permalink);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 2000);
        }
    };

    // Until the post's own media arrives (and on demo accounts), the feed's pictures stand in.
    const media: Media[] = opened?.media.length
        ? opened.media
        : (post.imageUrls.length
              ? post.imageUrls
              : post.imageUrl
                ? [post.imageUrl]
                : []
          ).map((url) => ({ type: "image", url, poster: null }));
    const photo = Math.max(0, Math.min(slide, media.length - 1));
    const placeholder = replyTo ? t("Write a reply…") : t("Add a comment…");
    const appName = isInstagram
        ? t("Open on Instagram")
        : t("Open on Facebook");

    return (
        <Dialog.Root open onOpenChange={(open) => !open && onClose()}>
            <Dialog.Portal forceMount>
                <Dialog.Overlay asChild forceMount>
                    <motion.div
                        className="fixed inset-0 z-50 bg-[var(--scrim)]"
                        initial={{ opacity: 0 }}
                        animate={{ opacity: 1 }}
                        exit={{ opacity: 0 }}
                        transition={{ duration: 0.18 }}
                    />
                </Dialog.Overlay>
                <Dialog.Content
                    forceMount
                    aria-describedby={undefined}
                    onClick={(event) => {
                        if (event.target === event.currentTarget) {
                            onClose();
                        }
                    }}
                    className="pointer-events-none fixed inset-0 z-50 flex items-center justify-center outline-none md:p-6"
                >
                    <motion.div
                        initial={{
                            opacity: 0,
                            scale: reduceMotion ? 1 : 0.97,
                        }}
                        animate={{ opacity: 1, scale: 1 }}
                        exit={{ opacity: 0, scale: reduceMotion ? 1 : 0.97 }}
                        transition={spring.default}
                        className={cn(
                            "scroll-area pointer-events-auto flex h-dvh w-full flex-col overflow-y-auto bg-surface shadow-sheet md:h-[min(88dvh,50rem)] md:overflow-hidden md:rounded-xl",
                            media.length > 0
                                ? "md:grid md:max-w-6xl md:grid-cols-[minmax(0,1fr)_25rem] md:grid-rows-[auto_minmax(0,1fr)_auto]"
                                : "md:max-w-xl",
                        )}
                    >
                        <Dialog.Title className="sr-only">
                            {t("Post by :name", { name: account.name })}
                        </Dialog.Title>

                        <header
                            className={cn(
                                "sticky top-0 z-10 flex shrink-0 items-center gap-2.5 border-b border-separator bg-surface px-3.5 py-2.5 pt-[max(0.625rem,var(--safe-top))] md:static md:row-start-1 md:pt-2.5",
                                media.length > 0 && "md:col-start-2",
                            )}
                        >
                            <Avatar
                                account={account}
                                picture={picture}
                                className="size-8"
                            />
                            <div className="min-w-0 flex-1">
                                <p className="truncate text-footnote font-semibold text-fg">
                                    {account.name}
                                </p>
                                <p className="text-caption text-fg-3">
                                    {post.publishedAt &&
                                        relativeTime(post.publishedAt, locale)}
                                    {" · "}
                                    {isInstagram ? "Instagram" : "Facebook"}
                                    {account.isDemo && ` · ${t("Demo")}`}
                                </p>
                            </div>
                            <DropdownMenu.Root>
                                <DropdownMenu.Trigger
                                    aria-label={t("Post options")}
                                    className="pressable flex size-9 shrink-0 items-center justify-center rounded-full text-fg-2 hover:bg-fg/6 hover:text-fg"
                                >
                                    <MoreHorizontal className="size-5" />
                                </DropdownMenu.Trigger>
                                <DropdownMenu.Portal>
                                    <DropdownMenu.Content
                                        align="end"
                                        sideOffset={6}
                                        collisionPadding={12}
                                        className="z-[60] min-w-56 rounded-xl bg-surface p-1.5 shadow-[0_0_0_1px_var(--line),0_12px_32px_-8px_rgb(0_0_0/0.28)] outline-none"
                                    >
                                        {post.permalink && (
                                            <>
                                                <MenuItem
                                                    icon={<ExternalLink />}
                                                    onSelect={() =>
                                                        window.open(
                                                            post.permalink ??
                                                                "",
                                                            "_blank",
                                                            "noopener,noreferrer",
                                                        )
                                                    }
                                                >
                                                    {appName}
                                                </MenuItem>
                                                <MenuItem
                                                    icon={<Link2 />}
                                                    onSelect={() =>
                                                        void copyLink()
                                                    }
                                                >
                                                    {t("Copy link")}
                                                </MenuItem>
                                            </>
                                        )}
                                        <MenuItem
                                            icon={<ChartColumn />}
                                            onSelect={() => setStatsOpen(true)}
                                        >
                                            {t("Stats")}
                                        </MenuItem>
                                        {!isInstagram && post.fromApp && (
                                            <MenuItem
                                                icon={<Pencil />}
                                                onSelect={() =>
                                                    setEditing(caption)
                                                }
                                            >
                                                {t("Edit text")}
                                            </MenuItem>
                                        )}
                                        {opened?.commentsEnabled != null && (
                                            <MenuItem
                                                icon={
                                                    commentsOff ? (
                                                        <MessageCircle />
                                                    ) : (
                                                        <MessageCircleOff />
                                                    )
                                                }
                                                onSelect={() =>
                                                    void changePost({
                                                        commentsEnabled:
                                                            commentsOff,
                                                    })
                                                }
                                            >
                                                {commentsOff
                                                    ? t("Turn on comments")
                                                    : t("Turn off comments")}
                                            </MenuItem>
                                        )}
                                        {deletable && (
                                            <MenuItem
                                                icon={<Trash2 />}
                                                danger
                                                onSelect={deletePost}
                                            >
                                                {t("Delete post")}
                                            </MenuItem>
                                        )}
                                    </DropdownMenu.Content>
                                </DropdownMenu.Portal>
                            </DropdownMenu.Root>
                            <Dialog.Close
                                aria-label={t("Close")}
                                className="pressable flex size-9 shrink-0 items-center justify-center rounded-full bg-surface-2 text-fg-2 hover:text-fg"
                            >
                                <X className="size-4.5" />
                            </Dialog.Close>
                        </header>

                        {media.length > 0 && (
                            <MediaStage
                                media={media}
                                index={photo}
                                onIndex={setSlide}
                            />
                        )}

                        <div
                            className={cn(
                                "scroll-area flex flex-col gap-4 px-3.5 py-3 md:min-h-0 md:flex-1 md:overflow-y-auto md:row-start-2",
                                media.length > 0 && "md:col-start-2",
                            )}
                        >
                            {editing !== null ? (
                                <div className="flex flex-col gap-2">
                                    <textarea
                                        value={editing}
                                        onChange={(event) =>
                                            setEditing(event.target.value)
                                        }
                                        rows={5}
                                        aria-label={t("Edit text")}
                                        className="w-full rounded-lg bg-fg/4.5 p-2.5 text-footnote text-fg outline-none focus-visible:outline-2 focus-visible:outline-accent"
                                    />
                                    <div className="flex gap-2">
                                        <Button
                                            size="sm"
                                            loading={busy}
                                            disabled={editing.trim() === ""}
                                            onClick={async () => {
                                                if (
                                                    await changePost({
                                                        caption: editing.trim(),
                                                    })
                                                ) {
                                                    setEditing(null);
                                                }
                                            }}
                                        >
                                            {t("Save")}
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            onClick={() => setEditing(null)}
                                        >
                                            {t("Cancel")}
                                        </Button>
                                    </div>
                                </div>
                            ) : (
                                caption !== "" && (
                                    <p className="text-footnote break-words whitespace-pre-line text-fg">
                                        {caption}
                                    </p>
                                )
                            )}

                            {products.length > 0 && (
                                <div className="flex flex-col gap-2">
                                    {media.length > 1 && (
                                        <p className="text-caption font-semibold text-fg-2">
                                            {t(
                                                "Products on photo :number of :count",
                                                {
                                                    number: photo + 1,
                                                    count: media.length,
                                                },
                                            )}
                                        </p>
                                    )}
                                    <ProductPicker
                                        key={photo}
                                        photo={photo}
                                        post={post}
                                        account={account}
                                        products={products}
                                        onChange={onChange}
                                        modal
                                    />
                                    {media.length > 1 && (
                                        <OtherPhotos
                                            media={media}
                                            current={photo}
                                            post={post}
                                            products={products}
                                            onSelect={setSlide}
                                        />
                                    )}
                                </div>
                            )}

                            <section
                                aria-label={t("Comments")}
                                className="flex flex-col gap-4 border-t border-separator pt-3"
                            >
                                {opened?.comments.map((comment) => (
                                    <Thread
                                        key={comment.id}
                                        comment={comment}
                                        busy={busy}
                                        onReply={reply}
                                        onWrite={writePrivately}
                                        profiles={
                                            isInstagram && !account.isDemo
                                        }
                                        onChange={changeComment}
                                        onDelete={deleteComment}
                                    />
                                ))}
                                {loading && (
                                    <div
                                        aria-hidden="true"
                                        className="flex flex-col gap-3"
                                    >
                                        {[0, 1].map((row) => (
                                            <div
                                                key={row}
                                                className="flex gap-2.5"
                                            >
                                                <div className="size-8 shrink-0 animate-pulse rounded-full bg-surface-2" />
                                                <div className="flex flex-1 flex-col gap-1.5 pt-1">
                                                    <div className="h-2.5 w-2/3 animate-pulse rounded-full bg-surface-2" />
                                                    <div className="h-2 w-1/4 animate-pulse rounded-full bg-surface-2" />
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                )}
                                {!loading && opened?.comments.length === 0 && (
                                    <p className="py-4 text-center text-footnote text-fg-3">
                                        {t("No comments yet")}
                                    </p>
                                )}
                                {!loading && opened?.next && (
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={() => void load(opened.next)}
                                    >
                                        {t("More comments")}
                                    </Button>
                                )}
                            </section>
                        </div>

                        <footer
                            className={cn(
                                "sticky bottom-0 mt-auto flex shrink-0 flex-col gap-2 border-t border-separator bg-surface px-3.5 py-2.5 pb-[max(0.625rem,var(--safe-bottom))] md:static md:row-start-3 md:pb-2.5",
                                media.length > 0 && "md:col-start-2",
                            )}
                        >
                            <div className="flex items-center gap-1">
                                {opened?.liked != null && (
                                    <Action
                                        label={
                                            opened.liked
                                                ? t("Unlike")
                                                : t("Like")
                                        }
                                        pressed={opened.liked}
                                        onClick={() =>
                                            void changePost({
                                                liked: !opened.liked,
                                            })
                                        }
                                    >
                                        <ThumbsUp
                                            className={cn(
                                                opened.liked &&
                                                    "fill-current text-accent",
                                            )}
                                        />
                                    </Action>
                                )}
                                <Action
                                    label={t("Comment")}
                                    onClick={() => {
                                        setReplyTo(null);
                                        composer.current?.focus();
                                    }}
                                >
                                    <MessageCircle />
                                </Action>
                                {post.permalink && (
                                    <Action
                                        label={t("Copy link")}
                                        onClick={() => void copyLink()}
                                    >
                                        <Send />
                                    </Action>
                                )}
                                <p className="ml-auto flex items-center gap-3 text-caption text-fg-3 tabular-nums">
                                    {copied && (
                                        <span role="status">
                                            {t("Link copied")}
                                        </span>
                                    )}
                                    {post.likes !== null && (
                                        <span className="flex items-center gap-1">
                                            <Heart
                                                className="size-3.5"
                                                aria-hidden="true"
                                            />
                                            {post.likes}
                                        </span>
                                    )}
                                    {post.comments !== null && (
                                        <span className="flex items-center gap-1">
                                            <MessageCircle
                                                className="size-3.5"
                                                aria-hidden="true"
                                            />
                                            {post.comments}
                                        </span>
                                    )}
                                </p>
                            </div>

                            {error !== null && (
                                <p
                                    role="alert"
                                    className="flex flex-wrap items-center gap-x-2 text-footnote text-danger"
                                >
                                    {error}
                                    {opened === null && (
                                        <button
                                            type="button"
                                            onClick={() => void load(null)}
                                            className="font-semibold underline"
                                        >
                                            {t("Try again")}
                                        </button>
                                    )}
                                </p>
                            )}

                            {replyTo && (
                                <p className="flex items-center gap-2 text-caption text-fg-2">
                                    {t("Replying to :name", {
                                        name: replyTo.author ?? "",
                                    })}
                                    <button
                                        type="button"
                                        aria-label={t("Cancel")}
                                        onClick={() => {
                                            setReplyTo(null);
                                            setMessage("");
                                        }}
                                        className="pressable flex size-5 items-center justify-center rounded hover:bg-fg/10"
                                    >
                                        <X className="size-3.5" />
                                    </button>
                                </p>
                            )}

                            {commentsOff ? (
                                <p className="py-1 text-footnote text-fg-3">
                                    {t("Comments are turned off for this post.")}
                                </p>
                            ) : (
                                <form
                                    onSubmit={(event) => {
                                        event.preventDefault();
                                        void submit();
                                    }}
                                    className="flex items-end gap-2"
                                >
                                    <textarea
                                        ref={composer}
                                        value={message}
                                        onChange={(event) =>
                                            setMessage(event.target.value)
                                        }
                                        onKeyDown={(event) => {
                                            if (
                                                event.key === "Enter" &&
                                                !event.shiftKey &&
                                                !event.nativeEvent.isComposing
                                            ) {
                                                event.preventDefault();
                                                void submit();
                                            }
                                        }}
                                        rows={1}
                                        maxLength={2000}
                                        placeholder={placeholder}
                                        aria-label={placeholder}
                                        className="field-sizing-content max-h-28 min-h-10 min-w-0 flex-1 resize-none rounded-lg bg-fg/4.5 px-3 py-2.5 text-footnote text-fg outline-none placeholder:text-fg-3 focus-visible:outline-2 focus-visible:outline-accent"
                                    />
                                    <Button
                                        type="submit"
                                        size="sm"
                                        loading={busy}
                                        disabled={message.trim() === ""}
                                    >
                                        {t("Send")}
                                    </Button>
                                </form>
                            )}
                        </footer>
                    </motion.div>
                    <PostStatsSheet
                        open={statsOpen}
                        onOpenChange={setStatsOpen}
                        post={post}
                        account={account}
                    />
                    {writeTo && (
                        <PrivateMessageSheet
                            key={writeTo.id}
                            open={writeOpen}
                            onOpenChange={setWriteOpen}
                            comment={writeTo}
                            account={account}
                            postId={post.id}
                            onSent={(body) =>
                                setOpened(
                                    (current) =>
                                        current && { ...current, ...body },
                                )
                            }
                        />
                    )}
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}

/** The post's photos and videos, one at a time, like a carousel. */
function MediaStage({
    media,
    index,
    onIndex,
}: {
    media: Media[];
    index: number;
    onIndex: (index: number) => void;
}) {
    const t = useT();
    const current = media[index];

    return (
        <div
            className="relative aspect-square shrink-0 bg-black md:col-start-1 md:row-span-3 md:row-start-1 md:aspect-auto md:min-h-0"
            onKeyDown={(event) => {
                if (event.key === "ArrowLeft") {
                    onIndex(Math.max(0, index - 1));
                } else if (event.key === "ArrowRight") {
                    onIndex(Math.min(media.length - 1, index + 1));
                }
            }}
        >
            {current.type === "video" ? (
                <video
                    key={current.url}
                    src={current.url}
                    poster={current.poster ?? undefined}
                    controls
                    playsInline
                    className="absolute inset-0 size-full object-contain"
                />
            ) : (
                // A new element for each photo, so the one before never stands in while this one loads.
                <img
                    key={current.url}
                    src={current.url}
                    alt=""
                    className="absolute inset-0 size-full object-contain"
                />
            )}
            {media.length > 1 && (
                <>
                    <span className="absolute top-3 right-3 rounded-full bg-black/60 px-2 py-1 text-caption font-semibold text-white tabular-nums">
                        {index + 1} / {media.length}
                    </span>
                    {[-1, 1].map((step) => (
                        <button
                            key={step}
                            type="button"
                            aria-label={step < 0 ? t("Previous") : t("Next")}
                            disabled={
                                step < 0
                                    ? index === 0
                                    : index === media.length - 1
                            }
                            onClick={() => onIndex(index + step)}
                            className={cn(
                                "pressable absolute top-1/2 flex size-9 -translate-y-1/2 items-center justify-center rounded-full bg-black/60 text-white transition-opacity duration-150 disabled:opacity-0",
                                step < 0 ? "left-3" : "right-3",
                            )}
                        >
                            {step < 0 ? (
                                <ChevronLeft className="size-5" />
                            ) : (
                                <ChevronRight className="size-5" />
                            )}
                        </button>
                    ))}
                </>
            )}
        </div>
    );
}

/** What the other photos of a carousel are tagged with; pressing one goes to that photo. */
function OtherPhotos({
    media,
    current,
    post,
    products,
    onSelect,
}: {
    media: Media[];
    current: number;
    post: FeedPost;
    products: FeedProduct[];
    onSelect: (index: number) => void;
}) {
    const t = useT();

    return (
        <ul className="flex flex-col gap-1">
            {media.map((item, index) => {
                const names = post.productTags
                    .filter((tag) => tag.photo === index)
                    .flatMap((tag) =>
                        products.filter(
                            (product) => product.id === tag.productId,
                        ),
                    )
                    .map((product) => product.name);
                const thumbnail = item.type === "video" ? item.poster : item.url;

                return (
                    index !== current && (
                        <li key={item.url}>
                            <button
                                type="button"
                                onClick={() => onSelect(index)}
                                aria-label={t("Go to photo :number", {
                                    number: index + 1,
                                })}
                                className="pressable flex w-full items-center gap-2 rounded-lg p-1 text-left hover:bg-fg/4.5"
                            >
                                <span className="size-9 shrink-0 overflow-hidden rounded-md bg-surface-2">
                                    {thumbnail && (
                                        <img
                                            src={thumbnail}
                                            alt=""
                                            className="size-full object-cover"
                                        />
                                    )}
                                </span>
                                <span
                                    className={cn(
                                        "min-w-0 flex-1 text-caption text-pretty",
                                        names.length
                                            ? "text-fg"
                                            : "text-fg-3",
                                    )}
                                >
                                    {names.length
                                        ? names.join(", ")
                                        : t("No product chosen")}
                                </span>
                            </button>
                        </li>
                    )
                );
            })}
        </ul>
    );
}

/** A comment and the replies under it. */
function Thread({
    comment,
    busy,
    onReply,
    onWrite,
    profiles,
    onChange,
    onDelete,
}: {
    comment: Comment;
    busy: boolean;
    onReply: (parent: Comment, to: Comment) => void;
    onWrite: (to: Comment) => void;
    /** Authors are Instagram usernames, so their profile can be opened. */
    profiles: boolean;
    onChange: (
        comment: Comment,
        change: { hidden?: boolean; liked?: boolean },
    ) => void;
    onDelete: (comment: Comment) => void;
}) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const count = comment.replies.length;
    // A reply just written shows without another press.
    const newest = comment.replies[count - 1];
    const expanded = open || count <= 2 || newest?.own === true;

    return (
        <div className="flex flex-col gap-3">
            <CommentRow
                comment={comment}
                busy={busy}
                onReply={() => onReply(comment, comment)}
                onWrite={onWrite}
                profiles={profiles}
                onChange={onChange}
                onDelete={onDelete}
            />
            {count > 0 && (
                <div className="ml-10.5 flex flex-col gap-3">
                    {expanded ? (
                        comment.replies.map((reply) => (
                            <CommentRow
                                key={reply.id}
                                comment={reply}
                                busy={busy}
                                small
                                onReply={() => onReply(comment, reply)}
                                onWrite={onWrite}
                                profiles={profiles}
                                onChange={onChange}
                                onDelete={onDelete}
                            />
                        ))
                    ) : (
                        <button
                            type="button"
                            onClick={() => setOpen(true)}
                            className="self-start text-caption font-semibold text-fg-3 hover:text-fg"
                        >
                            {t("View replies (:count)", { count })}
                        </button>
                    )}
                </div>
            )}
        </div>
    );
}

function CommentRow({
    comment,
    busy,
    small = false,
    onReply,
    onWrite,
    profiles,
    onChange,
    onDelete,
}: {
    comment: Comment;
    busy: boolean;
    small?: boolean;
    onReply: () => void;
    onWrite: (to: Comment) => void;
    profiles: boolean;
    onChange: (
        comment: Comment,
        change: { hidden?: boolean; liked?: boolean },
    ) => void;
    onDelete: (comment: Comment) => void;
}) {
    const t = useT();
    const locale = useLocale();
    const author = comment.author ?? t("Someone");
    const link =
        "font-semibold hover:text-fg disabled:opacity-50 min-h-6 text-caption";

    return (
        <div className="flex gap-2.5">
            {comment.avatar ? (
                <img
                    src={comment.avatar}
                    alt=""
                    className={cn(
                        "shrink-0 rounded-full bg-surface-2 object-cover",
                        small ? "size-6" : "size-8",
                    )}
                />
            ) : (
                <span
                    aria-hidden="true"
                    className={cn(
                        "flex shrink-0 items-center justify-center rounded-full bg-surface-2 text-caption font-semibold text-fg-2 uppercase",
                        small ? "size-6" : "size-8",
                    )}
                >
                    {[...author][0]}
                </span>
            )}
            <div className="min-w-0 flex-1">
                <p
                    className={cn(
                        "text-footnote break-words whitespace-pre-line text-fg",
                        comment.hidden && "opacity-50",
                    )}
                >
                    <span className="mr-1.5 font-semibold">{author}</span>
                    {comment.text}
                </p>
                <div className="flex flex-wrap items-center gap-x-3 text-caption text-fg-3">
                    {comment.time && (
                        <span>{relativeTime(comment.time, locale)}</span>
                    )}
                    {comment.likes > 0 && (
                        <span className="tabular-nums">
                            {t(":count likes", { count: comment.likes })}
                        </span>
                    )}
                    {comment.liked !== null && (
                        <button
                            type="button"
                            disabled={busy}
                            aria-pressed={comment.liked}
                            onClick={() =>
                                onChange(comment, { liked: !comment.liked })
                            }
                            className={cn(link, comment.liked && "text-accent")}
                        >
                            {t("Like")}
                        </button>
                    )}
                    <button type="button" onClick={onReply} className={link}>
                        {t("Reply")}
                    </button>
                    {!comment.own && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() =>
                                onChange(comment, { hidden: !comment.hidden })
                            }
                            className={link}
                        >
                            {comment.hidden ? t("Unhide") : t("Hide")}
                        </button>
                    )}
                    <button
                        type="button"
                        disabled={busy}
                        onClick={() => onDelete(comment)}
                        className={cn(link, "hover:text-danger")}
                    >
                        {t("Delete")}
                    </button>
                    {comment.hidden && <span>{t("Hidden")}</span>}
                </div>
                {comment.dm && (
                    <DirectMessage
                        dm={comment.dm}
                        username={profiles ? comment.author : null}
                        onWrite={() => onWrite(comment)}
                    />
                )}
            </div>
        </div>
    );
}

/** Whether the commenter was sent a direct message: the mark, with their chat behind it, or the way to write one. */
function DirectMessage({
    dm,
    username,
    onWrite,
}: {
    dm: NonNullable<Comment["dm"]>;
    /** On Instagram: their profile, to write from the app once Meta no longer allows it from here. */
    username: string | null;
    onWrite: () => void;
}) {
    const t = useT();
    const locale = useLocale();

    if (dm.state === "open") {
        return (
            <button
                type="button"
                onClick={onWrite}
                className="pressable mt-1 flex min-h-7 items-center gap-1.5 rounded-full bg-accent/10 px-2.5 text-caption font-semibold text-accent"
            >
                <Mail className="size-3.5 shrink-0" aria-hidden="true" />
                {t("Write privately")}
            </button>
        );
    }

    if (dm.state === "late") {
        return (
            <div className="mt-1 flex flex-wrap items-center gap-x-2.5 gap-y-1 text-caption text-pretty text-fg-3">
                {t("Not messaged · 7 days have passed")}
                {username && (
                    <a
                        href={`https://www.instagram.com/${encodeURIComponent(username)}/`}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="pressable flex min-h-7 items-center gap-1.5 rounded-full bg-accent/10 px-2.5 font-semibold text-accent"
                    >
                        <ExternalLink
                            className="size-3.5 shrink-0"
                            aria-hidden="true"
                        />
                        {t("Write on Instagram")}
                    </a>
                )}
            </div>
        );
    }

    const mark = (
        <>
            <Check
                className="size-3.5 shrink-0"
                strokeWidth={3}
                aria-hidden="true"
            />
            {dm.automatic ? t("Messaged automatically") : t("Messaged")}
            {dm.at && (
                <span className="font-normal">
                    {relativeTime(dm.at, locale)}
                </span>
            )}
        </>
    );
    const look =
        "mt-1 flex min-h-7 w-fit items-center gap-1.5 rounded-full bg-success/10 px-2.5 text-caption font-semibold text-success";

    return dm.chat ? (
        <Link
            href={route("inbox.show", dm.chat)}
            title={t("Open chat")}
            className={cn("pressable", look)}
        >
            {mark}
            <ChevronRight className="size-3.5 shrink-0" aria-hidden="true" />
        </Link>
    ) : (
        <p className={look}>{mark}</p>
    );
}

function Action({
    label,
    pressed,
    onClick,
    children,
}: {
    label: string;
    pressed?: boolean;
    onClick: () => void;
    children: ReactNode;
}) {
    return (
        <button
            type="button"
            aria-label={label}
            aria-pressed={pressed}
            title={label}
            onClick={onClick}
            className="pressable flex size-10 items-center justify-center rounded-lg text-fg-2 transition-colors duration-150 hover:bg-fg/4.5 hover:text-fg [&_svg]:size-5"
        >
            {children}
        </button>
    );
}

function MenuItem({
    icon,
    danger = false,
    onSelect,
    children,
}: {
    icon: ReactNode;
    danger?: boolean;
    onSelect: () => void;
    children: ReactNode;
}) {
    return (
        <DropdownMenu.Item
            onSelect={onSelect}
            className={cn(
                "flex min-h-10 cursor-pointer items-center gap-2.5 rounded-lg px-2.5 text-callout outline-none select-none data-highlighted:bg-fg/6 [&_svg]:size-4.5 [&_svg]:shrink-0",
                danger ? "text-danger" : "text-fg",
            )}
        >
            {icon}
            {children}
        </DropdownMenu.Item>
    );
}
