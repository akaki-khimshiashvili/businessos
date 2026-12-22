import { confirmDialog } from "@/Components/ui/Dialogs";
import { router, useForm } from "@inertiajs/react";
import {
    ArrowDown,
    ArrowUp,
    Check,
    ChevronRight,
    ImagePlus,
    Plus,
    Search,
    Sparkles,
    Tags,
    Trash2,
} from "lucide-react";
import { useEffect, useMemo, useState, type FormEvent } from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SectionTabs } from "@/Components/SectionTabs";
import { Button, LinkButton } from "@/Components/ui/Button";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { Sheet } from "@/Components/ui/Sheet";
import { EnglishNameField } from "@/Components/products/EnglishNameField";
import { TextField } from "@/Components/ui/TextField";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { ProductThumb } from "./Index";

interface Category {
    name: string;
    count: number;
    /** Its name on the English version of the website (null: none yet). */
    nameEn: string | null;
    /** Its photo on the website: from its products, one chosen product, or an uploaded one. */
    photo: { source: PhotoSource; productId: number | null; url: string | null };
}

type PhotoSource = "auto" | "product" | "upload";

interface ProductOption {
    id: number;
    name: string;
    category: string | null;
    imageUrl: string | null;
    isActive: boolean;
}

interface Props {
    /** In the order the website shows them. */
    categories: Category[];
    products: ProductOption[];
    /** Whether automatic sorting has words to go by (not for a shop of "other" things). */
    canAutoSort: boolean;
    /** Usual categories for this kind of shop, offered as names in one tap. */
    suggestions: string[];
    /** Whether AI can translate names into English. */
    canTranslate: boolean;
}

/** Which category the sheet edits: a new one, or an existing one by name. */
type Editing = { mode: "new" } | { mode: "edit"; name: string } | null;

/**
 * The shelves the shop's website groups products on. Nothing is sorted until the owner asks: "Sort automatically"
 * guesses categories from product names; the owner can also make, rename, reorder and remove categories by hand.
 */
