import { InfiniteScroll, Link, router } from "@inertiajs/react";
import { FileSpreadsheet, Package, Plus, SearchX } from "lucide-react";
import { PageHeader } from "@/Components/PageHeader";
import { SearchField } from "@/Components/SearchField";
import { Badge } from "@/Components/ui/Badge";
import { LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { Spinner } from "@/Components/ui/Spinner";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { formatGel } from "@/lib/money";

export interface ProductListItem {
    id: number;
    name: string;
    sku: string | null;
    sellPrice: number;
    costPrice: number | null;
    stock: number;
    lowStock: boolean;
    sizes: string[];
    colorCount: number;
    imageUrl: string | null;
    isActive: boolean;
}

interface Props {
    products: { data: ProductListItem[] };
    filters: { q: string };
    canImport: boolean;
    hasAnyProducts: boolean;
}

export default function ProductsIndex({
    products,
    filters,
    canImport,
    hasAnyProducts,
}: Props) {
    const t = useT();

    const search = (q: string) => {
        router.get(route("products.index"), q ? { q } : {}, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            // `reset` alone would reload only the list and leave `filters` stale.
            only: ["products", "filters", "hasAnyProducts"],
            reset: ["products"],
        });
    };

    const actions = (
        <>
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
            <>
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
            </>
        );
    }

    return (
        <>
            <PageHeader title={t("Products")} actions={actions} />

            <SearchField
                value={filters.q}
                onSearch={search}
                placeholder={t("Search by name or SKU")}
                className="mb-5 lg:max-w-xl"
            />

            {products.data.length === 0 ? (
                <EmptyState
                    icon={<SearchX />}
                    title={t("Nothing found")}
                    description={t("No products match “:q”.", { q: filters.q })}
                />
            ) : (
                <InfiniteScroll
                    data="products"
                    buffer={400}
                    className="overflow-hidden rounded-2xl bg-surface shadow-card lg:overflow-visible lg:rounded-none lg:bg-transparent lg:shadow-none"
                    itemsElement="#product-rows"
                    loading={() => (
                        <div className="flex justify-center border-t border-separator py-4 text-fg-3">
                            <Spinner />
                        </div>
                    )}
                >
                    <ul
                        id="product-rows"
                        className="[&>*+*]:border-t [&>*+*]:border-separator lg:grid lg:grid-cols-2 lg:gap-3 lg:[&>*+*]:border-t-0 2xl:grid-cols-3"
                    >
                        {products.data.map((product) => (
                            <ProductRow key={product.id} product={product} />
                        ))}
                    </ul>
                </InfiniteScroll>
            )}
        </>
    );
}

function ProductRow({ product }: { product: ProductListItem }) {
    const t = useT();
    const locale = useLocale();

    const detail = [
        product.sizes.length > 0 ? product.sizes.join(" · ") : null,
        product.colorCount > 1
            ? t(":count colors", { count: product.colorCount })
            : null,
        product.sku,
    ]
        .filter(Boolean)
        .join("  ·  ");

    return (
        <li className="lg:overflow-hidden lg:rounded-2xl lg:bg-surface lg:shadow-card">
            <Link
                href={route("products.edit", product.id)}
                className={cn(
                    "flex min-h-[4.5rem] items-center gap-3 px-4 py-3 lg:min-h-24 lg:px-5 transition-colors duration-100 hover:bg-surface-2/60 active:bg-surface-2",
                    !product.isActive && "opacity-60",
                )}
            >
                <ProductThumb url={product.imageUrl} name={product.name} />
                <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <span className="flex items-center gap-2">
                        <span className="truncate text-callout font-medium text-fg">
                            {product.name}
                        </span>
                        {!product.isActive && <Badge>{t("Hidden")}</Badge>}
                    </span>
                    {detail && (
                        <span className="truncate text-footnote text-fg-3">
                            {detail}
                        </span>
                    )}
                </span>
                <span className="flex shrink-0 flex-col items-end gap-1">
                    <span className="text-callout font-semibold text-fg tabular-nums">
                        {formatGel(product.sellPrice, locale)}
                    </span>
                    <StockBadge stock={product.stock} low={product.lowStock} />
                </span>
            </Link>
        </li>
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
                "flex size-12 shrink-0 items-center justify-center overflow-hidden rounded-xl bg-surface-2 text-fg-3",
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
