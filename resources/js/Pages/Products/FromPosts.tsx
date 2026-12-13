import { Link, router, usePoll } from "@inertiajs/react";
import { Check, ChevronDown, CircleAlert, ExternalLink, FileSpreadsheet, ImageIcon, Images, LoaderCircle, Play, Plug, Plus, RotateCcw, ScanSearch, X } from "lucide-react";
import { useCallback, useEffect, useMemo, useRef, useState, type ComponentProps, type KeyboardEvent } from "react";
import { BrandIcon } from "@/Components/icons/BrandIcon";
import type { FeedPost } from "@/Components/posts/AccountFeed";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { Badge } from "@/Components/ui/Badge";
import { Button, LinkButton } from "@/Components/ui/Button";
import { Group, Row } from "@/Components/ui/Group";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { Sheet } from "@/Components/ui/Sheet";
import { Stepper } from "@/Components/ui/Stepper";
import { TextArea } from "@/Components/ui/TextArea";
import { TextField } from "@/Components/ui/TextField";
import { Toggle } from "@/Components/ui/Toggle";
import { useCatalog } from "@/lib/catalog";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { currencySymbol, symbolFirst } from "@/lib/money";
import { useMoneyAdornment } from "@/lib/shop";

type Provider = "instagram" | "facebook";
type ScanStatus = "reading" | "ready" | "failed";

interface Account {
    id: number;
    provider: Provider;
    name: string;
    isDemo: boolean;
}

interface Suggestion {
    key: string;
    postIds: string[];
    permalink: string | null;
    photos: { url: string; chosen: boolean }[];
    /** Indexes into photos, the main photo first. */
    chosenOrder: number[];
    name: string;
    price: string | null;
    sizes: string[];
    colors: string[];
    category: string | null;
    description: string | null;
    existingProduct: { id: number; name: string } | null;
    addedProductId: number | null;
}

interface Scan {
    id: number;
    status: ScanStatus;
    accountName: string;
    provider: Provider;
    postsRead: number;
    limit: number;
    selectedCount: number | null;
    byAi: boolean;
    error: string | null;
    items: Suggestion[];
}

interface Recent {
    id: number;
    accountName: string;
    status: ScanStatus;
    itemCount: number;
    date: string;
}

interface Props {
    accounts: Account[];
    recent?: Recent | null;
    scan: Scan | null;
}

/** What the owner can change on one suggestion before adding it. */
interface Draft {
    name: string;
    price: string;
    sizes: string[];
    colors: string[];
    category: string;
    description: string;
    ai_notes: string;
    stock: number;
    /** Indexes into the suggestion's photos, the main photo first. */
    photos: number[];
}

const toDraft = (item: Suggestion): Draft => ({
    name: item.name,
    price: item.price ?? "",
    sizes: item.sizes,
    colors: item.colors,
    category: item.category ?? "",
    description: item.description ?? "",
    ai_notes: "",
    stock: 1,
    photos: item.chosenOrder,
});

/** A product's errors from the server: its fields, plus "key" when it is no longer in the list. */
type ProductErrors = Partial<Record<keyof Draft | "key", string>>;

/** Which error a tile shows first when a product has several. */
const ERROR_ORDER: (keyof ProductErrors)[] = ["key", "name", "price", "photos", "stock", "sizes", "colors", "category", "description", "ai_notes"];

const isLocked = (item: Suggestion) => item.addedProductId !== null;
const isSelectableByDefault = (item: Suggestion) => item.existingProduct === null && item.addedProductId === null;

export default function FromPosts({ accounts, recent = null, scan }: Props) {
    const t = useT();
    const reading = scan?.status === "reading";

    // Check back while the queued job works; stop as soon as the page reports a final state.
    // The page keeps the same component when the new read redirects here, so polling follows `reading` instead of mount.
    const { start, stop } = usePoll(2000, { only: ["scan"] }, { autoStart: false });

    useEffect(() => {
        if (reading) {
            start();
        } else {
            stop();
        }

        return stop;
    }, [reading, start, stop]);

    return (
        <Page>
            <PageHeader
                back={{ href: route("products.index"), label: t("Products") }}
                title={t("Products from your posts")}
                subtitle={t("We read your latest posts and suggest products. You choose what to add.")}
            />

            {scan === null ? (
                <StartPanel accounts={accounts} recent={recent} />
            ) : scan.status === "reading" ? (
                <ReadingPanel scan={scan} />
            ) : scan.status === "failed" ? (
                <FailedPanel scan={scan} />
            ) : scan.items.length === 0 ? (
                <NothingFoundPanel scan={scan} />
            ) : (
                <Suggestions key={scan.id} scan={scan} />
            )}
        </Page>
    );
}

function ProviderIcon({ provider, className }: { provider: Provider; className?: string }) {
    return <BrandIcon brand={provider} mono className={cn("size-4", className)} aria-hidden="true" role="presentation" />;
}

function Panel({ children, className, ...props }: ComponentProps<"section">) {
    return (
        <section className={cn("flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6", className)} {...props}>
            {children}
        </section>
    );
}

function Step({ number, title, text }: { number: number; title: string; text: string }) {
    return (
        <li className="flex gap-3 rounded-xl bg-surface p-4 shadow-card">
            <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-accent text-footnote font-bold text-accent-fg tabular-nums">{number}</span>
            <span className="flex min-w-0 flex-col gap-0.5">
                <span className="text-callout font-semibold text-pretty text-fg">{title}</span>
                <span className="text-footnote text-pretty text-fg-2">{text}</span>
            </span>
        </li>
    );
}

const MAX_POSTS = 50;
const FIRST_PAGE = 24;

interface FeedState {
    items: FeedPost[];
    next: string | null;
    loading: boolean;
    loaded: boolean;
    error: string | null;
}

const EMPTY_FEED: FeedState = { items: [], next: null, loading: true, loaded: false, error: null };

