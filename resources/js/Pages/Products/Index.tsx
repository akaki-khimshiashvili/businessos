import { InfiniteScroll, Link, router, usePoll } from "@inertiajs/react";
import {
    Languages,
    BellRing,
    Boxes,
    ChevronRight,
    FileSpreadsheet,
    Package,
    PackageMinus,
    PackageX,
    ScanSearch,
    Plus,
    SearchX,
    Tag,
    Tags,
    CircleCheck,
    type LucideIcon,
} from "lucide-react";
import { useEffect, useState, type CSSProperties } from "react";
import { ShopifyIcon } from "@/Components/icons/ShopifyIcon";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SectionTabs } from "@/Components/SectionTabs";
import { SearchField } from "@/Components/SearchField";
import { AssignBar, UncategorizedIntro, UncategorizedRow } from "@/Components/products/UncategorizedList";
import { Badge } from "@/Components/ui/Badge";
import { Button, LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { GLOSS, type GlossTone } from "@/Components/ui/Glass";
import { Spinner } from "@/Components/ui/Spinner";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { formatMoney } from "@/lib/money";
import { useCatalog } from "@/lib/catalog";

export interface ProductListItem {
    id: number;
    name: string;
    nameEn?: string | null;
    /** AI named it in Georgian from nameEn, and the owner has not renamed it since. */
    nameTranslated?: boolean;
    sku: string | null;
    category: string | null;
    sellPrice: number;
    costPrice: number | null;
    stock: number;
    lowStock: boolean;
    sizes: string[];
    colorCount: number;
    /** Every size/color with what is left of it. */
    variants: { id: number; label: string; stock: number }[];
    imageUrl: string | null;
    isActive: boolean;
}

type StockFilter = "low" | "out";

interface Props {
    products: { data: ProductListItem[] };
    filters: { q: string; stock: StockFilter | null; category: "none" | null };
    counts: { all: number; low: number; out: number };
    /** Products without a category (within the search). */
    uncategorized: number;
    /** Categories to give them; filled only while that list is open. */
    categoryNames: string[];
    canAutoSort: boolean;
    total: number;
    /** A size at or below this many counts as running low. */
    lowThreshold: number;
    /** Products for sale out of the plan's limit; null when the plan has none. */
    productLimit: { used: number; limit: number } | null;
    canImport: boolean;
    hasAnyProducts: boolean;
    /** Whether any product has a category (none yet: the page offers to make them). */
    hasCategories: boolean;
    canManageCategories: boolean;
    /** Buyers waiting for a sold-out size (or told by nobody yet that it is back). */
    waitingCount: number;
    /** Products without an English name, and whether AI can translate them. */
    missingEnglish: number;
    canTranslate: boolean;
    /** The connected Shopify store, for the owner's "Sync with Shopify" button (null: no store, or not the owner). */
    shopify: { status: "active" | "importing" | "error"; polledAt: string | null; progress: { done: number; total: number | null } } | null;
}

/** Columns of the wide-screen rows: product · sizes · price · stock · arrow. */
const COLUMNS =
    "md:grid md:grid-cols-[minmax(0,1.3fr)_minmax(0,1.2fr)_7.5rem_6.5rem_1.25rem] md:gap-4";

export default function ProductsIndex({
    products,
    filters,
    counts,
    uncategorized,
    categoryNames,
    canAutoSort,
    total,
    lowThreshold,
    productLimit,
    canImport,
    hasAnyProducts,
    hasCategories,
    canManageCategories,
    waitingCount,
    missingEnglish,
    canTranslate,
    shopify,
}: Props) {
    const t = useT();
    const catalog = useCatalog();
    const [translating, setTranslating] = useState(false);
    // Products ticked in the "without a category" list.
    const [selected, setSelected] = useState<number[]>([]);
    const sortingOut = filters.category === "none" && canManageCategories;
    // With no categories at all the page offers to make them instead (below).
    const showUncategorized = filters.category === "none" || (hasCategories && uncategorized > 0);

    const visit = (next: Partial<Props["filters"]>) => {
        const merged = { ...filters, ...next };
        setSelected([]);

        router.get(
            route("products.index"),
            {
                ...(merged.q ? { q: merged.q } : {}),
                ...(merged.stock ? { stock: merged.stock } : {}),
                ...(merged.category ? { category: merged.category } : {}),
            },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                // `reset` alone would reload only the list and leave the filters stale.
                only: [
                    "products",
                    "productLimit",
                    "filters",
                    "counts",
                    "uncategorized",
                    "categoryNames",
                    "total",
                    "hasAnyProducts",
                ],
                reset: ["products"],
            },
        );
    };

    const syncing = shopify?.status === "importing";

    // While the sync runs, the button's numbers refresh themselves every moment, then stop.
    const { start, stop } = usePoll(1500, { only: ["shopify"] }, { autoStart: false });

    useEffect(() => {
        if (syncing) {
            start();
        } else {
            stop();
        }
    }, [syncing, start, stop]);

    const shopifyButton =
        shopify === null ? null : shopify.status === "error" ? (
            <LinkButton
                href={route("settings.channels")}
                variant="secondary"
                size="sm"
                className="text-warning"
                icon={<ShopifyIcon className="size-4" />}
            >
                <span className="max-sm:sr-only">{t("Shopify needs reconnecting")}</span>
            </LinkButton>
        ) : (
            <Button
                variant="secondary"
                size="sm"
                loading={syncing}
                disabled={syncing}
                title={!syncing && shopify.polledAt ? t("Synced :time", { time: shopify.polledAt }) : undefined}
                icon={<ShopifyIcon className="size-4" />}
                onClick={() => router.post(route("products.shopify-sync"), {}, { preserveScroll: true, only: ["shopify"] })}
            >
                <span className={cn(!syncing && "max-sm:sr-only")}>
                    {syncing
                        ? shopify.progress.total
                            ? `${Math.min(shopify.progress.done, shopify.progress.total)} / ${shopify.progress.total}`
                            : t("Syncing with Shopify…")
                        : t("Sync with Shopify")}
                </span>
                {!syncing && shopify.polledAt && <span className="text-fg-3 max-md:hidden">· {t("Synced :time", { time: shopify.polledAt })}</span>}
            </Button>
        );

    const actions = (
        <>
            {shopifyButton}
            {canImport && (
                <LinkButton
                    href={route("products.from-posts.create")}
                    variant="secondary"
                    size="sm"
                    icon={<ScanSearch className="size-4" />}
                >
                    <span className="max-sm:sr-only">{t("From your posts")}</span>
                </LinkButton>
            )}
            {canImport && (
                <LinkButton
                    href={route("products.import.create")}
                    variant="secondary"
                    size="sm"
                    icon={<FileSpreadsheet className="size-4" />}
                >
                    <span className="max-sm:sr-only">{t("Import")}</span>
                </LinkButton>
            )}
            <LinkButton
                href={route("products.create")}
                size="sm"
                icon={<Plus className="size-4" strokeWidth={2.5} />}
            >
                {t("Add")}
            </LinkButton>
        </>
    );

    if (!hasAnyProducts) {
        return (
            <Page>
                <PageHeader title={t("Products")} />
                <EmptyState
                    icon={<Package />}
                    title={t("No products yet")}
                    description={t(
                        "Add products with sizes, colors and stock, or import them from Excel.",
                    )}
                    action={
                        <div className="flex flex-col items-center gap-3 sm:flex-row">
                            <LinkButton
                                href={route("products.create")}
                                icon={<Plus className="size-4.5" />}
                            >
                                {t("Add product")}
                            </LinkButton>
                            {canImport && (
                                <LinkButton
                                    href={route("products.from-posts.create")}
                                    variant="secondary"
                                    icon={<ScanSearch className="size-4.5" />}
                                >
                                    {t("From your posts")}
                                </LinkButton>
                            )}
                            {canImport && (
                                <LinkButton
                                    href={route("products.import.create")}
                                    variant="secondary"
                                    icon={
                                        <FileSpreadsheet className="size-4.5" />
                                    }
                                >
                                    {t("Import from Excel")}
                                </LinkButton>
                            )}
                        </div>
                    }
                />
            </Page>
        );
    }

    const showsCost = products.data.some(
        (product) => product.costPrice !== null,
    );

    return (
        <Page>
            <PageHeader
                title={t("Products")}
                subtitle={productLimit ? <span className="tabular-nums">{t(":used of :limit products for sale", { used: productLimit.used, limit: productLimit.limit })}</span> : undefined}
                actions={actions}
            />
            <SectionTabs section="products" />

            {/* Stock at a glance; each tile filters the list (tap again to show everything). */}
            <div className={cn("mb-6 grid gap-3 sm:gap-4", showUncategorized ? "grid-cols-2 lg:grid-cols-4" : "grid-cols-3")}>
                <StockTile
                    icon={Boxes}
                    tone="steel"
                    label={t("All products")}
                    count={counts.all}
                    selected={filters.stock === null && filters.category === null}
                    onClick={() => visit({ stock: null, category: null })}
                />
                <StockTile
                    icon={PackageMinus}
                    tone="amber"
                    label={t("Running low")}
                    count={counts.low}
                    selected={filters.stock === "low"}
                    alert={counts.low > 0}
                    onClick={() =>
                        visit({ stock: filters.stock === "low" ? null : "low", category: null })
                    }
                />
                <StockTile
                    icon={PackageX}
                    tone="rose"
                    label={t("Out of stock")}
                    count={counts.out}
                    selected={filters.stock === "out"}
                    alert={counts.out > 0}
                    onClick={() =>
                        visit({ stock: filters.stock === "out" ? null : "out", category: null })
                    }
                />
                {showUncategorized && (
                    <StockTile
                        icon={Tag}
                        tone="amber"
                        label={t("Without a category")}
                        count={uncategorized}
                        selected={filters.category === "none"}
                        alert={uncategorized > 0}
                        onClick={() => visit({ stock: null, category: filters.category === "none" ? null : "none" })}
                    />
                )}
            </div>

            {waitingCount > 0 && !sortingOut && (
                <Link
                    prefetch
                    href={route("customers.waiting")}
                    className="group lift mb-6 flex items-center gap-3 rounded-xl bg-surface p-4 shadow-card sm:p-5"
                >
                    <span className="flex size-10 shrink-0 items-center justify-center rounded-lg icon-tile">
                        <BellRing className="size-5" />
                    </span>
                    <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                        <span className="text-callout font-semibold text-fg">
                            {waitingCount === 1
                                ? t("1 buyer is waiting for a restock")
                                : t(":count buyers are waiting for a restock", {
                                      count: waitingCount,
                                  })}
                        </span>
                        <span className="text-footnote text-pretty text-fg-3">
                            {t(
                                "Who asked for sold-out sizes, and how to reach them when they are back.",
                            )}
                        </span>
                    </span>
                    <ChevronRight
                        className="nudge size-4 shrink-0 text-fg-3"
                        aria-hidden="true"
                    />
                </Link>
            )}

            {canManageCategories && !hasCategories && (
                <div className="mb-6 flex flex-col gap-3 rounded-xl bg-surface p-4 shadow-card sm:flex-row sm:items-center sm:justify-between sm:p-5">
                    <span className="flex min-w-0 items-start gap-3">
                        <span className="flex size-10 shrink-0 items-center justify-center rounded-lg icon-tile">
                            <Tags className="size-5" />
                        </span>
                        <span className="flex min-w-0 flex-col gap-0.5">
                            <span className="text-callout font-semibold text-fg">
                                {t("Sort products into categories")}
                            </span>
                            <span className="text-footnote text-pretty text-fg-3">
                                {t(
                                    "Your website groups products by category, so buyers find things faster.",
                                )}
                            </span>
                        </span>
                    </span>
                    <LinkButton
                        href={route("products.categories.index")}
                        size="sm"
                        variant="secondary"
                        icon={<Plus className="size-4" strokeWidth={2.5} />}
                    >
                        {t("Make categories")}
                    </LinkButton>
                </div>
            )}

            {canTranslate && missingEnglish > 0 && !sortingOut && (
                <div className="mb-6 flex flex-col gap-3 rounded-xl bg-surface p-4 shadow-card sm:flex-row sm:items-center sm:justify-between sm:p-5">
                    <span className="flex min-w-0 items-start gap-3">
                        <span className="flex size-10 shrink-0 items-center justify-center rounded-lg icon-tile">
                            <Languages className="size-5" />
                        </span>
                        <span className="flex min-w-0 flex-col gap-0.5">
                            <span className="text-callout font-semibold text-fg">
                                {missingEnglish === 1
                                    ? t("1 product has no English name")
                                    : t(":count products have no English name", {
                                          count: missingEnglish,
                                      })}
                            </span>
                            <span className="text-footnote text-pretty text-fg-3">
                                {t(
                                    "AI translates them and your categories for the English version of your website and for chats in English. You can change any of them later.",
                                )}
                            </span>
                        </span>
                    </span>
                    <Button
                        size="sm"
                        variant="secondary"
                        icon={<Languages className="size-4" />}
                        loading={translating}
                        onClick={() =>
                            router.post(
                                route("products.translate-missing"),
                                {},
                                {
                                    preserveScroll: true,
                                    onStart: () => setTranslating(true),
                                    onFinish: () => setTranslating(false),
                                },
                            )
                        }
                    >
                        {t("Translate all")}
                    </Button>
                </div>
            )}

            {sortingOut && uncategorized > 0 && <UncategorizedIntro count={uncategorized} canAutoSort={canAutoSort} />}

            <SearchField
                value={filters.q}
                onSearch={(q) => visit({ q })}
                placeholder={t("Search by name or SKU")}
                className="mb-4 lg:max-w-md"
            />

            {products.data.length === 0 && filters.category === "none" && filters.q === "" ? (
                <EmptyState
                    icon={<CircleCheck />}
                    title={t("Every product has a category")}
                    action={
                        <Button variant="secondary" onClick={() => visit({ category: null })}>
                            {t("Show all products")}
                        </Button>
                    }
                />
            ) : products.data.length === 0 ? (
                <EmptyState
                    icon={<SearchX />}
                    title={t("Nothing found")}
                    description={
                        filters.q
                            ? t("No products match “:q”.", { q: filters.q })
                            : t("No products here right now.")
                    }
                />
            ) : (
                <div className="overflow-hidden rounded-xl bg-surface shadow-card">
                    <div
                        aria-hidden="true"
                        className={cn("table-head hidden px-5 py-3", sortingOut ? "md:hidden" : COLUMNS)}
                    >
                        <span className="pl-15">{t("Product")}</span>
                        <span>
                            {t(":options and stock", { options: catalog.both })}
                        </span>
                        <span className="text-right">{t("Price")}</span>
                        <span className="text-right">{t("In stock")}</span>
                        <span />
                    </div>
                    <InfiniteScroll
                        data="products"
                        buffer={400}
                        itemsElement="#product-rows"
                        loading={() => (
                            <div className="flex justify-center border-t border-separator py-4 text-fg-3">
                                <Spinner />
                            </div>
                        )}
                    >
                        <ul
                            id="product-rows"
                            className="[&>*+*]:border-t [&>*+*]:border-separator"
                        >
                            {products.data.map((product) => sortingOut ? (
                                <UncategorizedRow
                                    key={product.id}
                                    product={product}
                                    names={categoryNames}
                                    search={filters.q}
                                    selected={selected.includes(product.id)}
                                    onSelect={(on) => setSelected((current) => [...current.filter((id) => id !== product.id), ...(on ? [product.id] : [])])}
                                />
                            ) : (
                                <ProductRow
                                    key={product.id}
                                    product={product}
                                    showsCost={showsCost}
                                    lowThreshold={lowThreshold}
                                />
                            ))}
                        </ul>
                    </InfiniteScroll>
                </div>
            )}

            {sortingOut && selected.length > 0 && <AssignBar ids={selected} names={categoryNames} search={filters.q} onDone={() => setSelected([])} />}

            {products.data.length > 0 && (
                <p className="mt-3 px-1 text-footnote text-fg-3 tabular-nums">
                    {t("Showing :shown of :total", {
                        shown: products.data.length,
                        total,
                    })}
                </p>
            )}
        </Page>
    );
}

