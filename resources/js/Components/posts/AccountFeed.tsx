import {
    ChartColumn,
    CircleAlert,
    ExternalLink,
    Globe,
    Heart,
    Images,
    MessageCircle,
    Play,
    RotateCcw,
    Share2,
    Sparkles,
    Tag,
    ThumbsUp,
} from "lucide-react";
import { useCallback, useEffect, useId, useState } from "react";
import { PostStatsSheet } from "@/Components/posts/PostStatsSheet";
import { Button } from "@/Components/ui/Button";
import { cn } from "@/lib/cn";
import { xsrfToken } from "@/lib/realtime";
import { useLocale, useT } from "@/lib/i18n";

export interface FeedAccount {
    id: number;
    provider: "instagram" | "facebook";
    name: string;
    isDemo: boolean;
}

export interface FeedPost {
    id: string;
    caption: string | null;
    permalink: string | null;
    imageUrl: string | null;
    photos: number;
    video: boolean;
    publishedAt: string | null;
    likes: number | null;
    comments: number | null;
    shares: number | null;
    fromApp: boolean;
    productId: number | null;
}

export interface FeedProduct {
    id: number;
    name: string;
}

interface FeedState {
    items: FeedPost[];
    next: string | null;
    picture: string | null;
    loading: boolean;
    loaded: boolean;
    error: string | null;
}

const EMPTY: FeedState = {
    items: [],
    next: null,
    picture: null,
    loading: false,
    loaded: false,
    error: null,
};

/**
 * Everything on the shop's Instagram account or Facebook Page, shown as it looks there, ten posts at a time with
 * "Load more". Each account keeps what it loaded while switching between them.
 */