function StartPanel({ accounts, recent }: { accounts: Account[]; recent: Recent | null }) {
    const t = useT();
    const locale = useLocale();
    const [accountId, setAccountId] = useState(accounts[0]?.id ?? 0);
    const [feed, setFeed] = useState<FeedState>(EMPTY_FEED);
    const [selected, setSelected] = useState<Set<string>>(() => new Set());
    const [processing, setProcessing] = useState<"chosen" | "latest" | null>(null);
    const [error, setError] = useState<string | undefined>();
    // Only the newest request may write; an answer for an account the owner already left is dropped.
    const requestId = useRef(0);
    const hasAccounts = accounts.length > 0;

    const load = useCallback(
        async (id: number, after: string | null) => {
            const current = ++requestId.current;

            setFeed((state) => ({ ...(after ? state : EMPTY_FEED), loading: true, error: null }));

            try {
                const response = await fetch(route("posts.feed", { account: id, limit: FIRST_PAGE, ...(after ? { after } : {}) }, false), {
                    credentials: "same-origin",
                    headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
                });
                const body = await response.json().catch(() => null);

                if (!response.ok || body === null) {
                    throw new Error(body?.message ?? "");
                }

                if (current !== requestId.current) {
                    return;
                }

                setFeed((state) => {
                    const known = new Set(state.items.map((item) => item.id));
                    const fresh = (body.items as FeedPost[]).filter((item) => !known.has(item.id));

                    return { items: after ? [...state.items, ...fresh] : fresh, next: body.next, loading: false, loaded: true, error: null };
                });
            } catch (failure) {
                if (current !== requestId.current) {
                    return;
                }

                setFeed((state) => ({ ...state, loading: false, error: failure instanceof Error && failure.message ? failure.message : t("Could not load the posts. Try again.") }));
            }
        },
        [t],
    );

    useEffect(() => {
        if (!hasAccounts) {
            return;
        }

        setSelected(new Set());
        setError(undefined);
        void load(accountId, null);
    }, [accountId, hasAccounts, load]);

    if (!hasAccounts) {
        return (
            <Panel className="items-center py-10 text-center">
                <div className="flex size-14 items-center justify-center rounded-xl bg-accent-soft text-accent">
                    <Plug className="size-6" aria-hidden="true" />
                </div>
                <div className="flex max-w-md flex-col gap-1">
                    <h2 className="text-headline text-pretty text-fg">{t("Connect Instagram or Facebook first")}</h2>
                    <p className="text-callout text-pretty text-fg-2">{t("Once your account is connected, we can read your latest posts and suggest products from them.")}</p>
                </div>
                <LinkButton href={route("settings.channels")} icon={<Plug className="size-4.5" />}>
                    {t("Connect an account")}
                </LinkButton>
            </Panel>
        );
    }

    const atLimit = selected.size >= MAX_POSTS;
    const firstLoad = feed.loading && !feed.loaded;

    const toggle = (id: string) => {
        setError(undefined);
        setSelected((current) => {
            const next = new Set(current);

            if (!next.delete(id) && next.size < MAX_POSTS) {
                next.add(id);
            }

            return next;
        });
    };

    const start = (mode: "chosen" | "latest") => {
        const posts = mode === "chosen" ? feed.items.filter((item) => selected.has(item.id)).map((item) => item.id) : [];

        router.post(
            route("products.from-posts.store"),
            mode === "chosen" ? { account: accountId, posts } : { account: accountId },
            {
                onStart: () => {
                    setProcessing(mode);
                    setError(undefined);
                },
                onError: (errors) => setError(errors.posts ?? errors.account),
                onFinish: () => setProcessing(null),
            },
        );
    };

    const describe = (post: FeedPost) => {
        const caption = (post.caption ?? "").trim().replace(/\s+/g, " ");

        if (caption !== "") {
            return caption.length > 80 ? `${caption.slice(0, 80)}…` : caption;
        }

        return post.publishedAt ? t("Post from :date", { date: new Date(post.publishedAt).toLocaleDateString(locale) }) : t("Post");
    };

    return (
        <div className="flex flex-col gap-6">
            <ol className="grid grid-cols-1 gap-3 sm:grid-cols-3 sm:gap-4">
                <Step number={1} title={t("Choose posts")} text={t("Tap the posts that show products, or read your latest 50.")} />
                <Step number={2} title={t("AI reads them")} text={t("Photos and captions are read. Nothing is changed on your account.")} />
                <Step number={3} title={t("Pick what to add")} text={t("Fix a name or price, then add them all at once.")} />
            </ol>

            <Panel>
                {accounts.length > 1 ? (
                    <div className="flex flex-col gap-2">
                        <span className="px-1 text-footnote font-medium text-fg-2">{t("Which account should we read?")}</span>
                        <SegmentedControl
                            label={t("Which account should we read?")}
                            value={String(accountId)}
                            onChange={(value) => setAccountId(Number(value))}
                            options={accounts.map((account) => ({
                                value: String(account.id),
                                label: (
                                    <>
                                        <ProviderIcon provider={account.provider} />
                                        <span>{account.name}</span>
                                    </>
                                ),
                            }))}
                        />
                    </div>
                ) : (
                    <p className="flex items-center gap-2 text-callout text-fg">
                        <ProviderIcon provider={accounts[0].provider} className="size-5 shrink-0 text-fg-2" />
                        <span className="text-pretty">{accounts[0].name}</span>
                    </p>
                )}

                <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                    <p className="text-callout text-pretty text-fg-2">{t("Tap the posts that show products.")}</p>
                    <div className="flex items-center gap-4">
                        <button
                            type="button"
                            disabled={feed.items.length === 0}
                            onClick={() => setSelected(new Set(feed.items.slice(0, MAX_POSTS).map((item) => item.id)))}
                            className="pressable min-h-9 text-footnote font-semibold text-accent disabled:opacity-40"
                        >
                            {t("Select all shown")}
                        </button>
                        <button
                            type="button"
                            disabled={selected.size === 0}
                            onClick={() => setSelected(new Set())}
                            className="pressable min-h-9 text-footnote font-semibold text-fg-2 hover:text-fg disabled:opacity-40"
                        >
                            {t("Clear")}
                        </button>
                    </div>
                </div>

                {firstLoad ? (
                    <div className={FEED_GRID} aria-hidden="true">
                        {Array.from({ length: 12 }, (_, index) => (
                            <div key={index} className="aspect-square w-full animate-pulse rounded-lg bg-surface-2 motion-reduce:animate-none" />
                        ))}
                    </div>
                ) : feed.loaded && feed.items.length === 0 && feed.error === null ? (
                    <p className="py-8 text-center text-callout text-pretty text-fg-2">{t("Nothing posted here yet")}</p>
                ) : (
                    <ul className={FEED_GRID} aria-label={t("Posts")}>
                        {feed.items.map((post) => (
                            <li key={post.id}>
                                <PostTile post={post} label={describe(post)} checked={selected.has(post.id)} disabled={atLimit && !selected.has(post.id)} onToggle={() => toggle(post.id)} />
                            </li>
                        ))}
                    </ul>
                )}

                {feed.error !== null && (
                    <div role="alert" className="flex flex-col items-center gap-3 rounded-lg bg-surface-2 px-4 py-5 text-center">
                        <p className="flex items-start gap-2 text-callout text-pretty text-fg-2">
                            <CircleAlert className="mt-0.5 size-4.5 shrink-0 text-danger" aria-hidden="true" />
                            {feed.error}
                        </p>
                        <Button size="sm" variant="secondary" icon={<RotateCcw className="size-4" />} loading={feed.loading} onClick={() => void load(accountId, feed.loaded ? feed.next : null)}>
                            {t("Try again")}
                        </Button>
                    </div>
                )}

                {feed.loaded && feed.next !== null && feed.error === null && (
                    <Button variant="secondary" fullWidth loading={feed.loading} onClick={() => void load(accountId, feed.next)}>
                        {t("Load more")}
                    </Button>
                )}

                {atLimit && <p className="text-footnote text-pretty text-fg-3">{t("You can choose up to 50 posts at a time.")}</p>}
            </Panel>

            {/* Above the phone tab bar; on desktop it simply sticks to the bottom of the screen. */}
            <div className="sticky bottom-[calc(var(--tabbar-height)+max(0.75rem,var(--safe-bottom))+0.75rem)] z-30 lg:bottom-4">
                <div className="flex flex-col gap-3 rounded-xl bg-surface p-3 shadow-card ring-1 ring-separator sm:flex-row sm:items-center sm:justify-between sm:p-4">
                    <div className="flex min-w-0 flex-col gap-1">
                        <span className="text-callout font-semibold text-fg tabular-nums">{t(":count selected", { count: selected.size })}</span>
                        {error && (
                            <p role="alert" className="text-footnote text-pretty text-danger">
                                {error}
                            </p>
                        )}
                    </div>
                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                        <Button variant="secondary" loading={processing === "latest"} disabled={processing !== null} onClick={() => start("latest")} icon={<ScanSearch className="size-4.5" />}>
                            {t("Read my latest 50")}
                        </Button>
                        <Button loading={processing === "chosen"} disabled={selected.size === 0 || processing !== null} onClick={() => start("chosen")}>
                            {t("Read :count posts", { count: selected.size })}
                        </Button>
                    </div>
                </div>
            </div>

            {recent && (
                <Group>
                    <Row
                        icon={<ScanSearch />}
                        label={t("Last reading: :name · :date", { name: recent.accountName, date: recent.date })}
                        detail={recent.status === "ready" ? t(":count products found", { count: recent.itemCount }) : undefined}
                        href={route("products.from-posts.show", recent.id)}
                    />
                </Group>
            )}
        </div>
    );
}