function StockTile({
    icon: Icon,
    tone,
    label,
    count,
    selected,
    alert = false,
    onClick,
}: {
    icon: LucideIcon;
    tone: GlossTone;
    label: string;
    count: number;
    selected: boolean;
    alert?: boolean;
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-pressed={selected}
            style={{ "--tone": GLOSS[tone] } as CSSProperties}
            className={cn(
                "lift flex min-w-0 flex-col gap-2 rounded-xl bg-surface p-3 text-left shadow-card ring-inset sm:flex-row sm:items-center sm:gap-3 sm:p-4",
                selected && "ring-2 ring-fg",
            )}
        >
            <span className="flex size-9 shrink-0 items-center justify-center rounded-lg icon-tile">
                <Icon
                    className="size-4.5"
                    strokeWidth={2.2}
                    aria-hidden="true"
                />
            </span>
            <span className="flex min-w-0 flex-col">
                <span
                    className={cn(
                        "text-title leading-tight tabular-nums",
                        alert ? "text-(--tone)" : "text-fg",
                    )}
                >
                    {count}
                </span>
                {/* Phones: a third of the width, so the label may take two lines rather than being cut. */}
                <span className="text-caption leading-snug font-semibold text-pretty text-fg-2 max-[359px]:text-[0.6875rem] sm:text-footnote">
                    {label}
                </span>
            </span>
        </button>
    );
}