export default function ProductCategories({
    categories,
    products,
    canAutoSort,
    suggestions,
    canTranslate,
}: Props) {
    const t = useT();
    const [editing, setEditing] = useState<Editing>(null);
    const [sorting, setSorting] = useState(false);
    const uncategorized = products.filter(
        (product) => product.category === null,
    ).length;

    const autoSort = () =>
        router.post(
            route("products.categories.sort"),
            {},
            {
                preserveScroll: true,
                onStart: () => setSorting(true),
                onFinish: () => setSorting(false),
            },
        );

    const move = (index: number, by: -1 | 1) => {
        const names = categories.map((category) => category.name);
        const [moved] = names.splice(index, 1);
        names.splice(index + by, 0, moved);
        router.put(
            route("products.categories.order"),
            { names },
            { preserveScroll: true, preserveState: true },
        );
    };

    return (
        <Page narrow>
            <PageHeader
                title={t("Products")}
                subtitle={t("The shelves your website groups products on")}
                actions={
                    categories.length > 0 && (
                        <Button
                            size="sm"
                            onClick={() => setEditing({ mode: "new" })}
                            icon={<Plus className="size-4" strokeWidth={2.5} />}
                        >
                            {t("New category")}
                        </Button>
                    )
                }
            />
            <SectionTabs section="products" />

            <div className="max-w-3xl">
                {categories.length === 0 ? (
                    <section className="flex flex-col items-center gap-4 rounded-xl bg-surface px-6 py-12 text-center shadow-card sm:px-10">
                        <span className="flex size-14 items-center justify-center rounded-xl icon-tile">
                            <Tags className="size-7" />
                        </span>
                        <h2 className="text-title text-fg">
                            {t("No categories yet")}
                        </h2>
                        <p className="max-w-md text-callout text-pretty text-fg-2">
                            {t(
                                "Categories put your products on shelves on your website (Dresses, Bags…), so buyers find things faster.",
                            )}
                        </p>
                        <div className="mt-2 flex flex-col gap-3 sm:flex-row">
                            {canAutoSort && products.length > 0 && (
                                <Button
                                    onClick={autoSort}
                                    loading={sorting}
                                    icon={<Sparkles className="size-4.5" />}
                                >
                                    {t("Sort automatically")}
                                </Button>
                            )}
                            <Button
                                variant="secondary"
                                onClick={() => setEditing({ mode: "new" })}
                                icon={<Plus className="size-4.5" />}
                            >
                                {t("Make a category")}
                            </Button>
                        </div>
                        {canAutoSort && products.length > 0 && (
                            <p className="max-w-sm text-footnote text-pretty text-fg-3">
                                {t(
                                    "Sorting reads product names. You can change everything afterwards.",
                                )}
                            </p>
                        )}
                    </section>
                ) : (
                    <div className="flex flex-col gap-6">
                        {uncategorized > 0 && (
                            <section className="flex flex-col gap-3 rounded-xl bg-surface p-5 shadow-card sm:flex-row sm:items-center sm:justify-between">
                                <div className="flex min-w-0 flex-col gap-0.5">
                                    <p className="text-callout font-semibold text-fg">
                                        {t(":count without a category", {
                                            count: uncategorized,
                                        })}
                                    </p>
                                    <p className="text-footnote text-pretty text-fg-3">
                                        {t(
                                            'On the website they show under "All" only.',
                                        )}
                                    </p>
                                </div>
                                <div className="flex shrink-0 flex-wrap gap-2">
                                <LinkButton href={route("products.index", { category: "none" })} size="sm">
                                    {t("Show them")}
                                </LinkButton>
                                {canAutoSort && (
                                    <Button
                                        variant="secondary"
                                        size="sm"
                                        onClick={autoSort}
                                        loading={sorting}
                                        icon={<Sparkles className="size-4" />}
                                    >
                                        {t("Sort automatically")}
                                    </Button>
                                )}
                                </div>
                            </section>
                        )}

                        <section className="overflow-hidden rounded-xl bg-surface shadow-card">
                            <ul className="[&>*+*]:border-t [&>*+*]:border-separator">
                                {categories.map((category, index) => (
                                    <li
                                        key={category.name}
                                        className="flex items-center gap-1 py-1.5 pr-2 pl-2 sm:pl-3"
                                    >
                                        <div className="flex shrink-0 flex-col">
                                            <button
                                                type="button"
                                                onClick={() => move(index, -1)}
                                                disabled={index === 0}
                                                className="pressable flex size-8 items-center justify-center rounded-lg text-fg-3 hover:bg-surface-2 hover:text-fg disabled:opacity-30"
                                                aria-label={t("Move :name up", {
                                                    name: category.name,
                                                })}
                                            >
                                                <ArrowUp className="size-4" />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => move(index, 1)}
                                                disabled={
                                                    index ===
                                                    categories.length - 1
                                                }
                                                className="pressable flex size-8 items-center justify-center rounded-lg text-fg-3 hover:bg-surface-2 hover:text-fg disabled:opacity-30"
                                                aria-label={t(
                                                    "Move :name down",
                                                    {
                                                        name: category.name,
                                                    },
                                                )}
                                            >
                                                <ArrowDown className="size-4" />
                                            </button>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setEditing({
                                                    mode: "edit",
                                                    name: category.name,
                                                })
                                            }
                                            className="pressable flex min-h-14 min-w-0 flex-1 items-center gap-3 rounded-xl px-3 text-left hover:bg-surface-2/60"
                                        >
                                            <ProductThumb
                                                url={coverUrl(category, products)}
                                                name={category.name}
                                                className="size-12 rounded-lg"
                                            />
                                            <span className="flex min-w-0 flex-1 flex-col">
                                                <span className="text-callout font-semibold text-pretty break-words text-fg">
                                                    {category.name}
                                                </span>
                                                <span
                                                    className="text-footnote text-pretty break-words text-fg-3"
                                                    lang="en"
                                                >
                                                    {category.nameEn ??
                                                        t("No English name yet")}
                                                </span>
                                            </span>
                                            <span className="shrink-0 text-footnote text-fg-3 tabular-nums">
                                                {t(":count products", {
                                                    count: category.count,
                                                })}
                                            </span>
                                            <ChevronRight
                                                className="size-5 shrink-0 text-fg-3"
                                                aria-hidden="true"
                                            />
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        </section>
                        <p className="px-1 text-footnote text-pretty text-fg-3">
                            {t(
                                "The website shows categories in this order. Tap one to rename it or choose its products.",
                            )}
                        </p>
                    </div>
                )}
            </div>

            <CategorySheet
                editing={editing}
                onClose={() => setEditing(null)}
                categories={categories}
                products={products}
                suggestions={suggestions}
                canTranslate={canTranslate}
            />
        </Page>
    );
}

/** The photo a category shows now (automatic: one of its visible products'). */
function coverUrl(category: Category, products: ProductOption[]): string | null {
    const chosen =
        category.photo.source === "product"
            ? products.find((product) => product.id === category.photo.productId)
                  ?.imageUrl
            : category.photo.url;

    return (
        chosen ??
        products.find(
            (product) =>
                product.category === category.name &&
                product.isActive &&
                product.imageUrl,
        )?.imageUrl ??
        null
    );
}

function CategorySheet({
    editing,
    onClose,
    categories,
    products,
    suggestions,
    canTranslate,
}: {
    editing: Editing;
    onClose: () => void;
    categories: Category[];
    products: ProductOption[];
    suggestions: string[];
    canTranslate: boolean;
}) {
    const t = useT();
    const original = editing?.mode === "edit" ? editing.name : null;

    return (
        <Sheet
            open={editing !== null}
            onOpenChange={(open) => !open && onClose()}
            title={original ? t("Edit category") : t("New category")}
        >
            {editing !== null && (
                <CategoryForm
                    key={original ?? "new"}
                    original={original}
                    onDone={onClose}
                    categories={categories}
                    products={products}
                    suggestions={suggestions}
                    canTranslate={canTranslate}
                />
            )}
        </Sheet>
    );
}

function CategoryForm({
    original,
    onDone,
    categories,
    products,
    suggestions,
    canTranslate,
}: {
    original: string | null;
    onDone: () => void;
    categories: Category[];
    products: ProductOption[];
    suggestions: string[];
    canTranslate: boolean;
}) {
    const t = useT();
    const [query, setQuery] = useState("");
    const current = categories.find((category) => category.name === original);
    const form = useForm({
        original: original ?? "",
        name: original ?? "",
        name_en: current?.nameEn ?? "",
        photo_source: (current?.photo.source ?? "auto") as PhotoSource,
        photo_product_id: current?.photo.productId ?? null,
        photo: null as File | null,
        product_ids: products
            .filter(
                (product) => original !== null && product.category === original,
            )
            .map((product) => product.id),
    });

    // Products without a category first (the ones most likely to be picked), then the rest.
    const listed = useMemo(() => {
        const words = query.trim().toLocaleLowerCase();
        const matching = words
            ? products.filter((product) =>
                  product.name.toLocaleLowerCase().includes(words),
              )
            : products;

        return [...matching].sort(
            (a, b) =>
                Number(b.category === original) -
                    Number(a.category === original) ||
                Number(a.category !== null) - Number(b.category !== null),
        );
    }, [products, query, original]);

    const unused = suggestions
        .filter(
            (name) =>
                !categories.some(
                    (category) =>
                        category.name.toLocaleLowerCase() ===
                        name.toLocaleLowerCase(),
                ),
        )
        .slice(0, 10);
    const picked = new Set(form.data.product_ids);

    const toggle = (id: number) =>
        form.setData(
            "product_ids",
            picked.has(id)
                ? form.data.product_ids.filter((item) => item !== id)
                : [...form.data.product_ids, id],
        );

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onDone };
        // A file goes as a form post (PHP reads files only from those), with the picked ids as one field.
        const uploading =
            form.data.photo_source === "upload" && form.data.photo !== null;

        form.transform(({ photo, photo_source, product_ids, ...data }) => ({
            ...data,
            product_ids: uploading ? product_ids.join(",") : product_ids,
            // An uploaded photo that was not replaced stays as it is.
            photo_source:
                photo_source === "upload" && !uploading ? "keep" : photo_source,
            ...(uploading ? { photo } : {}),
            ...(uploading && original !== null ? { _method: "put" } : {}),
        }));

        if (original === null) {
            form.post(route("products.categories.store"), options);
        } else if (uploading) {
            form.post(route("products.categories.update"), options);
        } else {
            form.put(route("products.categories.update"), options);
        }
    };

    const remove = async () => {
        if (
            original &&
            (await confirmDialog({
                message: t(
                    "Remove “:name”? Its products stay, without a category.",
                    {
                        name: original,
                    },
                ),
                confirmLabel: t("Remove"),
            }))
        ) {
            router.delete(route("products.categories.destroy"), {
                data: { name: original },
                preserveScroll: true,
                onSuccess: onDone,
            });
        }
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-5 pb-2">
            <TextField
                label={t("Name")}
                value={form.data.name}
                onChange={(event) => form.setData("name", event.target.value)}
                error={form.errors.name}
                maxLength={60}
                autoFocus={original === null}
                placeholder={t("e.g. Dresses")}
            />
            <EnglishNameField
                source={form.data.name}
                value={form.data.name_en}
                onChange={(value) => form.setData("name_en", value)}
                error={form.errors.name_en}
                canTranslate={canTranslate}
                maxLength={60}
                placeholder="e.g. Dresses"
            />

            {original === null && unused.length > 0 && (
                <div
                    className="-mt-2 flex flex-wrap gap-2"
                    role="group"
                    aria-label={t("Suggestions")}
                >
                    {unused.map((name) => (
                        <button
                            key={name}
                            type="button"
                            onClick={() => form.setData("name", name)}
                            aria-pressed={form.data.name === name}
                            className={cn(
                                "pressable h-8 rounded-full px-3 text-footnote font-semibold",
                                form.data.name === name
                                    ? "bg-primary text-primary-fg"
                                    : "bg-surface-2 text-fg-2 hover:text-fg",
                            )}
                        >
                            {name}
                        </button>
                    ))}
                </div>
            )}

            <PhotoField
                source={form.data.photo_source}
                productId={form.data.photo_product_id}
                file={form.data.photo}
                uploadedUrl={current?.photo.url ?? null}
                products={products}
                pickedIds={form.data.product_ids}
                onSource={(source) => form.setData("photo_source", source)}
                onProduct={(id) => form.setData("photo_product_id", id)}
                onFile={(file) => form.setData("photo", file)}
                error={form.errors.photo ?? form.errors.photo_product_id}
            />

            <div className="flex flex-col gap-2">
                <div className="flex items-baseline justify-between gap-3 px-1">
                    <span className="text-footnote font-semibold text-fg-2">
                        {t("Products in it")}
                    </span>
                    <span className="text-footnote text-fg-3 tabular-nums">
                        {t(":count picked", { count: picked.size })}
                    </span>
                </div>
                <label className="flex h-11 items-center gap-2 rounded-lg bg-surface-2 px-3.5 focus-within:shadow-[0_0_0_3px_var(--accent-soft)]">
                    <Search className="size-4 shrink-0 text-fg-3" />
                    <span className="sr-only">{t("Search products")}</span>
                    <input
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        placeholder={t("Search products")}
                        className="h-full min-w-0 flex-1 bg-transparent text-callout text-fg outline-none placeholder:text-fg-3"
                    />
                </label>
                <ul className="flex max-h-[42dvh] flex-col overflow-y-auto rounded-xl bg-surface-2/50 p-1">
                    {listed.map((product) => {
                        const isPicked = picked.has(product.id);
                        const elsewhere =
                            product.category !== null &&
                            product.category !== original;

                        return (
                            <li key={product.id}>
                                <button
                                    type="button"
                                    onClick={() => toggle(product.id)}
                                    aria-pressed={isPicked}
                                    className="pressable flex w-full items-center gap-3 rounded-lg px-2.5 py-2 text-left hover:bg-surface-2"
                                >
                                    <ProductThumb
                                        url={product.imageUrl}
                                        name={product.name}
                                        className="size-10 rounded-lg"
                                    />
                                    <span className="flex min-w-0 flex-1 flex-col">
                                        <span
                                            className={cn(
                                                "truncate text-callout text-fg",
                                                !product.isActive &&
                                                    "opacity-60",
                                            )}
                                        >
                                            {product.name}
                                        </span>
                                        {elsewhere && (
                                            <span className="truncate text-caption text-fg-3">
                                                {isPicked
                                                    ? t(
                                                          "Moves here from “:name”",
                                                          {
                                                              name:
                                                                  product.category ??
                                                                  "",
                                                          },
                                                      )
                                                    : product.category}
                                            </span>
                                        )}
                                    </span>
                                    <span
                                        className={cn(
                                            "flex size-6 shrink-0 items-center justify-center rounded-full transition-colors duration-150",
                                            isPicked
                                                ? "bg-primary text-primary-fg"
                                                : "shadow-[inset_0_0_0_1.5px_var(--separator)]",
                                        )}
                                        aria-hidden="true"
                                    >
                                        {isPicked && (
                                            <Check
                                                className="size-3.5"
                                                strokeWidth={3}
                                            />
                                        )}
                                    </span>
                                </button>
                            </li>
                        );
                    })}
                    {listed.length === 0 && (
                        <li className="px-3 py-6 text-center text-footnote text-fg-3">
                            {t("Nothing found")}
                        </li>
                    )}
                </ul>
            </div>

            <div className="sticky bottom-0 -mx-5 flex gap-3 bg-surface px-5 pt-2">
                {original !== null && (
                    <Button
                        type="button"
                        variant="danger-soft"
                        onClick={remove}
                        icon={<Trash2 className="size-4.5" />}
                        aria-label={t("Remove category")}
                    >
                        <span className="max-sm:sr-only">{t("Remove")}</span>
                    </Button>
                )}
                <Button
                    type="submit"
                    className="min-w-0 flex-1"
                    loading={form.processing}
                    disabled={
                        form.data.name.trim() === "" ||
                        (form.data.photo_source === "product" &&
                            form.data.photo_product_id === null) ||
                        (form.data.photo_source === "upload" &&
                            form.data.photo === null &&
                            !current?.photo.url)
                    }
                >
                    {original === null ? t("Make category") : t("Save")}
                </Button>
            </div>
        </form>
    );
}