const FEED_GRID = "grid grid-cols-3 gap-2 sm:grid-cols-4 sm:gap-3 lg:grid-cols-6";

/** One post as a square photo the owner can tick. */
function PostTile({ post, label, checked, disabled, onToggle }: { post: FeedPost; label: string; checked: boolean; disabled: boolean; onToggle: () => void }) {
    const t = useT();

    return (
        <button
            type="button"
            role="checkbox"
            aria-checked={checked}
            aria-disabled={disabled || undefined}
            aria-label={label}
            title={label}
            onClick={() => {
                if (!disabled) {
                    onToggle();
                }
            }}
            className={cn(
                "relative block aspect-square w-full overflow-hidden rounded-lg bg-surface-2 text-left transition-[transform,opacity,box-shadow] duration-150 ease-out motion-reduce:transition-none",
                "active:scale-[0.97] motion-reduce:active:scale-100",
                checked ? "scale-[0.96] ring-2 ring-accent motion-reduce:scale-100" : "ring-1 ring-separator ring-inset",
                disabled && "cursor-not-allowed opacity-40",
            )}
        >
            {post.imageUrl ? (
                <img src={post.imageUrl} alt="" loading="lazy" draggable={false} className={cn("size-full object-cover transition-opacity duration-150 ease-out", checked && "opacity-80")} />
            ) : (
                <span className="flex size-full items-start p-2 text-caption text-pretty break-words text-fg-2">
                    <span className="line-clamp-5">{post.caption ?? ""}</span>
                </span>
            )}

            {(post.video || post.photos > 1) && (
                <span className="absolute top-1.5 left-1.5 flex items-center gap-1">
                    {post.video && (
                        <span className="flex size-6 items-center justify-center rounded-full bg-black/60 text-white">
                            <Play className="size-3 fill-current" aria-hidden="true" />
                            <span className="sr-only">{t("Video")}</span>
                        </span>
                    )}
                    {post.photos > 1 && (
                        <span className="flex h-6 items-center gap-1 rounded-full bg-black/60 px-2 text-caption font-semibold text-white tabular-nums">
                            <Images className="size-3" aria-hidden="true" />
                            {post.photos}
                        </span>
                    )}
                </span>
            )}

            {post.productId !== null && <span className="absolute bottom-1.5 left-1.5 rounded-md bg-surface px-1.5 py-0.5 text-caption font-semibold text-fg shadow-card">{t("In products")}</span>}

            <span
                aria-hidden="true"
                className={cn(
                    "absolute top-1.5 right-1.5 flex size-6 items-center justify-center rounded-full border-2 transition-colors duration-150 ease-out",
                    checked ? "border-accent bg-accent text-accent-fg" : "border-white bg-black/30 text-transparent",
                )}
            >
                <Check className="size-3.5" strokeWidth={3} />
            </span>
        </button>
    );
}