function ProductRow({
    product,
    showsCost,
    lowThreshold,
}: {
    product: ProductListItem;
    showsCost: boolean;
    lowThreshold: number;
}) {
    const t = useT();
    const locale = useLocale();
    const margin =
        product.costPrice !== null && product.sellPrice > 0
            ? Math.round(
                  ((product.sellPrice - product.costPrice) /
                      product.sellPrice) *
                      100,
              )
            : null;
    // Products without sizes or colors have one blank variant: no chips, just the total.
    const chips = product.variants.filter((variant) => variant.label !== "");
    // Eight chips keep the row short, but a sold-out or running-low one is never hidden behind "+N".
    let healthySlots =
        8 - chips.filter((variant) => variant.stock <= lowThreshold).length;
    const shownChips = chips.filter(
        (variant) => variant.stock <= lowThreshold || healthySlots-- > 0,
    );

    return (
        <li className="enter-fade">
            <Link
                prefetch
                href={route("products.edit", product.id)}
                className={cn(
                    "flex flex-col gap-2.5 px-4 py-3.5 transition-colors duration-100 hover:bg-surface-2/60 active:bg-surface-2 md:items-center md:px-5",
                    COLUMNS,
                    !product.isActive && "opacity-60",
                )}
            >
                <span className="flex min-w-0 items-center gap-3">
                    <ProductThumb url={product.imageUrl} name={product.name} />
                    <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                        <span className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                            <span className="text-callout font-semibold text-pretty text-fg">
                                {product.name}
                            </span>
                            {product.nameTranslated && product.nameEn && (
                                <span
                                    className="inline-flex shrink-0 text-fg-3"
                                    title={t("Translated from “:original”", { original: product.nameEn })}
                                >
                                    <Languages className="size-3.5" aria-hidden="true" />
                                    <span className="sr-only">
                                        {t("Translated from “:original”", { original: product.nameEn })}
                                    </span>
                                </span>
                            )}
                            {!product.isActive && <Badge>{t("Hidden")}</Badge>}
                        </span>
                        <span className="truncate text-footnote text-fg-3">
                            {/* A missing SKU is the norm for small shops: saying so on every row was noise. */}
                            {[product.category || t("Without a category"), product.sku]
                                .filter(Boolean)
                                .join(" · ")}
                        </span>
                    </span>
                    {/* Phones: price and total on the right of the name. */}
                    <span className="flex shrink-0 flex-col items-end gap-1 md:hidden">
                        <span className="text-callout font-semibold text-fg tabular-nums">
                            {formatMoney(product.sellPrice, locale)}
                        </span>
                        <StockBadge
                            stock={product.stock}
                            low={product.lowStock}
                        />
                    </span>
                </span>

                <span className="flex min-w-0 flex-wrap gap-1.5">
                    {chips.length === 0 ? (
                        <span className="hidden text-footnote text-fg-3 md:inline">
                            {t("No options")}
                        </span>
                    ) : (
                        shownChips.map((variant) => (
                                <VariantChip
                                    key={variant.id}
                                    label={variant.label}
                                    stock={variant.stock}
                                    lowThreshold={lowThreshold}
                                />
                            ))
                    )}
                    {chips.length > shownChips.length && (
                        <span className="self-center text-caption text-fg-3">
                            +{chips.length - shownChips.length}
                        </span>
                    )}
                </span>

                <span className="hidden flex-col items-end md:flex">
                    <span className="text-callout font-semibold text-fg tabular-nums">
                        {formatMoney(product.sellPrice, locale)}
                    </span>
                    {showsCost && margin !== null && (
                        <span className="text-caption text-fg-3 tabular-nums">
                            {t(":percent% margin", { percent: margin })}
                        </span>
                    )}
                </span>

                <span className="hidden justify-end md:flex">
                    <StockBadge stock={product.stock} low={product.lowStock} />
                </span>

                <ChevronRight
                    className="hidden size-5 text-fg-3 md:block"
                    aria-hidden="true"
                />
            </Link>
        </li>
    );
}

