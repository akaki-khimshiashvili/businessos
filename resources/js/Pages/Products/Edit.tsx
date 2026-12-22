import { confirmDialog } from "@/Components/ui/Dialogs";
import { Link, router, useForm } from "@inertiajs/react";
import { ImagePlus, Plus, Trash2, X } from "lucide-react";
import {
    useEffect,
    useMemo,
    useRef,
    useState,
    type FormEvent,
    type ReactNode,
} from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { EnglishNameField } from "@/Components/products/EnglishNameField";
import { OptionDot, OptionField, OptionSheet } from "@/Components/products/OptionPicker";
import { PostThisProduct, WaitingBuyers, type WaitingBuyer } from "@/Components/products/ProductExtras";
import { Button } from "@/Components/ui/Button";
import { MenuSelect } from "@/Components/ui/MenuSelect";
import { Stepper } from "@/Components/ui/Stepper";
import { TextArea } from "@/Components/ui/TextArea";
import { TextField } from "@/Components/ui/TextField";
import { Toggle } from "@/Components/ui/Toggle";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { formatMoney, parseMoney } from "@/lib/money";
import { useCatalog } from "@/lib/catalog";
import { sameOption, showsColors, useOptionLists } from "@/lib/optionLists";
import { swatchFill } from "@/storefront/colors";
import { useMoneyAdornment } from "@/lib/shop";

interface EditableProduct {
    id: number;
    name: string;
    nameEn: string | null;
    /** AI named it in Georgian from nameEn, and the owner has not renamed it since. */
    nameTranslated?: boolean;
    description: string | null;
    /** Only the assistant reads it. */
    aiNotes: string | null;
    category: string | null;
    sku: string | null;
    /** What one piece weighs in kg ("0.3"), for courier deliveries. */
    weightKg: string | null;
    sellPrice: string;
    costPrice: string | null;
    isActive: boolean;
    imageUrl: string | null;
    /** The same photo, saved as a file (post kit). */
    imageDownloadUrl: string | null;
    /** More photos after the main one. */
    photos: { id: number; url: string }[];
    variants: { id: number; size: string; color: string; stockQty: number }[];
}

interface Props {
    product: EditableProduct | null;
    showCost: boolean;
    /** One-tap categories: the shop's own first, then suggestions for its kind of shop. */
    categories?: string[];
    canDelete?: boolean;
    /** Whether AI can translate names into English. */
    canTranslate?: boolean;
    /** Buyers who asked for a sold-out size of it (existing products only). */
    waiting?: WaitingBuyer[];
    /** The shop's other products, to warn when the typed name is already taken. */
    otherNames?: { id: number; name: string; nameEn: string | null }[];
}

interface VariantRow {
    key: string;
    id: number | null;
    size: string;
    color: string;
    stock_qty: number;
}

type FormData = {
    name: string;
    name_en: string;
    description: string;
    ai_notes: string;
    category: string;
    sku: string;
    weight_kg: string;
    sell_price: string;
    cost_price: string;
    is_active: boolean;
    image: File | null;
    remove_image: boolean;
    photos: File[];
    remove_photos: number[];
    variants: VariantRow[];
};



/** One-tap parcel weights, in kg. */
const WEIGHT_CHIPS = ["0.1", "0.25", "0.5", "1", "2", "5"];

let keySeed = 0;
const newKey = () => `new-${++keySeed}`;