function ReadingPanel({ scan }: { scan: Scan }) {
    const t = useT();

    return (
        <div className="flex flex-col gap-6">
            <Panel role="status" aria-live="polite">
                <div className="flex items-start gap-3">
                    <LoaderCircle className="mt-0.5 size-5 shrink-0 animate-spin text-accent motion-reduce:animate-none" aria-hidden="true" />
                    <div className="flex min-w-0 flex-col gap-0.5">
                        <h2 className="text-headline text-pretty text-fg">{t("Reading your posts…")}</h2>
                        <p className="text-callout text-pretty text-fg-2">
                            {scan.postsRead > 0
                                ? t(":read of :limit posts read", { read: scan.postsRead, limit: scan.limit })
                                : t("This takes a minute. You can leave this page open.")}
                        </p>
                    </div>
                </div>
                {scan.postsRead > 0 && (
                    <div className="h-1.5 overflow-hidden rounded-full bg-surface-2" aria-hidden="true">
                        <div className="h-full rounded-full bg-accent transition-[width] duration-300 ease-out" style={{ width: `${Math.min(100, (scan.postsRead / Math.max(1, scan.limit)) * 100)}%` }} />
                    </div>
                )}
            </Panel>

            {/* The same small tiles the found products will appear as. */}
            <div className="grid grid-cols-3 gap-x-2 gap-y-4 rounded-xl bg-surface p-3 shadow-card sm:grid-cols-4 sm:gap-x-3 sm:p-4 md:grid-cols-5 lg:grid-cols-6 xl:grid-cols-7" aria-hidden="true">
                {Array.from({ length: 14 }, (_, index) => (
                    <div key={index} className="flex flex-col gap-1.5">
                        <div className="aspect-square w-full animate-pulse rounded-lg bg-surface-2 motion-reduce:animate-none" />
                        <div className="h-3 w-4/5 animate-pulse rounded-full bg-surface-2 motion-reduce:animate-none" />
                        <div className="h-3 w-2/5 animate-pulse rounded-full bg-surface-2 motion-reduce:animate-none" />
                    </div>
                ))}
            </div>
        </div>
    );
}

function FailedPanel({ scan }: { scan: Scan }) {
    const t = useT();

    return (
        <Panel className="items-start">
            <div className="flex items-start gap-3">
                <CircleAlert className="mt-0.5 size-5 shrink-0 text-danger" aria-hidden="true" />
                <p role="alert" className="text-callout text-pretty text-fg">
                    {scan.error ?? t("Something went wrong while reading your posts. Try again.")}
                </p>
            </div>
            <LinkButton href={route("products.from-posts.create")} icon={<ScanSearch className="size-4.5" />}>
                {t("Try again")}
            </LinkButton>
        </Panel>
    );
}

function NothingFoundPanel({ scan }: { scan: Scan }) {
    const t = useT();

    return (
        <Panel className="items-center py-10 text-center">
            <div className="flex size-14 items-center justify-center rounded-xl bg-surface-2 text-fg-2">
                <ScanSearch className="size-6" aria-hidden="true" />
            </div>
            <div className="flex max-w-md flex-col gap-1">
                <h2 className="text-headline text-pretty text-fg">{t("We did not find products in these posts")}</h2>
                <p className="text-callout text-pretty text-fg-2">{t(":count posts were read, but none looked like something you sell. You can add products yourself.", { count: scan.postsRead })}</p>
            </div>
            <div className="flex flex-col gap-3 sm:flex-row">
                <LinkButton href={route("products.create")} icon={<Plus className="size-4.5" />}>
                    {t("Add product")}
                </LinkButton>
                <LinkButton href={route("products.import.create")} variant="secondary" icon={<FileSpreadsheet className="size-4.5" />}>
                    {t("Import from Excel")}
                </LinkButton>
            </div>
        </Panel>
    );
}

/** One card on the page: a suggestion read from the posts, or an extra product the owner made from the same posts. */
interface CardEntry {
    key: string;
    item: Suggestion;
    extra: boolean;
}

const MAX_EXTRA = 20;
const MAX_PHOTOS = 9;

