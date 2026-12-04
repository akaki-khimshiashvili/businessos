import { Link } from "@inertiajs/react";
import {
    ArrowUpRight,
    Bookmark,
    CircleAlert,
    Clock,
    Eye,
    ExternalLink,
    Heart,
    MessageCircle,
    MousePointerClick,
    RotateCcw,
    Share2,
    UserPlus,
    UserRound,
    Users,
} from "lucide-react";
import { useCallback, useEffect, useState, type ReactNode } from "react";
import { Button } from "@/Components/ui/Button";
import { Sheet } from "@/Components/ui/Sheet";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import type { FeedAccount, FeedPost } from "./AccountFeed";

type StatKey =
    | "reach"
    | "views"
    | "likes"
    | "comments"
    | "shares"
    | "saves"
    | "interactions"
    | "clicks"
    | "profileVisits"
    | "follows"
    | "avgWatchSeconds";

interface PostStatsData {
    stats: Record<StatKey, number | null>;
    clicks: Record<string, number> | null;
    reactions: Record<string, number> | null;
    product: { id: number; name: string; url: string } | null;
    demo: boolean;
}

/** The smaller numbers under the headline, in the order an owner reads them. */
const TILES: { key: StatKey; label: string; icon: ReactNode }[] = [
    { key: "likes", label: "Likes", icon: <Heart /> },
    { key: "comments", label: "Comments", icon: <MessageCircle /> },
    { key: "shares", label: "Shares", icon: <Share2 /> },
    { key: "saves", label: "Saves", icon: <Bookmark /> },
    { key: "clicks", label: "Clicks", icon: <MousePointerClick /> },
    { key: "profileVisits", label: "Profile visits", icon: <UserRound /> },
    { key: "follows", label: "New followers", icon: <UserPlus /> },
    { key: "avgWatchSeconds", label: "Average watch", icon: <Clock /> },
];

/** Meta's names for click and reaction types, in plain words. */
const BREAKDOWN_LABELS: Record<string, string> = {
    "photo view": "Opened the photo",
    "link clicks": "Opened the link",
    "video play": "Played the video",
    "other clicks": "Other clicks",
    like: "Like",
    love: "Love",
    wow: "Wow",
    haha: "Haha",
    sorry: "Sad",
    anger: "Angry",
};

/**
 * A post's numbers, loaded from Meta when it opens: how many people saw it, what they did with it, and how that
 * compares (the share of people who reacted). Facebook keeps comments and shares on the post, so those come from the
 * card itself.
 */