export default function ProductEdit({
    product,
    showCost,
    categories = [],
    canDelete = false,
    canTranslate = false,
    waiting = [],
    otherNames = [],
}: Props) {
    const t = useT();
    const locale = useLocale();
    const isNew = product === null;
    const moneyField = useMoneyAdornment();
    // What the two options are called in this shop ("Size"/"Color", "Volume"/"Shade"…) and its one-tap values.
    const catalog = useCatalog();
    const [firstList, secondList] = useOptionLists();
    const [choosing, setChoosing] = useState<"first" | "second" | null>(null);

    const form = useForm<FormData>({
        name: product?.name ?? "",
        name_en: product?.nameEn ?? "",
        description: product?.description ?? "",
        ai_notes: product?.aiNotes ?? "",
        category: product?.category ?? "",
        sku: product?.sku ?? "",
        weight_kg: product?.weightKg ?? "",
        sell_price: product?.sellPrice ?? "",
        cost_price: product?.costPrice ?? "",
        is_active: product?.isActive ?? true,
        image: null,
        remove_image: false,
        photos: [],
        remove_photos: [],
        variants: product?.variants.length
            ? product.variants.map((variant) => ({
                  key: `v-${variant.id}`,
                  id: variant.id,
                  size: variant.size,
                  color: variant.color,
                  stock_qty: variant.stockQty,
              }))
            : [{ key: newKey(), id: null, size: "", color: "", stock_qty: 0 }],
    });

    const errors = form.errors as Record<string, string | undefined>;

    // Another product already called what is typed (its Georgian or English name): a hint, saving still works.
    const typedName = form.data.name.trim().toLocaleLowerCase();
    const duplicate = useMemo(
        () =>
            typedName === ""
                ? undefined
                : otherNames.find(
                      (other) =>
                          other.name.trim().toLocaleLowerCase() === typedName ||
                          (other.nameEn ?? "").trim().toLocaleLowerCase() === typedName,
                  ),
        [otherNames, typedName],
    );

    const submit = (event: FormEvent) => {
        event.preventDefault();

        form.transform((data) => ({
            ...data,
            ...(isNew ? {} : { _method: "put" }),
            ...(showCost ? {} : { cost_price: undefined }),
            is_active: data.is_active ? 1 : 0,
            remove_image: data.remove_image ? 1 : 0,
            variants: data.variants.map(({ id, size, color, stock_qty }) => ({
                id: id ?? "",
                size,
                color,
                stock_qty,
            })),
        }));

        form.post(
            isNew
                ? route("products.store")
                : route("products.update", product.id),
            { forceFormData: true, preserveScroll: true },
        );
    };

    const setVariant = (index: number, patch: Partial<VariantRow>) => {
        form.setData(
            "variants",
            form.data.variants.map((variant, i) =>
                i === index ? { ...variant, ...patch } : variant,
            ),
        );
    };

    const removeVariant = (index: number) => {
        form.setData(
            "variants",
            form.data.variants.filter((_, i) => i !== index),
        );
    };

    // The color being filled in: tapping sizes adds them in the color of the last row.
    const currentColor = form.data.variants[form.data.variants.length - 1]?.color ?? "";

    const addVariant = (size = "") => {
        const rows = form.data.variants;
        const last = rows[rows.length - 1];

        // A new row still waiting for its size takes this one instead of staying empty above it.
        if (size !== "" && last && last.size === "" && last.id === null) {
            setVariant(rows.length - 1, { size });

            return;
        }

        form.setData("variants", [...rows, { key: newKey(), id: null, size, color: currentColor, stock_qty: 0 }]);
    };

    // Another color: its first row waits for a size (or stays without one), and the sizes tapped next go to this color.
    const startColor = (color: string) => {
        const rows = form.data.variants;
        const last = rows[rows.length - 1];

        if (last && last.id === null && (last.color === "" || (last.size === "" && usedSizes.length > 0 && last.stock_qty === 0))) {
            setVariant(rows.length - 1, { color });
        } else {
            form.setData("variants", [...rows, { key: newKey(), id: null, size: "", color, stock_qty: 0 }]);
        }
    };

    const usedSizes = form.data.variants
        .filter((variant) => variant.size !== "" && sameOption(secondList, variant.color, currentColor))
        .map((variant) => variant.size);
    const isUsed = (size: string) => usedSizes.some((used) => sameOption(firstList, used, size));
    const totalStock = form.data.variants.reduce(
        (sum, variant) => sum + variant.stock_qty,
        0,
    );

    const margin = useMemo(() => {
        const sell = parseMoney(form.data.sell_price);
        const cost = parseMoney(form.data.cost_price);

        if (!showCost || sell === null || cost === null || sell === 0) {
            return null;
        }

        return {
            profit: sell - cost,
            percent: Math.round(((sell - cost) / sell) * 100),
        };
    }, [form.data.sell_price, form.data.cost_price, showCost]);

    const destroy = async () => {
        if (
            product &&
            (await confirmDialog({
                message: t("Delete :name? This cannot be undone.", {
                    name: product.name,
                }),
                confirmLabel: t("Delete"),
            }))
        ) {
            router.delete(route("products.destroy", product.id));
        }
    };

    const variantsEditor = (
        <>
            {/* A shop that sells several kinds of goods gets one named row per kind (clothes sizes, shoe sizes). */}
            <div className="flex flex-col gap-3 empty:hidden" role="group" aria-label={t("Add :option", { option: catalog.first })}>
                {catalog.quickGroups.map((group) => (
                    <div key={group.label} className="flex flex-col gap-1.5">
                        {catalog.quickGroups.length > 1 && <span className="px-1 text-caption font-medium text-fg-3">{group.label}</span>}
                        <div className="flex flex-wrap gap-2">
                            {group.values.map((size) => (
                                <button
                                    key={size}
                                    type="button"
                                    disabled={isUsed(size)}
                                    onClick={() => addVariant(size)}
                                    className="pressable h-9 min-w-11 rounded-full bg-surface-2 px-3.5 text-footnote font-semibold text-fg-2 hover:text-fg disabled:bg-accent-soft disabled:text-accent disabled:opacity-100"
                                >
                                    {size}
                                </button>
                            ))}
                        </div>
                    </div>
                ))}
            </div>

            <div className="flex flex-wrap items-center gap-2">
                <Button variant="secondary" size="sm" onClick={() => setChoosing("first")} icon={<Plus className="size-4" />}>
                    {catalog.quickGroups.length > 0 ? t("More: :option", { option: catalog.first }) : catalog.first}
                </Button>
                <Button variant="secondary" size="sm" onClick={() => setChoosing("second")} icon={<Plus className="size-4" />}>
                    {catalog.second}
                </Button>
            </div>
            {currentColor !== "" && (
                <p className="flex flex-wrap items-center gap-x-1.5 gap-y-1 px-1 text-footnote text-fg-2">
                    {t("New rows are added with:")}
                    {showsColors(secondList) && <OptionDot fill={swatchFill(currentColor)} className="size-4" />}
                    <span className="font-semibold text-fg">{currentColor}</span>
                </p>
            )}
            <OptionSheet open={choosing === "first"} onOpenChange={(open) => setChoosing(open ? "first" : null)} label={catalog.first} list={firstList} selected={usedSizes} onPick={addVariant} multiple locked maxLength={32} />
            <OptionSheet open={choosing === "second"} onOpenChange={(open) => setChoosing(open ? "second" : null)} label={catalog.second} list={secondList} selected={[]} onPick={startColor} maxLength={48} />

            <ul className="flex flex-col gap-3">
                {form.data.variants.map((variant, index) => (
                    <li
                        key={variant.key}
                        className="enter-fade grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)] items-start gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto_auto]"
                    >
                        <OptionField
                            label={catalog.first}
                            list={firstList}
                            value={variant.size}
                            onChange={(size) => setVariant(index, { size })}
                            error={errors[`variants.${index}.size`]}
                            maxLength={32}
                        />
                        <OptionField
                            label={catalog.second}
                            list={secondList}
                            value={variant.color}
                            onChange={(color) => setVariant(index, { color })}
                            error={errors[`variants.${index}.color`]}
                            maxLength={48}
                        />
                        {/* Phones: stock and the remove button share the second line, so the values above have room for whole words. */}
                        <div className="col-span-2 flex items-center gap-2 sm:contents">
                            <span className="flex-1 px-1 text-footnote font-medium text-fg-2 sm:sr-only">{t("Stock")}</span>
                            <div className="sm:mt-[1.6rem]">
                                <Stepper
                                    label={t("Stock")}
                                    value={variant.stock_qty}
                                    onChange={(value) => setVariant(index, { stock_qty: value })}
                                    invalid={Boolean(errors[`variants.${index}.stock_qty`])}
                                />
                            </div>
                            <button
                                type="button"
                                onClick={() => removeVariant(index)}
                                disabled={form.data.variants.length === 1}
                                className="pressable flex size-11 shrink-0 items-center justify-center rounded-full text-fg-3 hover:bg-danger-soft hover:text-danger disabled:hidden sm:mt-[1.6rem] sm:disabled:invisible sm:disabled:flex"
                                aria-label={t("Remove this variant")}
                            >
                                <X className="size-4.5" />
                            </button>
                        </div>
                    </li>
                ))}
            </ul>
            {errors.variants && (
                <p className="text-footnote text-danger">{errors.variants}</p>
            )}

            <Button
                variant="ghost"
                size="sm"
                onClick={() => addVariant()}
                icon={<Plus className="size-4" />}
                className="self-start"
            >
                {t("Add variant")}
            </Button>
        </>
    );

    return (
        <Page>
            <PageHeader
                title={isNew ? t("New product") : t("Edit product")}
                back={{ href: route("products.index"), label: t("Products") }}
            />

            {/* Desktop: details and variants on the left, price and saving in a sticky side column.
                The columns are display:contents on phones, so order-* keeps the original single-column flow. */}
            <form
                onSubmit={submit}
                className="flex flex-col gap-6 lg:grid lg:grid-cols-[minmax(0,1fr)_22rem] lg:items-start lg:gap-8 xl:grid-cols-[minmax(0,1fr)_26rem]"
                noValidate
            >
                <div className="contents lg:flex lg:flex-col lg:gap-6">
                    <Card className="order-1">
                        <div className="flex items-start gap-4">
                            <PhotoPicker
                                currentUrl={
                                    form.data.remove_image
                                        ? null
                                        : (product?.imageUrl ?? null)
                                }
                                file={form.data.image}
                                onPick={(file) =>
                                    form.setData((data) => ({
                                        ...data,
                                        image: file,
                                        remove_image: false,
                                    }))
                                }
                                onRemove={() =>
                                    form.setData((data) => ({
                                        ...data,
                                        image: null,
                                        remove_image: true,
                                    }))
                                }
                                error={errors.image}
                            />
                            <div className="flex min-w-0 flex-1 flex-col gap-4">
                                <TextField
                                    label={t("Product name")}
                                    value={form.data.name}
                                    onChange={(e) =>
                                        form.setData("name", e.target.value)
                                    }
                                    error={errors.name}
                                    placeholder={t("e.g. Summer dress")}
                                    autoFocus={isNew}
                                />
                                {product?.nameTranslated && form.data.name === product.name && product.nameEn && (
                                    <p className="-mt-2 text-footnote text-pretty text-fg-3">
                                        {t("We named it in Georgian from “:original”. Change it if it doesn't fit.", {
                                            original: product.nameEn,
                                        })}
                                    </p>
                                )}
                                {duplicate && (
                                    <p className="-mt-2 text-footnote text-pretty text-warning">
                                        {t("You already have “:name”.", { name: duplicate.name })}{" "}
                                        <Link
                                            href={route("products.edit", duplicate.id)}
                                            className="font-medium underline underline-offset-2"
                                        >
                                            {t("Open it")}
                                        </Link>
                                    </p>
                                )}
                                <EnglishNameField
                                    source={form.data.name}
                                    value={form.data.name_en}
                                    onChange={(value) =>
                                        form.setData("name_en", value)
                                    }
                                    error={errors.name_en}
                                    canTranslate={canTranslate}
                                    maxLength={160}
                                    placeholder="e.g. Summer dress"
                                />
                            </div>
                        </div>
                        <MorePhotos
                            existing={(product?.photos ?? []).filter((photo) => !form.data.remove_photos.includes(photo.id))}
                            files={form.data.photos}
                            onAdd={(files) => form.setData("photos", [...form.data.photos, ...files])}
                            onRemoveFile={(index) => form.setData("photos", form.data.photos.filter((_, i) => i !== index))}
                            onRemoveExisting={(id) => form.setData("remove_photos", [...form.data.remove_photos, id])}
                            error={errors.photos ?? Object.entries(errors).find(([key]) => key.startsWith("photos."))?.[1]}
                        />
                        <TextArea
                            label={t("Description (optional)")}
                            value={form.data.description}
                            onChange={(e) => form.setData("description", e.target.value)}
                            error={errors.description}
                            rows={4}
                            maxLength={3000}
                            placeholder={t("e.g. 100% cotton, true to size, machine wash at 30°")}
                            hint={t("Shown on your website. The assistant also uses it to answer buyers' questions.")}
                        />
                        <TextArea
                            label={t("Information for the assistant (optional)")}
                            value={form.data.ai_notes}
                            onChange={(e) => form.setData("ai_notes", e.target.value)}
                            error={errors.ai_notes}
                            rows={3}
                            maxLength={1000}
                            placeholder={t("e.g. Original, comes with an authenticity card, 1 year warranty")}
                            hint={t("Your auto-responder will know this about the product and help the buyer better. Not shown on your website.")}
                        />
                        <CategoryField
                            value={form.data.category}
                            onChange={(value) => form.setData("category", value)}
                            suggestions={categories}
                            error={errors.category}
                        />
                        <TextField
                            label={t("SKU (optional)")}
                            value={form.data.sku}
                            onChange={(e) =>
                                form.setData("sku", e.target.value)
                            }
                            error={errors.sku}
                            autoCapitalize="characters"
                            hint={t(
                                "Your own product code. Helps match Excel imports.",
                            )}
                        />
                    </Card>

                    <Card
                        id="stock"
                        title={t(":first, :second and stock", { first: catalog.first, second: catalog.second.toLocaleLowerCase() })}
                        aside={
                            <span className="text-footnote text-fg-3 tabular-nums">
                                {t(":count in stock", { count: totalStock })}
                            </span>
                        }
                        className="order-3 scroll-mt-24"
                    >
                        {variantsEditor}
                    </Card>
                </div>

                <div className="contents lg:sticky lg:top-6 lg:flex lg:flex-col lg:gap-6">
                    <Card title={t("Price")} className="order-2">
                        <div
                            className={cn(
                                "grid grid-cols-1 gap-4",
                                showCost && "sm:grid-cols-2",
                            )}
                        >
                            <TextField
                                label={t("Selling price")}
                                inputMode="decimal"
                                value={form.data.sell_price}
                                onChange={(e) =>
                                    form.setData("sell_price", e.target.value)
                                }
                                error={errors.sell_price}
                                placeholder="0"
                                {...moneyField}
                            />
                            {showCost && (
                                <TextField
                                    label={t("Cost price")}
                                    inputMode="decimal"
                                    value={form.data.cost_price}
                                    onChange={(e) =>
                                        form.setData(
                                            "cost_price",
                                            e.target.value,
                                        )
                                    }
                                    error={errors.cost_price}
                                    placeholder="0"
                                    {...moneyField}
                                    hint={t("Only owners see this.")}
                                />
                            )}
                        </div>
                        {margin && (
                            <p
                                className={cn(
                                    "rounded-lg px-4 py-3 text-callout",
                                    margin.profit >= 0
                                        ? "bg-success-soft text-success"
                                        : "bg-danger-soft text-danger",
                                )}
                            >
                                {t("Profit per item: :amount (:percent%)", {
                                    amount: formatMoney(margin.profit, locale),
                                    percent: margin.percent,
                                })}
                            </p>
                        )}
                    </Card>

                    <Card title={t("Weight")} className="order-2">
                        <TextField
                            label={t("Weight (kg)")}
                            inputMode="decimal"
                            value={form.data.weight_kg}
                            onChange={(e) => form.setData("weight_kg", e.target.value)}
                            error={errors.weight_kg}
                            placeholder="0.5"
                            trailing={<span className="pr-4 text-body text-fg-3 select-none">{t("kg")}</span>}
                            hint={t("Used for courier deliveries (Onway.ge) so you don't type the weight on each order.")}
                        />
                        <div className="flex flex-wrap gap-2" role="group" aria-label={t("Usual weights")}>
                            {WEIGHT_CHIPS.map((chip) => {
                                const active = form.data.weight_kg.replace(",", ".") === chip;

                                return (
                                    <button
                                        key={chip}
                                        type="button"
                                        onClick={() => form.setData("weight_kg", chip)}
                                        aria-pressed={active}
                                        className={cn(
                                            "h-9 rounded-full px-3.5 text-footnote font-semibold tabular-nums transition-colors duration-150",
                                            active ? "bg-primary text-primary-fg" : "bg-surface-2 text-fg-2 hover:bg-surface-3",
                                        )}
                                    >
                                        {chip} {t("kg")}
                                    </button>
                                );
                            })}
                        </div>
                    </Card>

                    <Card className="order-4">
                        <Toggle
                            checked={form.data.is_active}
                            onChange={(checked) =>
                                form.setData("is_active", checked)
                            }
                            label={t("Available for orders")}
                            description={t(
                                "Turn off to hide it without deleting.",
                            )}
                        />
                        {errors.is_active && (
                            <p role="alert" className="mt-2 text-footnote text-pretty text-danger">
                                {errors.is_active}
                            </p>
                        )}
                    </Card>

                    <div className="order-5 flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between lg:flex-col-reverse lg:items-stretch">
                        {canDelete ? (
                            <Button
                                variant="danger-soft"
                                onClick={destroy}
                                icon={<Trash2 className="size-4.5" />}
                            >
                                {t("Delete product")}
                            </Button>
                        ) : (
                            <span />
                        )}
                        <Button
                            type="submit"
                            loading={form.processing}
                            disabled={!isNew && !form.isDirty}
                            className="sm:min-w-40"
                        >
                            {isNew ? t("Add product") : t("Save")}
                        </Button>
                    </div>
                </div>
            </form>

            {/* Existing products: who is waiting for a sold-out size, and a ready post for Instagram or Facebook. */}
            {product && (
                <div className="mt-8 grid grid-cols-1 gap-6 lg:grid-cols-2 lg:items-start lg:gap-8">
                    <WaitingBuyers waiting={waiting} />
                    <PostThisProduct productId={product.id} imageDownloadUrl={product.imageDownloadUrl} />
                </div>
            )}
        </Page>
    );
}