function Suggestions({ scan }: { scan: Scan }) {
    const t = useT();
    const catalog = useCatalog();
    const [cards, setCards] = useState<CardEntry[]>(() => scan.items.map((item) => ({ key: item.key, item, extra: false })));
    const [drafts, setDrafts] = useState<Record<string, Draft>>(() => Object.fromEntries(scan.items.map((item) => [item.key, toDraft(item)])));
    const [selected, setSelected] = useState<Set<string>>(() => new Set(scan.items.filter(isSelectableByDefault).map((item) => item.key)));
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, ProductErrors>>({});
    const [message, setMessage] = useState<string | undefined>();
    const [showMissing, setShowMissing] = useState(false);
    const [editorOpen, setEditorOpen] = useState(false);
    // Kept after the sheet closes so its content does not vanish while it slides away.
    const [activeKey, setActiveKey] = useState<string | null>(null);
    const [flashKey, setFlashKey] = useState<string | null>(null);
    const tileRefs = useRef<Record<string, HTMLLIElement | null>>({});
    const flashTimer = useRef<number | undefined>(undefined);

    useEffect(() => () => window.clearTimeout(flashTimer.current), []);

    const activeCard = cards.find((card) => card.key === activeKey) ?? null;

    const openEditor = (key: string) => {
        setActiveKey(key);
        setEditorOpen(true);
    };

    const hasProblem = (key: string) => Boolean(errors[key]) || (showMissing && selected.has(key) && needsAttention(key));

    /** What to fix on a product, in a few words: the server's first complaint, else a missing name or price. */
    const issueOf = (key: string): string | undefined => {
        const own = errors[key];
        const fromServer = own ? ERROR_ORDER.map((field) => own[field]).find(Boolean) : undefined;

        if (fromServer) {
            return fromServer;
        }

        if (!showMissing || !selected.has(key)) {
            return undefined;
        }

        const draft = drafts[key];

        return draft.name.trim() === "" ? t("Add a name.") : draft.price.trim() === "" ? t("Add a price.") : undefined;
    };

    /** Brings the first tile with a problem into view and rings it for a moment. */
    const revealTile = (key: string | undefined) => {
        if (!key) {
            return;
        }

        const reduce = window.matchMedia("(prefers-reduced-motion: reduce)").matches;

        tileRefs.current[key]?.scrollIntoView({ block: "center", behavior: reduce ? "auto" : "smooth" });
        setFlashKey(key);
        window.clearTimeout(flashTimer.current);
        flashTimer.current = window.setTimeout(() => setFlashKey(null), 1600);
    };

    const selectable = cards.filter((card) => !isLocked(card.item) || card.extra);
    const chosen = cards.filter((card) => selected.has(card.key));
    const categories = useMemo(() => {
        const names = new Set<string>();

        Object.values(drafts).forEach((draft) => {
            const name = draft.category.trim();

            if (name !== "") {
                names.add(name);
            }
        });

        return [...names];
    }, [drafts]);

    const update = (key: string, patch: Partial<Draft>) => {
        setDrafts((current) => ({ ...current, [key]: { ...current[key], ...patch } }));
        setErrors((current) => {
            if (!current[key]) {
                return current;
            }

            const next = { ...current };
            delete next[key];

            return next;
        });
    };

    const toggle = (key: string) => {
        setSelected((current) => {
            const next = new Set(current);

            if (!next.delete(key)) {
                next.add(key);
            }

            return next;
        });
    };

    const addExtra = (card: CardEntry): string | null => {
        const base = card.item;
        const used = new Set(cards.map((entry) => entry.key));
        let number = 1;

        while (used.has(`${base.key}~${number}`)) {
            number++;
        }

        if (number > MAX_EXTRA) {
            return null;
        }

        const key = `${base.key}~${number}`;
        const after = cards.reduce((last, entry, index) => (entry.item.key === base.key ? index : last), 0);

        setCards((current) => [...current.slice(0, after + 1), { key, item: base, extra: true }, ...current.slice(after + 1)]);
        setDrafts((current) => ({ ...current, [key]: { name: "", price: "", sizes: [], colors: [], category: "", description: "", ai_notes: "", stock: 1, photos: [] } }));
        setSelected((current) => new Set(current).add(key));

        return key;
    };

    const removeExtra = (key: string) => {
        setCards((current) => current.filter((card) => card.key !== key));
        setSelected((current) => {
            const next = new Set(current);
            next.delete(key);

            return next;
        });
    };

    const needsAttention = (key: string) => {
        const draft = drafts[key];

        return draft.name.trim() === "" || draft.price.trim() === "";
    };

    const submit = () => {
        setMessage(undefined);

        if (chosen.some((card) => needsAttention(card.key))) {
            setShowMissing(true);
            setMessage(t("Fill in the name and price of every ticked product. The ones missing them are marked in red; tap one to fill it in."));
            revealTile(cards.find((card) => selected.has(card.key) && needsAttention(card.key))?.key);

            return;
        }

        const submitted = chosen.map((card) => ({ key: card.key, ...drafts[card.key] }));

        router.post(
            route("products.from-posts.add", scan.id),
            {
                items: submitted.map((draft) => ({
                    key: draft.key,
                    name: draft.name.trim(),
                    price: draft.price.trim(),
                    sizes: draft.sizes,
                    colors: draft.colors,
                    category: draft.category.trim() === "" ? null : draft.category.trim(),
                    description: draft.description.trim() === "" ? null : draft.description.trim(),
                    ai_notes: draft.ai_notes.trim() === "" ? null : draft.ai_notes.trim(),
                    stock: draft.stock,
                    photos: draft.photos,
                })),
            },
            {
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onError: (serverErrors) => {
                    const byKey: Record<string, ProductErrors> = {};

                    Object.entries(serverErrors).forEach(([path, text]) => {
                        const match = path.match(/^items\.(\d+)\.(\w+)(?:\.\d+)?$/);

                        if (match) {
                            const key = submitted[Number(match[1])]?.key;

                            if (key) {
                                byKey[key] = { ...byKey[key], [match[2]]: text };
                            }
                        }
                    });

                    setErrors(byKey);
                    revealTile(cards.find((card) => byKey[card.key])?.key);
                    const names = cards
                        .filter((card) => byKey[card.key])
                        .map((card) => drafts[card.key].name.trim() || t("Untitled product"))
                        .join(", ");

                    setMessage(
                        serverErrors.items ??
                            (names !== "" ? t("Fix these products before adding them: :names. The reason is under each one; tap it to change it.", { names }) : Object.values(serverErrors)[0]),
                    );
                },
            },
        );
    };

    return (
        <div className="flex flex-col gap-4">
            <p className="px-1 text-callout text-pretty text-fg-2">
                {t(":count products found in :posts posts", { count: scan.items.length, posts: scan.postsRead })}
                <span className="text-fg-3"> · {scan.byAi ? t("Read by AI") : t("Read from captions only")}</span>
            </p>

            <ul aria-label={t("Products")} className="grid grid-cols-3 gap-x-2 gap-y-4 rounded-xl bg-surface p-3 shadow-card sm:grid-cols-4 sm:gap-x-3 sm:p-4 md:grid-cols-5 lg:grid-cols-6 xl:grid-cols-7">
                {cards.map((card) => (
                    <ProductTile
                        key={card.key}
                        card={card}
                        draft={drafts[card.key]}
                        checked={selected.has(card.key)}
                        problem={hasProblem(card.key)}
                        issue={issueOf(card.key)}
                        flash={flashKey === card.key}
                        onOpen={() => openEditor(card.key)}
                        onToggle={() => toggle(card.key)}
                        register={(element) => {
                            tileRefs.current[card.key] = element;
                        }}
                    />
                ))}
            </ul>

            <Sheet open={editorOpen} onOpenChange={setEditorOpen} title={t("Edit product")}>
                {activeCard && (
                    <ProductEditor
                        key={activeCard.key}
                        item={activeCard.item}
                        extra={activeCard.extra}
                        draft={drafts[activeCard.key]}
                        checked={selected.has(activeCard.key)}
                        onToggle={() => toggle(activeCard.key)}
                        onChange={(patch) => update(activeCard.key, patch)}
                        onAddExtra={() => {
                            const added = addExtra(activeCard);

                            if (added) {
                                setActiveKey(added);
                            }
                        }}
                        onRemove={() => {
                            setActiveKey(activeCard.item.key);
                            removeExtra(activeCard.key);
                        }}
                        onDone={() => setEditorOpen(false)}
                        canAddExtra={cards.filter((entry) => entry.item.key === activeCard.item.key && entry.extra).length < MAX_EXTRA}
                        errors={errors[activeCard.key]}
                        showMissing={showMissing}
                        categories={categories}
                        firstLabel={catalog.first}
                        secondLabel={catalog.second}
                    />
                )}
            </Sheet>

            {/* Above the phone tab bar; on desktop it simply sticks to the bottom of the screen. */}
            <div className="sticky bottom-[calc(var(--tabbar-height)+max(0.75rem,var(--safe-bottom))+0.75rem)] z-30 lg:bottom-4">
                <div className="flex flex-col gap-3 rounded-xl bg-surface p-3 shadow-card ring-1 ring-separator sm:flex-row sm:items-center sm:justify-between sm:p-4">
                    <div className="flex min-w-0 flex-col gap-1">
                        <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                            <span className="text-callout font-semibold text-fg tabular-nums">{t(":count selected", { count: chosen.length })}</span>
                            <button
                                type="button"
                                onClick={() => setSelected(new Set(selectable.map((card) => card.key)))}
                                className="pressable min-h-9 text-footnote font-semibold text-accent"
                            >
                                {t("Select all")}
                            </button>
                            <button type="button" onClick={() => setSelected(new Set())} className="pressable min-h-9 text-footnote font-semibold text-fg-2 hover:text-fg">
                                {t("Clear")}
                            </button>
                        </div>
                        {message && (
                            <p role="alert" className="text-footnote text-pretty text-danger">
                                {message}
                            </p>
                        )}
                    </div>
                    <Button loading={processing} disabled={chosen.length === 0} onClick={submit} className="max-sm:w-full">
                        {t("Add :count products", { count: chosen.length })}
                    </Button>
                </div>
            </div>
        </div>
    );
}