export function AccountFeed({
    accounts,
    products,
}: {
    accounts: FeedAccount[];
    products: FeedProduct[];
}) {
    const t = useT();
    const [activeId, setActiveId] = useState(accounts[0]?.id);
    const [feeds, setFeeds] = useState<Record<number, FeedState>>({});
    const account =
        accounts.find((item) => item.id === activeId) ?? accounts[0];
    const feed = (account && feeds[account.id]) ?? EMPTY;

    const load = useCallback(
        async (accountId: number, after: string | null) => {
            const update = (change: (state: FeedState) => FeedState) =>
                setFeeds((all) => ({
                    ...all,
                    [accountId]: change(all[accountId] ?? EMPTY),
                }));

            update((state) => ({ ...state, loading: true, error: null }));

            try {
                const response = await fetch(
                    route("posts.feed", {
                        account: accountId,
                        ...(after ? { after } : {}),
                    }),
                    {
                        headers: {
                            Accept: "application/json",
                            "X-Requested-With": "XMLHttpRequest",
                        },
                    },
                );
                const body = await response.json().catch(() => null);

                if (!response.ok || body === null) {
                    throw new Error(body?.message ?? "");
                }

                update((state) => {
                    const known = new Set(state.items.map((item) => item.id));
                    const fresh = (body.items as FeedPost[]).filter(
                        (item) => !known.has(item.id),
                    );

                    return {
                        items: after ? [...state.items, ...fresh] : fresh,
                        next: body.next,
                        picture: after ? state.picture : body.picture,
                        loading: false,
                        loaded: true,
                        error: null,
                    };
                });
            } catch (error) {
                update((state) => ({
                    ...state,
                    loading: false,
                    error:
                        error instanceof Error && error.message
                            ? error.message
                            : t("Could not load the posts. Try again."),
                }));
            }
        },
        [t],
    );

    useEffect(() => {
        if (account && !feeds[account.id]) {
            void load(account.id, null);
        }
    }, [account, feeds, load]);

    if (!account) {
        return null;
    }

    const firstLoad = !feed.loaded && feed.error === null;

    return (
        <div className="@container flex flex-col gap-4">
            {accounts.length > 1 && (
                <div
                    role="tablist"
                    aria-label={t("Account")}
                    className="flex gap-2 overflow-x-auto [scrollbar-width:none] sm:flex-wrap sm:overflow-visible"
                >
                    {accounts.map((item) => (
                        <button
                            key={item.id}
                            type="button"
                            role="tab"
                            aria-selected={item.id === account.id}
                            onClick={() => setActiveId(item.id)}
                            className={cn(
                                "pressable flex h-10 shrink-0 items-center gap-2 rounded-full pr-4 pl-1.5 text-footnote font-semibold ring-1 transition-colors duration-150 ring-inset",
                                item.id === account.id
                                    ? "bg-fg text-canvas ring-transparent"
                                    : "text-fg-2 ring-separator hover:bg-fg/4.5 hover:text-fg",
                            )}
                        >
                            <BrandMark
                                provider={item.provider}
                                className="size-7"
                            />
                            <span className="max-w-48 truncate">
                                {item.provider === "instagram"
                                    ? `@${item.name}`
                                    : item.name}
                            </span>
                        </button>
                    ))}
                </div>
            )}

            {firstLoad ? (
                <ul className={FEED_GRID} aria-hidden="true">
                    <PostSkeleton />
                    <PostSkeleton />
                </ul>
            ) : feed.items.length === 0 && feed.error === null ? (
                <div className="rounded-xl bg-surface px-6 py-12 text-center shadow-card">
                    <p className="text-headline text-fg">
                        {t("Nothing posted here yet")}
                    </p>
                    <p className="mx-auto mt-1.5 max-w-xs text-callout text-fg-2">
                        {account.isDemo
                            ? t(
                                  "This is a demo account: posts you make here show up in this list.",
                              )
                            : t(
                                  "Posts on this account show up here, also the ones made in Instagram or Facebook itself.",
                              )}
                    </p>
                </div>
            ) : (
                <ul className={FEED_GRID}>
                    {feed.items.map((post) => (
                        <li key={post.id}>
                            <SocialPost
                                post={post}
                                account={account}
                                picture={feed.picture}
                                products={products}
                            />
                        </li>
                    ))}
                </ul>
            )}

            {feed.error !== null && (
                <div
                    role="alert"
                    className="flex flex-col items-center gap-3 rounded-xl bg-surface px-6 py-6 text-center shadow-card"
                >
                    <p className="flex items-center gap-2 text-callout text-fg-2">
                        <CircleAlert
                            className="size-4.5 shrink-0 text-danger"
                            aria-hidden="true"
                        />
                        {feed.error}
                    </p>
                    <Button
                        size="sm"
                        variant="secondary"
                        icon={<RotateCcw className="size-4" />}
                        loading={feed.loading}
                        onClick={() =>
                            void load(
                                account.id,
                                feed.loaded ? feed.next : null,
                            )
                        }
                    >
                        {t("Try again")}
                    </Button>
                </div>
            )}

            {feed.loaded && feed.next !== null && feed.error === null && (
                <Button
                    variant="secondary"
                    fullWidth
                    loading={feed.loading}
                    onClick={() => void load(account.id, feed.next)}
                >
                    {t("Load more")}
                </Button>
            )}

            {feed.loaded &&
                feed.next === null &&
                feed.items.length > 0 &&
                feed.error === null && (
                    <p className="py-2 text-center text-footnote text-fg-3">
                        {t("That is everything on this account.")}
                    </p>
                )}
        </div>
    );
}

/** Posts side by side: two columns at any width, three once the column is wide enough to keep them readable. */
const FEED_GRID = "grid grid-cols-2 gap-2.5 @lg:gap-4 @4xl:grid-cols-3";

/**
 * A post as a compact card: who posted it and when, the photo as a square, the start of the text, and how people
 * reacted. Square photos keep every row of the grid the same height.
 */