export function PostStatsSheet({
    open,
    onOpenChange,
    post,
    account,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    post: FeedPost;
    account: FeedAccount;
}) {
    const t = useT();
    const locale = useLocale();
    const [data, setData] = useState<PostStatsData | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(false);

    const load = useCallback(async () => {
        setLoading(true);
        setError(null);

        try {
            const response = await fetch(
                route("posts.stats", { account: account.id, post: post.id }),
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

            setData(body as PostStatsData);
        } catch (failure) {
            setError(
                failure instanceof Error && failure.message
                    ? failure.message
                    : t("Could not load this post’s numbers. Try again."),
            );
        } finally {
            setLoading(false);
        }
    }, [account.id, post.id, t]);

    // Asked for when the sheet first opens; kept while the page is open (Meta's numbers change slowly).
    useEffect(() => {
        if (open && data === null && !loading && error === null) {
            void load();
        }
    }, [open, data, loading, error, load]);

    const number = (value: number) =>
        new Intl.NumberFormat(locale === "ka" ? "ka-GE" : locale).format(value);
    const stats = data ? withCardCounts(data.stats, post) : null;
    const interactions =
        stats === null
            ? null
            : (stats.interactions ??
              sumKnown([
                  stats.likes,
                  stats.comments,
                  stats.shares,
                  stats.saves,
              ]));
    const rate =
        stats?.reach && interactions !== null && stats.reach > 0
            ? (interactions / stats.reach) * 100
            : null;
    const isInstagram = account.provider === "instagram";
    const tiles = stats ? TILES.filter(({ key }) => stats[key] !== null) : [];

    return (
        <Sheet
            open={open}
            onOpenChange={onOpenChange}
            title={t("How this post did")}
        >
            <div className="flex flex-col gap-5 pb-2">
                <PostPreview post={post} />

                {error !== null ? (
                    <div
                        role="alert"
                        className="flex flex-col items-center gap-3 rounded-2xl bg-surface-2 px-5 py-6 text-center"
                    >
                        <p className="flex gap-2 text-callout text-pretty text-fg-2">
                            <CircleAlert
                                className="mt-0.5 size-4.5 shrink-0 text-danger"
                                aria-hidden="true"
                            />
                            {error}
                        </p>
                        <Button
                            size="sm"
                            variant="secondary"
                            icon={<RotateCcw className="size-4" />}
                            loading={loading}
                            onClick={() => void load()}
                        >
                            {t("Try again")}
                        </Button>
                    </div>
                ) : stats === null ? (
                    <StatsSkeleton />
                ) : (
                    <>
                        <div className="enter-fade grid grid-cols-2 gap-2.5">
                            <Headline
                                icon={<Users />}
                                label={t("People reached")}
                                value={
                                    stats.reach !== null
                                        ? number(stats.reach)
                                        : null
                                }
                            />
                            <Headline
                                icon={<Eye />}
                                label={t("Views")}
                                value={
                                    stats.views !== null
                                        ? number(stats.views)
                                        : null
                                }
                            />
                        </div>

                        {rate !== null && (
                            <div className="enter-fade flex flex-col items-center gap-1 rounded-2xl bg-accent-soft px-5 py-4 text-center">
                                <span className="text-title font-semibold text-accent tabular-nums">
                                    {rate.toLocaleString(
                                        locale === "ka" ? "ka-GE" : locale,
                                        { maximumFractionDigits: 1 },
                                    )}
                                    %
                                </span>
                                <p className="max-w-[34ch] text-footnote text-balance text-fg">
                                    {t(
                                        "of the people who saw it liked, commented, shared or saved it.",
                                    )}
                                </p>
                                <p className="mt-1 max-w-[34ch] text-footnote font-semibold text-balance text-fg-2">
                                    {rate >= 5
                                        ? t(
                                              "That is strong: post more like it.",
                                          )
                                        : rate >= 2
                                          ? t("That is a normal result.")
                                          : t(
                                                "That is low: try a clearer photo, the price, or a question in the text.",
                                            )}
                                </p>
                            </div>
                        )}

                        {tiles.length > 0 && (
                            <dl
                                className={cn(
                                    "enter-fade grid gap-2.5",
                                    tiles.length % 3 !== 0 &&
                                        tiles.length % 2 === 0
                                        ? "grid-cols-2"
                                        : "grid-cols-3",
                                )}
                            >
                                {tiles.map(({ key, label, icon }) => (
                                    <div
                                        key={key}
                                        className="flex flex-col-reverse items-center justify-end gap-1 rounded-2xl bg-surface-2 px-2 py-3.5 text-center"
                                    >
                                        <dt className="flex flex-col items-center gap-1 text-caption text-balance text-fg-3 [&_svg]:size-3.5 [&_svg]:shrink-0">
                                            {icon}
                                            {t(label)}
                                        </dt>
                                        <dd className="text-headline text-fg tabular-nums">
                                            {key === "avgWatchSeconds"
                                                ? t(":count s", {
                                                      count: stats[key] ?? 0,
                                                  })
                                                : number(stats[key] ?? 0)}
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                        )}

                        {data?.reactions && (
                            <Breakdown
                                title={t("Reactions")}
                                values={data.reactions}
                                format={number}
                            />
                        )}
                        {data?.clicks && (
                            <Breakdown
                                title={t("What people clicked")}
                                values={data.clicks}
                                format={number}
                            />
                        )}

                        <div className="flex flex-col gap-2">
                            {data?.product && (
                                <Link
                                    href={data.product.url}
                                    className="pressable flex items-center justify-between gap-3 rounded-2xl bg-surface-2 px-4 py-3 text-callout text-fg transition-colors duration-150 hover:bg-surface-3"
                                >
                                    <span className="min-w-0">
                                        <span className="block text-caption text-fg-3">
                                            {t("Product in this post")}
                                        </span>
                                        <span className="block font-semibold text-pretty">
                                            {data.product.name}
                                        </span>
                                    </span>
                                    <ArrowUpRight className="size-4.5 shrink-0 text-fg-3" />
                                </Link>
                            )}
                            {post.permalink && (
                                <a
                                    href={post.permalink}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="pressable flex h-11 items-center justify-center gap-2 rounded-2xl bg-surface-2 text-footnote font-semibold text-fg transition-colors duration-150 hover:bg-surface-3"
                                >
                                    <ExternalLink
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    {isInstagram
                                        ? t("Open on Instagram")
                                        : t("Open on Facebook")}
                                </a>
                            )}
                        </div>

                        <p className="mx-auto max-w-[40ch] text-center text-caption text-balance text-fg-3">
                            {data?.demo
                                ? t(
                                      "Demo account: these numbers are made up so you can try this.",
                                  )
                                : t(
                                      "From Meta. New posts keep counting for a few days; numbers refresh every 10 minutes.",
                                  )}
                        </p>
                    </>
                )}
            </div>
        </Sheet>
    );
}

/** The post itself, small: its picture and the start of its text, so it is clear which post the numbers are for. */
function PostPreview({ post }: { post: FeedPost }) {
    const caption = post.caption?.trim() ?? "";

    return (
        <div className="flex items-center gap-3.5 rounded-2xl bg-surface-2 p-2.5">
            {post.imageUrl && (
                <img
                    src={post.imageUrl}
                    alt=""
                    className="size-14 shrink-0 rounded-xl bg-surface-3 object-cover"
                />
            )}
            {caption !== "" && (
                <p className="line-clamp-2 min-w-0 text-footnote break-words text-fg-2">
                    {caption}
                </p>
            )}
        </div>
    );
}

function Headline({
    icon,
    label,
    value,
}: {
    icon: ReactNode;
    label: string;
    value: string | null;
}) {
    const t = useT();

    return (
        <div className="flex flex-col items-center gap-1 rounded-2xl bg-surface-2 px-3 py-4 text-center">
            <span className="flex min-h-9 items-center text-title font-semibold text-fg tabular-nums">
                {value ?? (
                    <span className="text-callout font-normal text-fg-3">
                        {t("Not shared")}
                    </span>
                )}
            </span>
            <span className="flex items-center gap-1.5 text-footnote text-balance text-fg-2 [&_svg]:size-4 [&_svg]:shrink-0">
                {icon}
                {label}
            </span>
        </div>
    );
}

function Breakdown({
    title,
    values,
    format,
}: {
    title: string;
    values: Record<string, number>;
    format: (value: number) => string;
}) {
    const t = useT();
    const rows = Object.entries(values).sort(([, a], [, b]) => b - a);
    const total = rows.reduce((sum, [, value]) => sum + value, 0);

    return (
        <section className="enter-fade flex flex-col gap-2.5">
            <h3 className="text-footnote font-semibold text-fg-2">{title}</h3>
            <ul className="flex flex-col gap-2">
                {rows.map(([name, value]) => (
                    <li key={name} className="flex flex-col gap-1">
                        <span className="flex items-baseline justify-between gap-3 text-footnote">
                            <span className="text-pretty text-fg">
                                {t(BREAKDOWN_LABELS[name] ?? name)}
                            </span>
                            <span className="text-fg-2 tabular-nums">
                                {format(value)}
                            </span>
                        </span>
                        <span className="h-1.5 overflow-hidden rounded-full bg-surface-2">
                            <span
                                className="block h-full origin-left rounded-full bg-accent"
                                style={{
                                    transform: `scaleX(${total > 0 ? value / total : 0})`,
                                }}
                            />
                        </span>
                    </li>
                ))}
            </ul>
        </section>
    );
}

function StatsSkeleton() {
    return (
        <div className="flex flex-col gap-2.5" aria-busy="true">
            <div className="grid grid-cols-2 gap-2.5">
                <div className="h-20 animate-pulse rounded-2xl bg-surface-2" />
                <div className="h-20 animate-pulse rounded-2xl bg-surface-2" />
            </div>
            <div className="h-12 animate-pulse rounded-2xl bg-surface-2" />
            <div className="grid grid-cols-3 gap-2.5">
                {[0, 1, 2, 3, 4, 5].map((index) => (
                    <div
                        key={index}
                        className="h-16 animate-pulse rounded-2xl bg-surface-2"
                    />
                ))}
            </div>
        </div>
    );
}

/** Facebook's insights have no comment or share counts: take them (and likes, when missing) from the post itself. */
function withCardCounts(
    stats: Record<StatKey, number | null>,
    post: FeedPost,
): Record<StatKey, number | null> {
    return {
        ...stats,
        likes: stats.likes ?? post.likes,
        comments: stats.comments ?? post.comments,
        shares: stats.shares ?? post.shares,
    };
}

function sumKnown(values: (number | null)[]): number | null {
    const known = values.filter((value): value is number => value !== null);

    return known.length > 0
        ? known.reduce((sum, value) => sum + value, 0)
        : null;
}