/** "M 3": a size and what is left of it; amber when running low, struck through and red when gone. */
function VariantChip({
    label,
    stock,
    lowThreshold,
}: {
    label: string;
    stock: number;
    lowThreshold: number;
}) {
    const t = useT();
    const tone =
        stock <= 0
            ? "bg-danger-soft text-danger"
            : stock <= lowThreshold
              ? "bg-warning-soft text-warning"
              : "bg-surface-2 text-fg-2";

    return (
        <span
            className={cn(
                "inline-flex h-6 max-w-full items-center gap-1 rounded-lg px-2 text-caption font-semibold",
                tone,
            )}
            title={t(":label: :count in stock", { label, count: stock })}
        >
            <span
                className={cn(
                    "max-w-48 truncate",
                    stock <= 0 && "line-through decoration-1",
                )}
            >
                {label}
            </span>
            <span className="tabular-nums opacity-80">{stock}</span>
        </span>
    );
}

export function StockBadge({ stock, low }: { stock: number; low: boolean }) {
    const t = useT();

    if (stock <= 0) {
        return <Badge tone="danger">{t("Out of stock")}</Badge>;
    }

    return (
        <Badge tone={low ? "warning" : "neutral"}>
            {t(":count in stock", { count: stock })}
        </Badge>
    );
}

export function ProductThumb({
    url,
    name,
    className,
}: {
    url: string | null;
    name: string;
    className?: string;
}) {
    return (
        <span
            className={cn(
                "flex size-12 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-surface-2 text-fg-3",
                className,
            )}
        >
            {url ? (
                <img
                    src={url}
                    alt=""
                    loading="lazy"
                    decoding="async"
                    className="size-full object-cover"
                />
            ) : (
                <span className="text-headline text-fg-3" aria-hidden="true">
                    {name.slice(0, 1)}
                </span>
            )}
        </span>
    );
}
