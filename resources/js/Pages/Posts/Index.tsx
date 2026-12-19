import { confirmDialog } from "@/Components/ui/Dialogs";
import { router, usePoll } from "@inertiajs/react";
import {
    CalendarClock,
    CircleAlert,
    CircleCheck,
    ExternalLink,
    Loader,
    Megaphone,
    Plus,
    RotateCcw,
    Trash2,
} from "lucide-react";
import { useEffect } from "react";
import { ChannelLabel } from "@/Components/inbox/shared";
import {
    AccountFeed,
    type FeedAccount,
    type FeedProduct,
} from "@/Components/posts/AccountFeed";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SectionTabs } from "@/Components/SectionTabs";
import { Button, LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { useIsResponder } from "@/lib/shop";

type PostStatus =
    "scheduled" | "publishing" | "published" | "partly" | "failed";

interface Target {
    id: number;
    provider: "instagram" | "facebook";
    account: string;
    status: "pending" | "published" | "failed";
    permalink: string | null;
    error: string | null;
}

interface PostItem {
    id: number;
    caption: string;
    status: PostStatus;
    photos: string[];
    product: string | null;
    scheduledAt: string | null;
    publishedAt: string | null;
    createdAt: string | null;
    targets: Target[];
}

interface Props {
    posts: PostItem[];
    canDelete: boolean;
    hasAccounts: boolean;
    accounts: FeedAccount[];
    products: FeedProduct[];
}

const STATUS: Record<
    PostStatus,
    { label: string; className: string; icon: typeof CircleCheck }
> = {
    scheduled: {
        label: "Scheduled",
        className: "bg-accent-soft text-accent",
        icon: CalendarClock,
    },
    publishing: {
        label: "Publishing…",
        className: "bg-surface-2 text-fg-2",
        icon: Loader,
    },
    published: {
        label: "Published",
        className: "bg-success-soft text-success",
        icon: CircleCheck,
    },
    partly: {
        label: "Partly published",
        className: "bg-warning-soft text-warning",
        icon: CircleAlert,
    },
    failed: {
        label: "Not published",
        className: "bg-danger-soft text-danger",
        icon: CircleAlert,
    },
};

export default function PostsIndex({
    posts,
    canDelete,
    hasAccounts,
    accounts,
    products,
}: Props) {
    const t = useT();
    const isResponder = useIsResponder();
    const publishing = posts.some((post) => post.status === "publishing");
    // Published posts are in the account's own feed; this list keeps what is not out yet, or did not make it.
    const pending = posts.filter((post) => post.status !== "published");

    // While something is going out, the list refreshes itself every few seconds to show how it went, then stops.
    const { start, stop } = usePoll(
        3000,
        { only: ["posts"] },
        { autoStart: false },
    );

    useEffect(() => {
        if (publishing) {
            start();
        } else {
            stop();
        }
    }, [publishing, start, stop]);

    return (
        <Page>
            <PageHeader
                back={{
                    href: route("more"),
                    label: t("More"),
                    mobileOnly: true,
                }}
                title={isResponder ? t("Posts") : t("Marketing")}
                subtitle={t(
                    "Publish on your Instagram and Facebook from here, now or at a time you pick.",
                )}
                actions={
                    hasAccounts ? (
                        <LinkButton
                            href={route("posts.create")}
                            icon={<Plus className="size-4.5" />}
                        >
                            {t("New post")}
                        </LinkButton>
                    ) : undefined
                }
            />
            {!isResponder && <SectionTabs section="marketing" />}

            {accounts.length === 0 && pending.length === 0 ? (
                <EmptyState
                    icon={<Megaphone />}
                    title={t("No posts yet")}
                    description={
                        hasAccounts
                            ? t(
                                  "Add your photos and text, and post them on Instagram and Facebook in one go.",
                              )
                            : t(
                                  "Connect your Instagram or Facebook first, then post from here.",
                              )
                    }
                    action={
                        hasAccounts ? (
                            <LinkButton
                                href={route("posts.create")}
                                icon={<Plus className="size-4.5" />}
                            >
                                {t("New post")}
                            </LinkButton>
                        ) : (
                            <LinkButton href={route("settings.channels")}>
                                {t("Connected accounts")}
                            </LinkButton>
                        )
                    }
                />
            ) : (
                <div className="flex flex-col gap-6">
                    {pending.length > 0 && (
                        <section
                            aria-labelledby="pending-posts"
                            className="flex flex-col gap-3"
                        >
                            <h2
                                id="pending-posts"
                                className="px-1 text-headline text-fg"
                            >
                                {t("Not out yet")}
                            </h2>
                            <ul className="grid items-start gap-3 md:grid-cols-2 xl:grid-cols-3">
                                {pending.map((post) => (
                                    <PostRow
                                        key={post.id}
                                        post={post}
                                        canDelete={canDelete}
                                    />
                                ))}
                            </ul>
                        </section>
                    )}

                    <section aria-label={t("Your posts")}>
                        {accounts.length > 0 ? (
                            <AccountFeed
                                accounts={accounts}
                                products={products}
                                canDelete={canDelete}
                            />
                        ) : (
                            <EmptyState
                                icon={<Megaphone />}
                                title={t("No account connected")}
                                description={t(
                                    "Connect your Instagram or Facebook first, then post from here.",
                                )}
                                action={
                                    <LinkButton
                                        href={route("settings.channels")}
                                    >
                                        {t("Connected accounts")}
                                    </LinkButton>
                                }
                            />
                        )}
                    </section>
                </div>
            )}
        </Page>
    );
}

function PostRow({ post, canDelete }: { post: PostItem; canDelete: boolean }) {
    const t = useT();
    const status = STATUS[post.status];
    const StatusIcon = status.icon;
    const failed = post.targets.some((target) => target.status === "failed");

    return (
        <li className="enter-fade flex gap-3.5 rounded-xl bg-surface p-3.5 shadow-card">
            <div className="relative aspect-[4/5] w-16 shrink-0 self-start overflow-hidden rounded-lg bg-surface-2">
                {post.photos[0] && (
                    <img
                        src={post.photos[0]}
                        alt=""
                        className="size-full object-cover"
                        loading="lazy"
                    />
                )}
                {post.photos.length > 1 && (
                    <span className="absolute top-1 right-1 rounded-full bg-black/60 px-1.5 text-caption font-semibold text-white tabular-nums">
                        {post.photos.length}
                    </span>
                )}
            </div>

            <div className="flex min-w-0 flex-1 flex-col gap-2">
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                    <span
                        className={cn(
                            "inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-caption font-semibold",
                            status.className,
                        )}
                    >
                        <StatusIcon
                            className={cn(
                                "size-3.5",
                                post.status === "publishing" && "animate-spin",
                            )}
                            aria-hidden="true"
                        />
                        {t(status.label)}
                    </span>
                    <span className="text-footnote text-fg-3">
                        {post.status === "scheduled" && post.scheduledAt
                            ? t("Goes out :time", { time: post.scheduledAt })
                            : post.publishedAt
                              ? t("Published :time", { time: post.publishedAt })
                              : post.createdAt}
                    </span>
                    {post.product && (
                        <span className="truncate text-footnote text-fg-3">
                            · {post.product}
                        </span>
                    )}
                </div>

                <p className="line-clamp-2 text-footnote whitespace-pre-line text-fg">
                    {post.caption}
                </p>

                <ul className="flex flex-col gap-1.5">
                    {post.targets.map((target) => (
                        <li
                            key={target.id}
                            className="flex flex-wrap items-center gap-x-2 gap-y-1 text-footnote"
                        >
                            <ChannelLabel channel={target.provider} />
                            <span className="font-semibold text-fg">
                                {target.account}
                            </span>
                            {target.status === "published" ? (
                                target.permalink ? (
                                    <a
                                        href={target.permalink}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="inline-flex items-center gap-1 font-semibold text-accent hover:underline"
                                    >
                                        {t("View post")}
                                        <ExternalLink
                                            className="size-3.5"
                                            aria-hidden="true"
                                        />
                                    </a>
                                ) : (
                                    <span className="text-success">
                                        {t("Published")}
                                    </span>
                                )
                            ) : target.status === "failed" ? (
                                <span className="text-danger">
                                    {target.error ?? t("Not published")}
                                </span>
                            ) : (
                                <span className="text-fg-3">
                                    {post.status === "scheduled"
                                        ? t("Waiting for its time")
                                        : t("Publishing…")}
                                </span>
                            )}
                        </li>
                    ))}
                </ul>

                {(failed || canDelete) && post.status !== "publishing" && (
                    <div className="flex flex-wrap gap-2">
                        {failed && (
                            <Button
                                size="sm"
                                variant="secondary"
                                onClick={() =>
                                    router.post(
                                        route("posts.retry", post.id),
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                                icon={<RotateCcw className="size-4" />}
                            >
                                {t("Try again")}
                            </Button>
                        )}
                        {canDelete && (
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={async () => {
                                    const scheduled = post.status === "scheduled";
                                    const question =
                                        post.status === "scheduled"
                                            ? t("Cancel this scheduled post?")
                                            : t(
                                                  "Remove it from this list? It stays on Instagram and Facebook.",
                                              );

                                    if (
                                        await confirmDialog({
                                            message: question,
                                            confirmLabel: scheduled
                                                ? t("Yes, cancel it")
                                                : t("Remove"),
                                            cancelLabel: scheduled
                                                ? t("No, keep it")
                                                : undefined,
                                        })
                                    ) {
                                        router.delete(
                                            route("posts.destroy", post.id),
                                            { preserveScroll: true },
                                        );
                                    }
                                }}
                                icon={<Trash2 className="size-4" />}
                            >
                                {post.status === "scheduled"
                                    ? t("Cancel")
                                    : t("Remove from list")}
                            </Button>
                        )}
                    </div>
                )}
            </div>
        </li>
    );
}