/** Which photo the category shows on the website, with a preview of it. */
function PhotoField({
    source,
    productId,
    file,
    uploadedUrl,
    products,
    pickedIds,
    onSource,
    onProduct,
    onFile,
    error,
}: {
    source: PhotoSource;
    productId: number | null;
    file: File | null;
    /** The photo uploaded before, if the category has one. */
    uploadedUrl: string | null;
    products: ProductOption[];
    pickedIds: number[];
    onSource: (source: PhotoSource) => void;
    onProduct: (id: number) => void;
    onFile: (file: File | null) => void;
    error?: string;
}) {
    const t = useT();
    const [fileUrl, setFileUrl] = useState<string | null>(null);

    useEffect(() => {
        if (file === null) {
            setFileUrl(null);

            return;
        }

        const url = URL.createObjectURL(file);
        setFileUrl(url);

        return () => URL.revokeObjectURL(url);
    }, [file]);

    // The category's own products come first: they are the likeliest choice.
    const withPhotos = useMemo(() => {
        const picked = new Set(pickedIds);

        return products
            .filter((product) => product.imageUrl)
            .sort((a, b) => Number(picked.has(b.id)) - Number(picked.has(a.id)));
    }, [products, pickedIds]);

    const preview =
        source === "upload"
            ? (fileUrl ?? uploadedUrl)
            : source === "product"
              ? (withPhotos.find((product) => product.id === productId)
                    ?.imageUrl ?? null)
              : (withPhotos.find(
                    (product) =>
                        product.isActive && pickedIds.includes(product.id),
                )?.imageUrl ?? null);

    return (
        <div className="flex flex-col gap-2.5">
            <span className="px-1 text-footnote font-semibold text-fg-2">
                {t("Category photo")}
            </span>
            <SegmentedControl<PhotoSource>
                label={t("Category photo")}
                value={source}
                onChange={onSource}
                options={[
                    { value: "auto", label: t("Automatic") },
                    { value: "product", label: t("From a product") },
                    { value: "upload", label: t("Upload") },
                ]}
            />
            <div className="flex items-center gap-3">
                <ProductThumb
                    url={preview}
                    name={t("Category photo")}
                    className="size-20 rounded-xl"
                />
                {source === "upload" ? (
                    <label className="pressable flex h-11 cursor-pointer items-center gap-2 rounded-lg bg-surface-2 px-4 text-callout font-semibold text-fg focus-within:shadow-[0_0_0_3px_var(--accent-soft)]">
                        <ImagePlus className="size-4.5" aria-hidden="true" />
                        {file || uploadedUrl
                            ? t("Change photo")
                            : t("Choose a photo")}
                        <input
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            className="sr-only"
                            onChange={(event) =>
                                onFile(event.target.files?.[0] ?? null)
                            }
                        />
                    </label>
                ) : (
                    <p className="min-w-0 flex-1 text-footnote text-pretty text-fg-3">
                        {source === "auto"
                            ? t(
                                  "The website shows the photo of its best-selling item.",
                              )
                            : withPhotos.length > 0
                              ? t("Tap the photo to show.")
                              : t("No product has a photo yet.")}
                    </p>
                )}
            </div>
            {source === "product" && withPhotos.length > 0 && (
                <ul className="scroll-area flex snap-x gap-2 overflow-x-auto p-1">
                    {withPhotos.map((product) => (
                        <li key={product.id} className="shrink-0 snap-start">
                            <button
                                type="button"
                                onClick={() => onProduct(product.id)}
                                aria-pressed={product.id === productId}
                                aria-label={product.name}
                                title={product.name}
                                className={cn(
                                    "pressable block rounded-xl ring-2 ring-offset-2 ring-offset-surface",
                                    product.id === productId
                                        ? "ring-accent"
                                        : "ring-transparent",
                                )}
                            >
                                <ProductThumb
                                    url={product.imageUrl}
                                    name={product.name}
                                    className="size-16 rounded-xl"
                                />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {error && <p className="px-1 text-footnote text-danger">{error}</p>}
        </div>
    );
}