function SocialPost({
    post,
    account,
    picture,
    products,
}: {
    post: FeedPost;
    account: FeedAccount;
    picture: string | null;
    products: FeedProduct[];
}) {
    const t = useT();
    const locale = useLocale();
    const [expanded, setExpanded] = useState(false);
    const [imageFailed, setImageFailed] = useState(false);
    const [statsOpen, setStatsOpen] = useState(false);
    const caption = post.caption?.trim() ?? "";
    const long = caption.length > 110 || caption.split("\n").length > 3;
    const isInstagram = account.provider === "instagram";
    const hasImage = post.imageUrl !== null && !imageFailed;
    const count = (value: number) =>
        new Intl.NumberFormat(locale, { notation: "compact" }).format(value);
    const hasStats =
        (post.likes ?? 0) + (post.comments ?? 0) + (post.shares ?? 0) > 0;

    return (
        <article className="@container/post enter-fade flex h-full flex-col overflow-hidden rounded-xl bg-surface shadow-card @lg:rounded-xl">
            <header className="flex items-center gap-2 px-2.5 py-2.5 @[15rem]/post:gap-2.5 @[15rem]/post:px-3.5">
                <Avatar
                    account={account}
                    picture={picture}
                    className="size-7 @[15rem]/post:size-8"
                />
                <div className="min-w-0 flex-1">
                    <p className="truncate text-footnote font-semibold text-fg">
                        {account.name}
                    </p>
                    <p className="flex items-center gap-1 truncate text-caption text-fg-3">
                        {post.publishedAt && (
                            <time dateTime={post.publishedAt}>
                                {relativeTime(post.publishedAt, locale)}
                            </time>
                        )}
                        <span aria-hidden="true">·</span>
                        {isInstagram ? (
                            <span>Instagram</span>
                        ) : (
                            <Globe
                                className="size-3 shrink-0"
                                aria-label={t("Public")}
                            />
                        )}
                    </p>
                </div>
            </header>

            <button
                type="button"
                onClick={() => setStatsOpen(true)}
                aria-label={t("See how this post did")}
                className="group/photo relative block aspect-square w-full cursor-pointer bg-surface-2 text-left outline-offset-[-2px] transition-[filter] duration-150 active:brightness-90"
            >
                {hasImage ? (
                    <img
                        src={post.imageUrl ?? undefined}
                        alt=""
                        loading="lazy"
                        decoding="async"
                        onError={() => setImageFailed(true)}
                        className="absolute inset-0 size-full object-cover"
                    />
                ) : (
                    // A post without a photo shows its text in the square, like a text post on Facebook.
                    <span className="absolute inset-0 flex items-center justify-center overflow-hidden p-4 text-center text-callout font-semibold break-words whitespace-pre-line text-fg-2">
                        <span className="line-clamp-6">{caption}</span>
                    </span>
                )}
                {hasImage && post.video && (
                    <span className="absolute inset-0 flex items-center justify-center">
                        <span className="flex size-11 items-center justify-center rounded-full bg-black/55 text-white backdrop-blur-sm @[15rem]/post:size-14">
                            <Play
                                className="size-5 translate-x-0.5 fill-current @[15rem]/post:size-6"
                                aria-label={t("Video")}
                            />
                        </span>
                    </span>
                )}
                {post.fromApp && (
                    <span
                        className="absolute top-2 left-2 inline-flex items-center gap-1 rounded-full bg-black/60 px-2 py-1 text-caption font-semibold text-white backdrop-blur-sm"
                        title={t("Posted from here")}
                    >
                        <Sparkles
                            className="size-3.5 shrink-0"
                            aria-hidden="true"
                        />
                        <span className="hidden @[15rem]/post:inline">
                            {t("Posted from here")}
                        </span>
                        <span className="sr-only @[15rem]/post:hidden">
                            {t("Posted from here")}
                        </span>
                    </span>
                )}
                {hasImage && post.photos > 1 && (
                    <span className="absolute top-2 right-2 inline-flex items-center gap-1 rounded-full bg-black/60 px-2 py-1 text-caption font-semibold text-white tabular-nums backdrop-blur-sm">
                        <Images className="size-3.5" aria-hidden="true" />
                        {post.photos}
                        <span className="sr-only">
                            {t(":count photos", { count: post.photos })}
                        </span>
                    </span>
                )}
            </button>

            {hasImage && caption !== "" && (
                <div className="px-2.5 pt-2.5 @[15rem]/post:px-3.5">
                    <p
                        className={cn(
                            "text-footnote break-words whitespace-pre-line text-fg",
                            long && !expanded && "line-clamp-3",
                        )}
                    >
                        {caption}
                    </p>
                    {long && (
                        <button
                            type="button"
                            onClick={() => setExpanded((value) => !value)}
                            className="mt-0.5 text-footnote font-semibold text-fg-2 hover:underline"
                        >
                            {expanded ? t("See less") : t("See more")}
                        </button>
                    )}
                </div>
            )}

            {hasStats && (
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1 px-2.5 pt-2.5 text-caption text-fg-3 tabular-nums @[15rem]/post:px-3.5">
                    {post.likes !== null && (
                        <span
                            className="flex items-center gap-1"
                            title={t(
                                isInstagram
                                    ? ":count likes"
                                    : ":count reactions",
                                { count: count(post.likes ?? 0) },
                            )}
                        >
                            {isInstagram ? (
                                <Heart
                                    className="size-3.5 fill-[#ff3040] text-[#ff3040]"
                                    aria-hidden="true"
                                />
                            ) : (
                                <span className="flex size-3.5 items-center justify-center rounded-full bg-[#1877f2] text-white">
                                    <ThumbsUp
                                        className="size-2 fill-current"
                                        aria-hidden="true"
                                    />
                                </span>
                            )}
                            {count(post.likes ?? 0)}
                        </span>
                    )}
                    {post.comments !== null && (
                        <span
                            className="flex items-center gap-1"
                            title={t(":count comments", {
                                count: count(post.comments ?? 0),
                            })}
                        >
                            <MessageCircle
                                className="size-3.5"
                                aria-hidden="true"
                            />
                            {count(post.comments ?? 0)}
                        </span>
                    )}
                    {post.shares !== null && (
                        <span
                            className="flex items-center gap-1"
                            title={t(":count shares", {
                                count: count(post.shares),
                            })}
                        >
                            <Share2 className="size-3.5" aria-hidden="true" />
                            {count(post.shares)}
                        </span>
                    )}
                </div>
            )}

            {products.length > 0 && (
                <PostProduct
                    post={post}
                    account={account}
                    products={products}
                />
            )}

            <footer className="mx-2.5 mt-auto pt-2.5 @[15rem]/post:mx-3.5">
                <div className="flex items-center gap-1 border-t border-separator py-1">
                    <button
                        type="button"
                        onClick={() => setStatsOpen(true)}
                        className="pressable flex min-h-9 flex-1 items-center justify-center gap-1.5 rounded-lg px-1 text-center text-caption font-semibold text-pretty text-accent transition-colors duration-150 hover:bg-fg/4.5"
                    >
                        <ChartColumn
                            className="size-3.5 shrink-0"
                            aria-hidden="true"
                        />
                        {t("Stats")}
                    </button>
                    {post.permalink ? (
                        <a
                            href={post.permalink}
                            target="_blank"
                            rel="noopener noreferrer"
                            aria-label={
                                isInstagram
                                    ? t("Open on Instagram")
                                    : t("Open on Facebook")
                            }
                            title={
                                isInstagram
                                    ? t("Open on Instagram")
                                    : t("Open on Facebook")
                            }
                            className="pressable flex size-9 shrink-0 items-center justify-center rounded-lg text-fg-2 transition-colors duration-150 hover:bg-fg/4.5 hover:text-fg"
                        >
                            <ExternalLink
                                className="size-4"
                                aria-hidden="true"
                            />
                        </a>
                    ) : (
                        <span
                            className="shrink-0 px-1.5 text-caption text-fg-3"
                            title={t("Demo account: not on Meta")}
                        >
                            {t("Demo")}
                        </span>
                    )}
                </div>
            </footer>
            <PostStatsSheet
                open={statsOpen}
                onOpenChange={setStatsOpen}
                post={post}
                account={account}
            />
        </article>
    );
}