/** The price as a tile shows it: "45 ₾" for lari, "$45" for dollars and euros. */
const formatPrice = (price: string) => (symbolFirst() ? `${currencySymbol()}${price}` : `${price} ${currencySymbol()}`);

interface TileProps {
    card: CardEntry;
    draft: Draft;
    checked: boolean;
    problem: boolean;
    issue?: string;
    flash: boolean;
    onOpen: () => void;
    onToggle: () => void;
    register: (element: HTMLLIElement | null) => void;
}

/** One product as a small square photo with its name and price. Pressing it opens the editor; the corner tick adds or skips it. */
function ProductTile({ card, draft, checked, problem, issue, flash, onOpen, onToggle, register }: TileProps) {
    const t = useT();
    const { item, extra } = card;
    const locked = isLocked(item) && !extra;
    const mainPhoto = draft.photos.length > 0 ? (item.photos[draft.photos[0]]?.url ?? null) : null;
    const name = draft.name.trim();
    const price = draft.price.trim();
    const label = [name !== "" ? name : t("Add a name."), price !== "" ? formatPrice(price) : t("Add price"), issue].filter(Boolean).join(", ");

    return (
        <li ref={register} className={cn("relative scroll-mt-24", locked && "opacity-60")}>
            <button
                type="button"
                aria-label={label}
                aria-haspopup="dialog"
                onClick={onOpen}
                className="pressable flex w-full flex-col gap-1.5 rounded-lg text-left transition-transform duration-150 ease-out motion-reduce:transition-none"
            >
                <span
                    className={cn(
                        "relative block aspect-square w-full overflow-hidden rounded-lg bg-surface-2 transition-shadow duration-300 ease-out motion-reduce:transition-none",
                        flash ? "ring-4 ring-danger" : problem ? "ring-2 ring-danger" : checked && !locked ? "ring-2 ring-accent" : "ring-1 ring-separator ring-inset",
                    )}
                >
                    {mainPhoto ? (
                        <img src={mainPhoto} alt="" loading="lazy" draggable={false} className="size-full object-cover" />
                    ) : (
                        <span className="flex size-full items-center justify-center text-fg-3">
                            <ImageIcon className="size-6" aria-hidden="true" />
                        </span>
                    )}
                    {draft.photos.length > 1 && (
                        <span className="absolute right-1.5 bottom-1.5 flex h-5 items-center rounded-full bg-black/60 px-1.5 text-caption font-semibold text-white tabular-nums">+{draft.photos.length - 1}</span>
                    )}
                </span>

                <span className="flex min-w-0 flex-col gap-0.5 px-0.5">
                    <span className={cn("line-clamp-2 text-footnote font-medium text-pretty break-words", name !== "" ? "text-fg" : "text-warning")}>{name !== "" ? name : t("Add a name.")}</span>
                    {price !== "" ? (
                        <span className="text-caption text-fg-2 tabular-nums">{formatPrice(price)}</span>
                    ) : (
                        <span className="text-caption font-medium text-warning">{t("Add price")}</span>
                    )}
                    {problem && issue && <span className="text-caption font-medium text-pretty text-danger">{issue}</span>}
                    {(locked || item.existingProduct || extra) && (
                        <span className="mt-0.5 flex flex-wrap gap-1">
                            {locked ? <Badge tone="success">{t("Added")}</Badge> : item.existingProduct ? <Badge>{t("Already in your products")}</Badge> : <Badge>{t("New")}</Badge>}
                        </span>
                    )}
                </span>
            </button>

            {!locked && (
                <button
                    type="button"
                    role="checkbox"
                    aria-checked={checked}
                    aria-label={t("Add this product")}
                    onClick={(event) => {
                        event.stopPropagation();
                        onToggle();
                    }}
                    className="pressable absolute top-0 left-0 flex size-10 items-start justify-start p-1.5"
                >
                    <span
                        aria-hidden="true"
                        className={cn(
                            "flex size-6 items-center justify-center rounded-full border-2 transition-colors duration-150 ease-out",
                            checked ? "border-accent bg-accent text-accent-fg" : "border-white bg-black/30 text-transparent",
                        )}
                    >
                        <Check className="size-3.5" strokeWidth={3} />
                    </span>
                </button>
            )}
        </li>
    );
}