function Card({
    id,
    title,
    aside,
    children,
    className,
}: {
    id?: string;
    title?: string;
    aside?: ReactNode;
    children: ReactNode;
    className?: string;
}) {
    return (
        <section
            id={id}
            className={cn(
                "flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6",
                className,
            )}
        >
            {title && (
                <div className="flex items-baseline justify-between gap-3">
                    <h2 className="text-headline text-fg">{title}</h2>
                    {aside}
                </div>
            )}
            {children}
        </section>
    );
}

/**
 * The shelf the product sits on in the shop's website ("Dresses", "Bags"). Typed freely or picked in one tap;
 * left empty on a new product, it is guessed from the name.
 */
function CategoryField({ value, onChange, suggestions, error }: { value: string; onChange: (value: string) => void; suggestions: string[]; error?: string }) {
    const t = useT();
    const NEW = "__new__";
    const trimmed = value.trim();
    const known = suggestions.some((name) => name.toLocaleLowerCase() === trimmed.toLocaleLowerCase());
    // A category that is not among the suggestions (typed earlier, or by an import) is listed too, so it can be picked again.
    const names = trimmed !== "" && !known ? [trimmed, ...suggestions] : suggestions;
    const [adding, setAdding] = useState(false);
    const selected = adding ? NEW : (names.find((name) => name.toLocaleLowerCase() === trimmed.toLocaleLowerCase()) ?? "");

    return (
        <div className="flex flex-col gap-3">
            <MenuSelect<string>
                label={t("Category")}
                value={selected}
                searchPlaceholder={t("Search categories")}
                maxRows={5}
                onChange={(next) => {
                    if (next === NEW) {
                        setAdding(true);
                        onChange("");

                        return;
                    }

                    setAdding(false);
                    onChange(next);
                }}
                groups={[
                    { options: [{ value: "", label: t("No category (guessed from the name)") }] },
                    ...(names.length > 0 ? [{ options: names.map((name) => ({ value: name, label: name })) }] : []),
                    { options: [{ value: NEW, label: t("Add a new category"), icon: Plus }] },
                ]}
            />
            {adding && (
                <TextField
                    label={t("New category")}
                    value={value}
                    onChange={(e) => onChange(e.target.value)}
                    error={error}
                    placeholder={t("e.g. Dresses")}
                    maxLength={60}
                    autoFocus
                />
            )}
            {!adding && error && (
                <p role="alert" className="px-1 text-footnote text-danger">
                    {error}
                </p>
            )}
            <p className="-mt-1 px-1 text-footnote text-fg-3">{t("Groups the product on your website. Left empty, it is guessed from the name.")}</p>
        </div>
    );
}