/**
 * Which product the post shows: buyers who answer the post, share it or send its link are told this product's price
 * and stock. Found automatically (posted from here, named in the text, or its photo); the owner can set it.
 */
function PostProduct({
    post,
    account,
    products,
}: {
    post: FeedPost;
    account: FeedAccount;
    products: FeedProduct[];
}) {
    const t = useT();
    const id = useId();
    const [productId, setProductId] = useState(post.productId);
    const [saving, setSaving] = useState(false);
    const [failed, setFailed] = useState(false);

    const choose = async (value: number | null) => {
        const previous = productId;
        setProductId(value);
        setSaving(true);
        setFailed(false);

        try {
            const response = await fetch(route("posts.product"), {
                method: "PUT",
                headers: {
                    Accept: "application/json",
                    "Content-Type": "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-XSRF-TOKEN": xsrfToken(),
                },
                body: JSON.stringify({
                    account: account.id,
                    post: post.id,
                    product: value,
                }),
            });

            if (!response.ok) {
                throw new Error();
            }
        } catch {
            setProductId(previous);
            setFailed(true);
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className="px-2.5 pt-2.5 @[15rem]/post:px-3.5">
            <label htmlFor={id} className="sr-only">
                {t("Product in this post")}
            </label>
            <div
                className={cn(
                    "relative flex min-h-9 items-center gap-1.5 rounded-lg bg-fg/4.5 pr-2 pl-2.5 transition-opacity duration-150 focus-within:outline-2 focus-within:outline-accent",
                    saving && "opacity-60",
                )}
                title={t(
                    "Buyers who answer this post, share it or send its link are told this product's price.",
                )}
            >
                <Tag
                    className={cn(
                        "size-3.5 shrink-0",
                        productId === null ? "text-fg-3" : "text-accent",
                    )}
                    aria-hidden="true"
                />
                <select
                    id={id}
                    value={productId ?? ""}
                    disabled={saving}
                    onChange={(event) =>
                        void choose(
                            event.target.value === ""
                                ? null
                                : Number(event.target.value),
                        )
                    }
                    className={cn(
                        "min-w-0 flex-1 cursor-pointer appearance-none truncate bg-transparent py-1.5 text-caption font-semibold outline-none",
                        productId === null ? "text-fg-3" : "text-fg",
                    )}
                >
                    <option value="">{t("Which product is this?")}</option>
                    {products.map((product) => (
                        <option key={product.id} value={product.id}>
                            {product.name}
                        </option>
                    ))}
                </select>
            </div>
            {failed && (
                <p role="alert" className="mt-1 text-caption text-danger">
                    {t("Not saved. Try again.")}
                </p>
            )}
        </div>
    );
}

function Avatar({
    account,
    picture,
    className,
}: {
    account: FeedAccount;
    picture: string | null;
    className?: string;
}) {
    const [failed, setFailed] = useState(false);

    if (picture && !failed) {
        return (
            <img
                src={picture}
                alt=""
                onError={() => setFailed(true)}
                className={cn(
                    "shrink-0 rounded-full bg-surface-2 object-cover",
                    account.provider === "instagram" &&
                        "ring-2 ring-[#e1306c] ring-offset-2 ring-offset-surface",
                    className,
                )}
            />
        );
    }

    return <BrandMark provider={account.provider} className={className} />;
}

/** Facebook's round "f" or Instagram's camera, drawn simply, so each account is recognisable at a glance. */
export function BrandMark({
    provider,
    className,
}: {
    provider: "instagram" | "facebook";
    className?: string;
}) {
    const gradient = useId();

    if (provider === "facebook") {
        return (
            <svg
                viewBox="0 0 24 24"
                className={cn("shrink-0", className)}
                aria-hidden="true"
            >
                <circle cx="12" cy="12" r="12" fill="#1877F2" />
                <path
                    fill="#fff"
                    d="M13.5 20v-6.2h2.1l.3-2.5h-2.4V9.8c0-.7.2-1.2 1.2-1.2H16V6.4c-.2 0-1-.1-1.9-.1-1.9 0-3.1 1.1-3.1 3.2v1.8H9v2.5h2V20z"
                />
            </svg>
        );
    }

    return (
        <svg
            viewBox="0 0 24 24"
            className={cn("shrink-0", className)}
            aria-hidden="true"
        >
            <defs>
                <linearGradient id={gradient} x1="0" y1="1" x2="1" y2="0">
                    <stop offset="0" stopColor="#FEDA75" />
                    <stop offset="0.35" stopColor="#FA7E1E" />
                    <stop offset="0.6" stopColor="#D62976" />
                    <stop offset="1" stopColor="#4F5BD5" />
                </linearGradient>
            </defs>
            <circle cx="12" cy="12" r="12" fill={`url(#${gradient})`} />
            <rect
                x="6.5"
                y="6.5"
                width="11"
                height="11"
                rx="3.2"
                fill="none"
                stroke="#fff"
                strokeWidth="1.6"
            />
            <circle
                cx="12"
                cy="12"
                r="2.6"
                fill="none"
                stroke="#fff"
                strokeWidth="1.6"
            />
            <circle cx="15.3" cy="8.7" r="0.8" fill="#fff" />
        </svg>
    );
}

/** A placeholder post while the first page loads. */
function PostSkeleton() {
    return (
        <li className="overflow-hidden rounded-xl bg-surface shadow-card @lg:rounded-xl">
            <div className="flex items-center gap-2.5 px-3 py-2.5">
                <div className="size-8 shrink-0 animate-pulse rounded-full bg-surface-2" />
                <div className="flex flex-1 flex-col gap-1.5">
                    <div className="h-2.5 w-2/3 animate-pulse rounded-full bg-surface-2" />
                    <div className="h-2 w-1/3 animate-pulse rounded-full bg-surface-2" />
                </div>
            </div>
            <div className="aspect-square animate-pulse bg-surface-2" />
            <div className="flex flex-col gap-2 px-3 py-3">
                <div className="h-2.5 w-full animate-pulse rounded-full bg-surface-2" />
                <div className="h-2.5 w-1/2 animate-pulse rounded-full bg-surface-2" />
            </div>
        </li>
    );
}

/** "Just now", "5 min", "3 h", "2 d", then the date, like social apps show it. */
function relativeTime(iso: string, locale: string): string {
    const date = new Date(iso);
    const seconds = (Date.now() - date.getTime()) / 1000;
    const relative = new Intl.RelativeTimeFormat(locale, {
        numeric: "auto",
        style: "short",
    });

    if (seconds < 60) {
        return relative.format(0, "second");
    }

    if (seconds < 3600) {
        return relative.format(-Math.floor(seconds / 60), "minute");
    }

    if (seconds < 86400) {
        return relative.format(-Math.floor(seconds / 3600), "hour");
    }

    if (seconds < 7 * 86400) {
        return relative.format(-Math.floor(seconds / 86400), "day");
    }

    return new Intl.DateTimeFormat(locale, {
        day: "numeric",
        month: "long",
        ...(date.getFullYear() !== new Date().getFullYear()
            ? { year: "numeric" }
            : {}),
    }).format(date);
}