interface EditorProps {
    item: Suggestion;
    extra: boolean;
    draft: Draft;
    checked: boolean;
    onToggle: () => void;
    onChange: (patch: Partial<Draft>) => void;
    onAddExtra: () => void;
    onRemove: () => void;
    onDone: () => void;
    canAddExtra: boolean;
    errors?: ProductErrors;
    showMissing: boolean;
    categories: string[];
    firstLabel: string;
    secondLabel: string;
}

/** Every field of one product, shown inside the sheet. Edits go straight into the page's drafts. */
function ProductEditor({ item, extra, draft, checked, onToggle, onChange, onAddExtra, onRemove, onDone, canAddExtra, errors, showMissing, categories, firstLabel, secondLabel }: EditorProps) {
    const t = useT();
    const moneyField = useMoneyAdornment();
    const [more, setMore] = useState(draft.description.trim() !== "");
    const locked = isLocked(item) && !extra;
    const nameError = errors?.name ?? (checked && showMissing && draft.name.trim() === "" ? t("Add a name.") : undefined);
    const priceError = errors?.price ?? (checked && showMissing && draft.price.trim() === "" ? t("Add a price.") : undefined);
    const currentCategory = draft.category.trim().toLocaleLowerCase();
    const mainPhoto = draft.photos.length > 0 ? (item.photos[draft.photos[0]]?.url ?? null) : null;

    const togglePhoto = (index: number) => {
        if (draft.photos.includes(index)) {
            onChange({ photos: draft.photos.filter((photo) => photo !== index) });
        } else if (draft.photos.length < MAX_PHOTOS) {
            onChange({ photos: [...draft.photos, index] });
        }
    };

    return (
        <div className="flex flex-col gap-4 pb-2">
            <div className="h-48 w-full overflow-hidden rounded-lg bg-surface-2 sm:h-56">
                {mainPhoto ? (
                    <img src={mainPhoto} alt="" className="size-full object-cover" />
                ) : (
                    <div className="flex size-full items-center justify-center text-fg-3">
                        <ImageIcon className="size-8" aria-hidden="true" />
                    </div>
                )}
            </div>

            {(item.existingProduct || locked) && (
                <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                    {locked ? (
                        <Badge tone="success">{t("Added")}</Badge>
                    ) : (
                        item.existingProduct && (
                            <>
                                <Badge>{t("Already in your products")}</Badge>
                                <Link href={route("products.edit", item.existingProduct.id)} className="text-footnote text-pretty text-accent hover:underline">
                                    {item.existingProduct.name}
                                </Link>
                            </>
                        )
                    )}
                </div>
            )}

            {(errors?.key || errors?.photos) && (
                <div role="alert" className="flex gap-2 rounded-lg bg-danger/10 px-3 py-2.5 text-footnote text-pretty text-danger">
                    <CircleAlert className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <span className="flex flex-col gap-0.5">
                        {errors.key && <span>{errors.key}</span>}
                        {errors.photos && <span>{errors.photos}</span>}
                    </span>
                </div>
            )}

            {!locked && <Toggle checked={checked} onChange={onToggle} label={t("Add this product")} />}

            <fieldset disabled={locked} className="flex min-w-0 flex-col gap-3 border-0 p-0">
                {item.photos.length > 1 && (
                    <div className="flex flex-col gap-1.5">
                        <span className="px-1 text-footnote font-medium text-fg-2">{t("Photos of this product")}</span>
                        <div role="group" aria-label={t("Photos of this product")} className="flex flex-wrap gap-1.5">
                            {item.photos.map((photo, index) => {
                                const order = draft.photos.indexOf(index);
                                const isChosen = order !== -1;

                                return (
                                    <button
                                        key={photo.url}
                                        type="button"
                                        aria-pressed={isChosen}
                                        aria-label={isChosen ? `${t("Photo :number", { number: index + 1 })} · ${order + 1}` : t("Photo :number", { number: index + 1 })}
                                        onClick={() => togglePhoto(index)}
                                        className={cn(
                                            "pressable relative size-14 shrink-0 overflow-hidden rounded-lg bg-surface-2",
                                            isChosen ? "ring-2 ring-accent" : "opacity-60 ring-1 ring-separator ring-inset hover:opacity-100",
                                        )}
                                    >
                                        <img src={photo.url} alt="" loading="lazy" draggable={false} className="size-full object-cover" />
                                        {isChosen && (
                                            <span className="absolute top-0.5 left-0.5 flex size-4 items-center justify-center rounded-full bg-accent text-caption leading-none font-bold text-accent-fg tabular-nums">
                                                {order + 1}
                                            </span>
                                        )}
                                    </button>
                                );
                            })}
                        </div>
                    </div>
                )}

                <TextField compact label={t("Product name")} value={draft.name} onChange={(event) => onChange({ name: event.target.value })} error={nameError} maxLength={160} />

                <div className="grid grid-cols-2 gap-3">
                    <TextField
                        compact
                        label={t("Selling price")}
                        inputMode="decimal"
                        value={draft.price}
                        onChange={(event) => onChange({ price: event.target.value })}
                        error={priceError}
                        placeholder="0"
                        {...moneyField}
                    />
                    <div className="flex flex-col gap-1.5">
                        <span className="px-1 text-footnote font-medium text-fg-2">{t("Stock")}</span>
                        <Stepper label={t("Stock")} value={draft.stock} onChange={(stock) => onChange({ stock })} invalid={Boolean(errors?.stock)} />
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-3 min-[480px]:grid-cols-2">
                    <ChipEditor label={firstLabel} values={draft.sizes} onChange={(sizes) => onChange({ sizes })} error={errors?.sizes} />
                    <ChipEditor label={secondLabel} values={draft.colors} onChange={(colors) => onChange({ colors })} error={errors?.colors} />
                </div>

                <div className="flex flex-col gap-2">
                    <TextField compact label={t("Category")} value={draft.category} onChange={(event) => onChange({ category: event.target.value })} error={errors?.category} maxLength={60} placeholder={t("e.g. Dresses")} />
                    {categories.length > 0 && (
                        <div className="flex flex-wrap gap-1.5" role="group" aria-label={t("Categories")}>
                            {categories.slice(0, 6).map((name) => {
                                const isCurrent = name.toLocaleLowerCase() === currentCategory;

                                return (
                                    <button
                                        key={name}
                                        type="button"
                                        aria-pressed={isCurrent}
                                        onClick={() => onChange({ category: isCurrent ? "" : name })}
                                        className={cn("pressable min-h-8 rounded-full px-3 text-caption font-semibold", isCurrent ? "bg-accent text-accent-fg" : "bg-surface-2 text-fg-2 hover:text-fg")}
                                    >
                                        {name}
                                    </button>
                                );
                            })}
                        </div>
                    )}
                </div>

                <TextArea
                    label={t("Information for the assistant (optional)")}
                    value={draft.ai_notes}
                    onChange={(event) => onChange({ ai_notes: event.target.value })}
                    error={errors?.ai_notes}
                    rows={2}
                    maxLength={1000}
                    placeholder={t("e.g. Original, comes with an authenticity card, 1 year warranty")}
                    hint={t("Your auto-responder will know this about the product and help the buyer better. Not shown on your website.")}
                />

                <div className="flex flex-col gap-2">
                    <button
                        type="button"
                        aria-expanded={more}
                        onClick={() => setMore((open) => !open)}
                        className="pressable flex min-h-9 items-center gap-1.5 self-start rounded-lg px-1 text-footnote font-semibold text-fg-2 hover:text-fg"
                    >
                        <ChevronDown className={cn("size-4 transition-transform duration-150 ease-out motion-reduce:transition-none", more && "rotate-180")} aria-hidden="true" />
                        {t("More")}
                    </button>
                    {more && (
                        <TextArea label={t("Description (optional)")} value={draft.description} onChange={(event) => onChange({ description: event.target.value })} error={errors?.description} rows={3} maxLength={3000} />
                    )}
                </div>
            </fieldset>

            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                <div className="flex flex-wrap items-center gap-x-4">
                    {canAddExtra && (
                        <button type="button" onClick={onAddExtra} className="pressable inline-flex min-h-9 items-center gap-1.5 text-footnote font-semibold text-accent">
                            <Plus className="size-4" aria-hidden="true" />
                            {t("Another product from this post")}
                        </button>
                    )}
                    {item.permalink && (
                        <a href={item.permalink} target="_blank" rel="noopener noreferrer" className="inline-flex min-h-9 items-center gap-1.5 text-footnote font-semibold text-accent hover:underline">
                            <ExternalLink className="size-4" aria-hidden="true" />
                            {t("See the post")}
                        </a>
                    )}
                </div>
                {extra && (
                    <button type="button" onClick={onRemove} className="pressable inline-flex min-h-9 items-center gap-1.5 text-footnote font-semibold text-fg-2 hover:text-danger">
                        <X className="size-4" aria-hidden="true" />
                        {t("Remove this product")}
                    </button>
                )}
            </div>

            <Button fullWidth onClick={onDone}>
                {t("Done")}
            </Button>
        </div>
    );
}