function PhotoPicker({
    currentUrl,
    file,
    onPick,
    onRemove,
    error,
}: {
    currentUrl: string | null;
    file: File | null;
    onPick: (file: File) => void;
    onRemove: () => void;
    error?: string;
}) {
    const t = useT();
    const input = useRef<HTMLInputElement>(null);
    const [preview, setPreview] = useState<string | null>(null);

    useEffect(() => {
        if (!file) {
            setPreview(null);

            return;
        }

        const url = URL.createObjectURL(file);
        setPreview(url);

        return () => URL.revokeObjectURL(url);
    }, [file]);

    const shown = preview ?? currentUrl;

    return (
        <div className="flex shrink-0 flex-col items-center gap-1.5">
            <button
                type="button"
                onClick={() => input.current?.click()}
                className={cn(
                    "pressable relative flex size-24 items-center justify-center overflow-hidden rounded-xl bg-surface-2 text-fg-3 hover:text-fg-2",
                    error && "ring-2 ring-danger",
                )}
                aria-label={shown ? t("Change photo") : t("Add photo")}
            >
                {shown ? (
                    <img
                        src={shown}
                        alt=""
                        className="size-full object-cover"
                    />
                ) : (
                    <ImagePlus className="size-7" />
                )}
            </button>
            <input
                ref={input}
                type="file"
                accept="image/jpeg,image/png,image/webp"
                className="sr-only"
                tabIndex={-1}
                onChange={(event) => {
                    const picked = event.target.files?.[0];

                    if (picked) {
                        onPick(picked);
                    }

                    event.target.value = "";
                }}
            />
            {shown ? (
                <button
                    type="button"
                    onClick={onRemove}
                    className="text-footnote text-danger hover:underline"
                >
                    {t("Remove")}
                </button>
            ) : (
                <span className="text-footnote text-fg-3">{t("Photo")}</span>
            )}
            {error && (
                <span className="max-w-24 text-center text-caption text-danger">
                    {error}
                </span>
            )}
        </div>
    );
}

