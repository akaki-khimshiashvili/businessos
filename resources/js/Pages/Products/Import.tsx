import { useForm } from "@inertiajs/react";
import {
    CheckCircle2,
    CircleAlert,
    Download,
    Eraser,
    FileSpreadsheet,
    LoaderCircle,
    PackagePlus,
    RefreshCw,
    ScanSearch,
    ShieldCheck,
    Upload,
    type LucideIcon,
} from "lucide-react";
import { useRef, useState, type CSSProperties, type DragEvent } from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { Button, LinkButton } from "@/Components/ui/Button";
import { GLOSS, type GlossTone } from "@/Components/ui/Glass";
import { Group, Row } from "@/Components/ui/Group";
import { useCatalog } from "@/lib/catalog";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import type { ShopType } from "@/types/global";

interface RecentImport {
    id: number;
    name: string;
    status: "uploaded" | "queued" | "processing" | "finished" | "failed";
    createdCount: number;
    updatedCount: number;
    date: string;
}

/** Example rows in the shop's own goods, so the sample looks like their real file. [name, sku, option 1, option 2, stock, price, cost] */
const EXAMPLES: Record<ShopType, string[][]> = {
    clothing: [
        ["შავი კაბა", "DR-01", "M", "შავი", "3", "89", "40"],
        ["შავი კაბა", "DR-01", "L", "შავი", "2", "89", "40"],
        ["თეთრი მაისური", "TS-07", "S", "თეთრი", "10", "35", "12"],
    ],
    shoes: [
        ["ბოტასი", "SN-02", "38", "თეთრი", "4", "150", "80"],
        ["ბოტასი", "SN-02", "39", "თეთრი", "2", "150", "80"],
        ["სანდალი", "SD-11", "37", "შავი", "6", "70", "30"],
    ],
    cosmetics: [
        ["სახის კრემი", "CR-05", "50 ml", "", "8", "45", "20"],
        ["სახის კრემი", "CR-05", "100 ml", "", "5", "75", "32"],
        ["პომადა", "LP-12", "", "წითელი", "12", "25", "9"],
    ],
    jewelry: [
        ["ვერცხლის ბეჭედი", "RG-03", "17", "ვერცხლი", "3", "60", "25"],
        ["ვერცხლის ბეჭედი", "RG-03", "18", "ვერცხლი", "2", "60", "25"],
        ["საყურე", "ER-08", "", "ოქრო", "5", "120", "55"],
    ],
    electronics: [
        ["ტელეფონის ქეისი", "CS-15", "iPhone 15", "შავი", "10", "25", "8"],
        ["ტელეფონის ქეისი", "CS-15", "iPhone 16", "შავი", "6", "25", "8"],
        ["დამტენი", "CH-20", "", "თეთრი", "15", "35", "14"],
    ],
    food: [
        ["თაფლი", "HN-01", "250 g", "", "20", "15", "7"],
        ["თაფლი", "HN-01", "1 kg", "", "8", "45", "22"],
        ["ჩურჩხელა", "CH-02", "", "ნიგვზის", "30", "5", "2"],
    ],
    home: [
        ["სანთელი", "CN-04", "პატარა", "თეთრი", "12", "18", "6"],
        ["სანთელი", "CN-04", "დიდი", "თეთრი", "6", "30", "11"],
        ["ლარნაკი", "VS-09", "", "ლურჯი", "4", "65", "28"],
    ],
    other: [
        ["პროდუქტი A", "PR-01", "", "", "10", "20", "8"],
        ["პროდუქტი B", "PR-02", "დიდი", "", "5", "35", "15"],
        ["პროდუქტი B", "PR-02", "პატარა", "", "7", "25", "10"],
    ],
};