/** Small tags with a remove cross and one tiny input: Enter or a comma adds what was typed. */
function ChipEditor({ label, values, onChange, error }: { label: string; values: string[]; onChange: (values: string[]) => void; error?: string }) {
    const t = useT();
    const [text, setText] = useState("");
    const input = useRef<HTMLInputElement>(null);

    const add = (raw: string) => {
        const additions = raw
            .split(",")
            .map((part) => part.trim())
            .filter((part) => part !== "" && !values.some((value) => value.toLocaleLowerCase() === part.toLocaleLowerCase()));

        if (additions.length > 0) {
            onChange([...values, ...additions]);
        }

        setText("");
    };

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === "Enter" || event.key === ",") {
            event.preventDefault();
            add(text);
        } else if (event.key === "Backspace" && text === "" && values.length > 0) {
            onChange(values.slice(0, -1));
        }
    };

    return (
        <div className="flex flex-col gap-1.5">
            <span className="px-1 text-footnote font-medium text-fg-2">{label}</span>
            <div
                onClick={() => input.current?.focus()}
                className={cn(
                    "flex min-h-12 flex-wrap items-center gap-1.5 rounded-lg border bg-surface-2 p-1.5 transition-[border-color,background-color,box-shadow] duration-150 ease-out",
                    "focus-within:border-accent focus-within:bg-surface focus-within:shadow-[0_0_0_4px_var(--accent-soft)]",
                    error ? "border-danger" : "border-transparent",
                )}
            >
                {values.map((value) => (
                    <span key={value} className="flex min-h-8 items-center gap-1 rounded-lg bg-surface py-1 pr-1 pl-2.5 text-footnote font-semibold text-fg shadow-[inset_0_0_0_1px_var(--line)]">
                        <span className="text-pretty">{value}</span>
                        <button
                            type="button"
                            onClick={() => onChange(values.filter((item) => item !== value))}
                            aria-label={t("Remove :name", { name: value })}
                            className="pressable flex size-6 items-center justify-center rounded-md text-fg-3 hover:text-danger"
                        >
                            <X className="size-3.5" aria-hidden="true" />
                        </button>
                    </span>
                ))}
                <input
                    ref={input}
                    value={text}
                    onChange={(event) => setText(event.target.value)}
                    onKeyDown={onKeyDown}
                    onBlur={() => add(text)}
                    aria-label={t("Add :option", { option: label })}
                    placeholder={values.length === 0 ? t("Type and press Enter") : ""}
                    enterKeyHint="done"
                    className="h-8 min-w-24 flex-1 bg-transparent px-2 text-body text-fg outline-none placeholder:text-fg-3"
                />
            </div>
            {error && (
                <p role="alert" className="px-1 text-footnote text-danger">
                    {error}
                </p>
            )}
        </div>
    );
}