/** The most extra photos a product can have (ProductPhoto::MAX). */
const MAX_PHOTOS = 8;

/** More photos after the main one: other angles, details, the product worn. */
function MorePhotos({
    existing,
    files,
    onAdd,
    onRemoveFile,
    onRemoveExisting,
    error,
}: {
    existing: { id: number; url: string }[];
    files: File[];
    onAdd: (files: File[]) => void;
    onRemoveFile: (index: number) => void;
    onRemoveExisting: (id: number) => void;
    error?: string;
}) {
    const t = useT();
    const input = useRef<HTMLInputElement>(null);
    const previews = useMemo(() => files.map((file) => URL.createObjectURL(file)), [files]);
    const room = MAX_PHOTOS - existing.length - files.length;

    useEffect(() => () => previews.forEach((url) => URL.revokeObjectURL(url)), [previews]);

    const tiles = [
        ...existing.map((photo) => ({ key: `p-${photo.id}`, url: photo.url, remove: () => onRemoveExisting(photo.id) })),
        ...previews.map((url, index) => ({ key: url, url, remove: () => onRemoveFile(index) })),
    ];

    return (
        <div className="flex flex-col gap-2">
            <div className="flex items-baseline justify-between gap-3 px-1">
                <span className="text-footnote font-medium text-fg-2">{t("More photos")}</span>
                <span className="text-caption text-fg-3 tabular-nums">
                    {existing.length + files.length}/{MAX_PHOTOS}
                </span>
            </div>
            <div className="flex flex-wrap gap-2">
                {tiles.map((tile) => (
                    <div key={tile.key} className="relative size-16 overflow-hidden rounded-lg bg-surface-2">
                        <img src={tile.url} alt="" className="size-full object-cover" />
                        <button
                            type="button"
                            onClick={tile.remove}
                            aria-label={t("Remove photo")}
                            className="pressable absolute top-1 right-1 flex size-6 items-center justify-center rounded-full bg-black/60 text-white"
                        >
                            <X className="size-3.5" />
                        </button>
                    </div>
                ))}
                {room > 0 && (
                    <button
                        type="button"
                        onClick={() => input.current?.click()}
                        aria-label={t("Add photos")}
                        className={cn(
                            "pressable flex size-16 items-center justify-center rounded-lg border border-dashed border-separator text-fg-3 hover:text-fg-2",
                            error && "border-danger",
                        )}
                    >
                        <Plus className="size-5" />
                    </button>
                )}
            </div>
            <input
                ref={input}
                type="file"
                multiple
                accept="image/jpeg,image/png,image/webp"
                className="sr-only"
                tabIndex={-1}
                onChange={(event) => {
                    const picked = Array.from(event.target.files ?? []).slice(0, Math.max(0, room));

                    if (picked.length > 0) {
                        onAdd(picked);
                    }

                    event.target.value = "";
                }}
            />
            {error ? (
                <p role="alert" className="px-1 text-footnote text-danger">
                    {error}
                </p>
            ) : (
                tiles.length === 0 && <p className="px-1 text-footnote text-fg-3">{t("Other angles, details, the item worn. Buyers see them on your website.")}</p>
            )}
        </div>
    );
}
