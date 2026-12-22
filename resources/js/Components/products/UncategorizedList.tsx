import { Link, router } from "@inertiajs/react";
import { Check, Plus, Sparkles } from "lucide-react";
import { useState, type FormEvent } from "react";
import { ProductThumb, type ProductListItem } from "@/Pages/Products/Index";
import { Button } from "@/Components/ui/Button";
import { Badge } from "@/Components/ui/Badge";
import { MenuSelect } from "@/Components/ui/MenuSelect";
import { TextField } from "@/Components/ui/TextField";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { formatMoney } from "@/lib/money";

/** The value of "Add a new category" in the menu. */
const NEW = "__new__";

/** What changes in the list once products get a category. */
const RELOAD = { only: ["products", "filters", "counts", "uncategorized", "categoryNames", "hasCategories", "total", "flash", "errors"], reset: ["products"] };

/** The top of the "without a category" list: what it is, and one try at sorting by name. */
export function UncategorizedIntro({ count, canAutoSort }: { count: number; canAutoSort: boolean }) {
    const t = useT();
    const [sorting, setSorting] = useState(false);

    return (
        <div className="mb-4 flex flex-col gap-3 rounded-xl bg-surface p-4 shadow-card sm:flex-row sm:items-center sm:justify-between sm:p-5">
            <div className="flex min-w-0 flex-col gap-0.5">
                <h2 className="text-callout font-semibold text-fg">{t(":count without a category", { count })}</h2>
                <p className="text-footnote text-pretty text-fg-3">{t("Pick a category next to each product, or tick several and move them together.")}</p>
            </div>
            {canAutoSort && (
                <Button
                    variant="secondary"
                    size="sm"
                    className="shrink-0"
                    loading={sorting}
                    icon={<Sparkles className="size-4" />}
                    onClick={() => router.post(route("products.categories.sort"), {}, { preserveScroll: true, preserveState: true, ...RELOAD, onStart: () => setSorting(true), onFinish: () => setSorting(false) })}
                >
                    {t("Sort automatically")}
                </Button>
            )}
        </div>
    );
}

/** Saves the category of some products; they then leave the list. */
function useAssign(search: string) {
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string>();

    const assign = (ids: number[], name: string, onDone?: () => void) =>
        router.put(
            route("products.categories.assign"),
            { name, product_ids: ids, q: search },
            {
                preserveScroll: true,
                preserveState: true,
                ...RELOAD,
                onStart: () => {
                    setSaving(true);
                    setError(undefined);
                },
                onFinish: () => setSaving(false),
                onError: (errors) => setError(Object.values(errors)[0]),
                onSuccess: onDone,
            },
        );

    return { saving, error, assign };
}

/** A menu of the shop's categories; "Add a new category" turns it into a name field. */
function CategoryPicker({ names, saving, error, onPick, className }: { names: string[]; saving: boolean; error?: string; onPick: (name: string) => void; className?: string }) {
    const t = useT();
    const [adding, setAdding] = useState(false);
    const [name, setName] = useState("");

    if (adding) {
        const save = (event: FormEvent) => {
            event.preventDefault();

            if (name.trim() !== "") {
                onPick(name.trim());
            }
        };

        return (
            <form onSubmit={save} className={cn("flex items-start gap-2", className)} noValidate>
                <TextField label={t("New category")} hideLabel autoFocus className="min-w-0 flex-1" value={name} maxLength={60} placeholder={t("e.g. Dresses")} onChange={(event) => setName(event.target.value)} onKeyDown={(event) => event.key === "Escape" && setAdding(false)} error={error} />
                <Button type="submit" loading={saving} disabled={name.trim() === ""} aria-label={t("Save")} icon={<Check className="size-4.5" />} />
            </form>
        );
    }

    return (
        <div className={className}>
            <MenuSelect
                label={t("Category")}
                className="[&>span:first-child]:sr-only"
                value=""
                placeholder={t("Choose a category")}
                searchPlaceholder={names.length > 7 ? t("Search categories") : undefined}
                disabled={saving}
                onChange={(next) => (next === NEW ? setAdding(true) : onPick(next))}
                groups={[...(names.length > 0 ? [{ options: names.map((option) => ({ value: option, label: option })) }] : []), { options: [{ value: NEW, label: t("Add a new category"), icon: Plus }] }]}
            />
            {error && (
                <p role="alert" className="mt-1.5 px-1 text-footnote text-danger">
                    {error}
                </p>
            )}
        </div>
    );
}

/** A product without a category: a tick for moving several at once, and its own menu. */
export function UncategorizedRow({ product, names, search, selected, onSelect }: { product: ProductListItem; names: string[]; search: string; selected: boolean; onSelect: (selected: boolean) => void }) {
    const t = useT();
    const locale = useLocale();
    const { saving, error, assign } = useAssign(search);

    return (
        <li className={cn("flex flex-col gap-3 px-4 py-3.5 transition-colors duration-100 sm:flex-row sm:items-center sm:gap-4 md:px-5", selected && "bg-surface-2/60")}>
            <div className="flex min-w-0 flex-1 items-center gap-3">
                <label className="-m-2 flex shrink-0 cursor-pointer items-center p-2">
                    <input type="checkbox" checked={selected} onChange={(event) => onSelect(event.target.checked)} aria-label={t("Select :name", { name: product.name })} className="size-5 cursor-pointer accent-(--accent)" />
                </label>
                <Link href={route("products.edit", product.id)} className={cn("group flex min-w-0 flex-1 items-center gap-3", !product.isActive && "opacity-60")}>
                    <ProductThumb url={product.imageUrl} name={product.name} />
                    <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                        <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
                            <span className="text-callout font-semibold text-pretty text-fg group-hover:underline">{product.name}</span>
                            {!product.isActive && <Badge>{t("Hidden")}</Badge>}
                        </span>
                        <span className="text-footnote text-fg-3 tabular-nums">{[formatMoney(product.sellPrice, locale), product.sku].filter(Boolean).join(" · ")}</span>
                    </span>
                </Link>
            </div>
            <CategoryPicker names={names} saving={saving} error={error} onPick={(name) => assign([product.id], name, () => onSelect(false))} className="w-full sm:w-64 sm:shrink-0" />
        </li>
    );
}

/** Shown while products are ticked: one category for all of them. */
export function AssignBar({ ids, names, search, onDone }: { ids: number[]; names: string[]; search: string; onDone: () => void }) {
    const t = useT();
    const { saving, error, assign } = useAssign(search);

    return (
        <div data-save-bar className="enter-fade sticky bottom-[calc(var(--tabbar-height)+max(0.75rem,var(--safe-bottom))+0.75rem)] z-20 mt-4 flex flex-wrap items-center gap-2 rounded-xl bg-surface p-2.5 pl-4 shadow-raised ring-1 ring-line lg:bottom-5">
            <span className="min-w-24 flex-1 text-footnote font-medium text-fg-2 tabular-nums">{t(":count selected", { count: ids.length })}</span>
            <Button variant="ghost" size="sm" onClick={onDone} disabled={saving}>
                {t("Cancel")}
            </Button>
            <CategoryPicker names={names} saving={saving} error={error} onPick={(name) => assign(ids, name, onDone)} className="w-full sm:w-72" />
        </div>
    );
}