export default function ProductImport({ recent }: { recent: RecentImport[] }) {
    const t = useT();
    const catalog = useCatalog();
    const input = useRef<HTMLInputElement>(null);
    const [dragging, setDragging] = useState(false);
    const form = useForm<{ file: File | null }>({ file: null });

    const columns = [t("Name"), t("SKU"), catalog.first, catalog.second, t("Stock"), t("Price"), t("Cost price")];
    const examples = EXAMPLES[catalog.type] ?? EXAMPLES.other;

    const upload = (file: File) => {
        form.transform(() => ({ file }));
        form.post(route("products.import.store"), { forceFormData: true });
    };

    const onDrop = (event: DragEvent) => {
        event.preventDefault();
        setDragging(false);
        const file = event.dataTransfer.files[0];

        if (file) {
            upload(file);
        }
    };

    // A ready-made file with the right columns (and the example rows), so nobody has to guess the layout.
    const downloadTemplate = () => {
        const escape = (cell: string) => (/[",\n]/.test(cell) ? `"${cell.replaceAll('"', '""')}"` : cell);
        const csv = [columns, ...examples].map((row) => row.map(escape).join(",")).join("\r\n");
        // The byte-order mark makes Excel read Georgian letters correctly.
        const url = URL.createObjectURL(new Blob(["﻿" + csv], { type: "text/csv;charset=utf-8" }));
        const link = Object.assign(document.createElement("a"), { href: url, download: "businessos-products.csv" });
        link.click();
        URL.revokeObjectURL(url);
    };

    return (
        <Page>
            <PageHeader
                back={{ href: route("products.index"), label: t("Products") }}
                title={t("Import products")}
                subtitle={t("Add or update many products at once from an Excel or CSV file.")}
            />

            <div className="flex flex-col gap-6">
                {/* The quickest start for a new shop: no file needed. */}
                <section className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:flex-row sm:items-center sm:justify-between sm:p-6">
                    <div className="flex min-w-0 flex-col gap-1">
                        <h2 className="text-headline text-pretty text-fg">{t("Starting out? Build your catalog from your posts")}</h2>
                        <p className="text-callout text-pretty text-fg-2">{t("We read your latest Instagram or Facebook posts and suggest your products.")}</p>
                    </div>
                    <LinkButton href={route("products.from-posts.create")} icon={<ScanSearch className="size-4.5" />} className="max-sm:w-full">
                        {t("From your posts")}
                    </LinkButton>
                </section>

                {/* 1–2–3: the whole process at a glance. */}
                <ol className="grid grid-cols-1 gap-3 sm:grid-cols-3 sm:gap-4">
                    <Step number={1} title={t("Prepare the file")} text={t("One row per product, or per size/color of a product. Use our template if you like.")} />
                    <Step number={2} title={t("Upload it")} text={t("Then check which column is which. Nothing is saved yet.")} />
                    <Step number={3} title={t("Import")} text={t("New products are added, existing ones updated. You see the result right away.")} />
                </ol>

                {/* The upload. */}
                <div
                    onDragOver={(event) => {
                        event.preventDefault();
                        setDragging(true);
                    }}
                    onDragLeave={() => setDragging(false)}
                    onDrop={onDrop}
                    className={cn(
                        "flex flex-col items-center rounded-xl border-2 border-dashed px-6 py-10 text-center transition-colors duration-150",
                        dragging ? "border-accent bg-accent-soft" : "border-separator bg-surface",
                        form.errors.file && "border-danger",
                    )}
                >
                    <div className="mb-4 flex size-16 items-center justify-center rounded-xl bg-accent-soft text-accent">
                        <FileSpreadsheet className="size-7" />
                    </div>
                    <h2 className="text-headline text-fg">{t("Drop your file here")}</h2>
                    <p className="mt-1 text-callout text-fg-2">{t(".xlsx, .ods or .csv, up to 10 MB")}</p>
                    <div className="mt-6 flex flex-col gap-2 sm:flex-row">
                        <Button loading={form.processing} onClick={() => input.current?.click()} icon={<Upload className="size-4.5" />}>
                            {t("Choose a file")}
                        </Button>
                        <Button variant="secondary" onClick={downloadTemplate} icon={<Download className="size-4.5" />}>
                            {t("Download a template")}
                        </Button>
                    </div>
                    {form.errors.file && (
                        <p role="alert" className="mt-3 text-footnote text-danger">
                            {form.errors.file}
                        </p>
                    )}
                    <input
                        ref={input}
                        type="file"
                        accept=".xlsx,.ods,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                        className="sr-only"
                        tabIndex={-1}
                        onChange={(event) => {
                            const file = event.target.files?.[0];

                            if (file) {
                                upload(file);
                            }

                            event.target.value = "";
                        }}
                    />
                </div>

                {/* How the file should look, in the shop's own goods. */}
                <section className="flex flex-col gap-3 rounded-xl bg-surface p-5 shadow-card sm:p-6">
                    <div>
                        <h2 className="text-headline text-fg">{t("How the file should look")}</h2>
                        <p className="mt-0.5 text-footnote text-fg-2">
                            {t("The first row has the column names. Only the name is required; leave the rest empty if you do not have it.")}
                        </p>
                    </div>
                    <div className="scroll-area -mx-5 overflow-x-auto px-5 sm:mx-0 sm:px-0">
                        <table className="w-full min-w-max text-left text-footnote">
                            <thead>
                                <tr className="border-b border-separator">
                                    {columns.map((column, index) => (
                                        <th key={index} scope="col" className="px-3 py-2.5 font-semibold whitespace-nowrap text-fg-2 first:pl-0">
                                            {column}
                                            {index === 0 && <span className="text-danger"> *</span>}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="[&>tr+tr]:border-t [&>tr+tr]:border-separator">
                                {examples.map((row, rowIndex) => (
                                    <tr key={rowIndex}>
                                        {row.map((cell, cellIndex) => (
                                            <td key={cellIndex} className={cn("px-3 py-2.5 whitespace-nowrap first:pl-0", cell === "" ? "text-fg-3" : "text-fg")}>
                                                {cell === "" ? "—" : cell}
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <p className="text-footnote text-fg-3">
                        {t("Rows with the same SKU (or the same name, when there is no SKU) become one product with several options, like the first two rows above.")}
                    </p>
                </section>

                {/* What an import does, in plain words. */}
                <section className="flex flex-col gap-3">
                    <h2 className="px-1 text-headline text-fg">{t("What happens when you import")}</h2>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-4">
                        <Rule
                            icon={PackagePlus}
                            tone="green"
                            title={t("New products are added")}
                            text={t("A product we cannot find in your shop is created with everything in its row.")}
                        />
                        <Rule
                            icon={RefreshCw}
                            tone="blue"
                            title={t("Existing products are updated")}
                            text={t(
                                "We find them by SKU, or by name when there is no SKU. Prices from the file replace the old ones, and stock is set to the number in the file (it is not added on top).",
                            )}
                        />
                        <Rule
                            icon={Eraser}
                            tone="amber"
                            title={t("Empty cells change nothing")}
                            text={t("Leave a price or stock empty to keep what the product has now. A new size or color in the file is added to the product.")}
                        />
                        <Rule
                            icon={ShieldCheck}
                            tone="steel"
                            title={t("Nothing is deleted")}
                            text={t("Products that are not in the file stay as they are. Rows with mistakes are skipped and listed, the rest still imports.")}
                        />
                    </div>
                    <p className="px-1 text-footnote text-fg-3">{t("To change one product, open it in Products. Import is for many at once.")}</p>
                </section>

                {recent.length > 0 && (
                    <Group title={t("Recent imports")}>
                        {recent.map((item) => (
                            <Row
                                key={item.id}
                                icon={<ImportStatusIcon status={item.status} />}
                                iconTint={item.status === "failed" ? "bg-danger" : item.status === "finished" ? "bg-success" : "bg-fg-3"}
                                label={item.name}
                                detail={
                                    item.status === "finished"
                                        ? t(":created new, :updated updated · :date", { created: item.createdCount, updated: item.updatedCount, date: item.date })
                                        : item.date
                                }
                                href={route("products.import.show", item.id)}
                            />
                        ))}
                    </Group>
                )}
            </div>
        </Page>
    );
}

function Step({ number, title, text }: { number: number; title: string; text: string }) {
    return (
        <li className="flex gap-3 rounded-xl bg-surface p-4 shadow-card">
            <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-accent text-footnote font-bold text-accent-fg tabular-nums">{number}</span>
            <span className="flex min-w-0 flex-col gap-0.5">
                <span className="text-callout font-semibold text-fg">{title}</span>
                <span className="text-footnote text-fg-2">{text}</span>
            </span>
        </li>
    );
}

function Rule({ icon: Icon, tone, title, text }: { icon: LucideIcon; tone: GlossTone; title: string; text: string }) {
    return (
        <div className="flex gap-3 rounded-xl bg-surface p-4 shadow-card" style={{ "--tone": GLOSS[tone] } as CSSProperties}>
            <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-[color-mix(in_oklab,var(--tone)_14%,transparent)] text-(--tone)">
                <Icon className="size-4.5" strokeWidth={2.2} aria-hidden="true" />
            </span>
            <span className="flex min-w-0 flex-col gap-0.5">
                <span className="text-callout font-semibold text-fg">{title}</span>
                <span className="text-footnote text-fg-2">{text}</span>
            </span>
        </div>
    );
}

function ImportStatusIcon({ status }: { status: RecentImport["status"] }) {
    if (status === "finished") {
        return <CheckCircle2 />;
    }

    if (status === "failed") {
        return <CircleAlert />;
    }

    if (status === "uploaded") {
        return <FileSpreadsheet />;
    }

    return <LoaderCircle className="animate-spin" />;
}
