import { router, useForm, usePoll } from "@inertiajs/react";
import {
    ArrowRight,
    CheckCircle2,
    CircleAlert,
    FileSpreadsheet,
    ShieldCheck,
    Sparkles,
} from "lucide-react";
import { useEffect, type FormEvent } from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { Button, LinkButton } from "@/Components/ui/Button";
import { Group, Row } from "@/Components/ui/Group";
import { MenuSelect } from "@/Components/ui/MenuSelect";
import { Spinner } from "@/Components/ui/Spinner";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { useCatalog } from "@/lib/catalog";

type Field =
    "name" | "group" | "sku" | "category" | "description" | "size" | "color" | "stock" | "sell_price" | "cost_price";

interface ImportData {
    id: number;
    name: string;
    status: "uploaded" | "queued" | "processing" | "finished" | "failed";
    headers: string[];
    sampleRows: string[][];
    mapping: Partial<Record<Field, number | null>>;
    /** What the AI noticed in the file; null when it did not read it (the columns were matched by their names). */
    aiNotes: string[] | null;
    totalRows: number;
    createdCount: number;
    updatedCount: number;
    failedCount: number;
    /** New products saved hidden because the plan's product limit was full. */
    hiddenCount: number;
    errors: { row: number; message: string }[];
}

interface Props {
    import: ImportData;
    fields: Field[];
}

export default function ImportMapping({ import: data, fields }: Props) {
    const t = useT();

    return (
        <Page>
            <PageHeader
                back={{ href: route("products.import.create"), label: t("Import products") }}
                title={t("Import products")}
                subtitle={
                    <span className="inline-flex items-center gap-1.5">
                        <FileSpreadsheet
                            className="size-4"
                            aria-hidden="true"
                        />
                        {data.name}
                    </span>
                }
            />
            {data.status === "uploaded" ? (
                <MappingStep data={data} fields={fields} />
            ) : (
                <ProgressStep data={data} />
            )}
        </Page>
    );
}

function useFieldLabels(): Record<Field, string> {
    const catalog = useCatalog();
    const t = useT();

    return {
        name: t("Product name"),
        group: t("Same product (handle or ID)"),
        sku: t("SKU"),
        category: t("Category"),
        description: t("Description"),
        size: catalog.first,
        color: catalog.second,
        stock: t("Stock"),
        sell_price: t("Selling price"),
        cost_price: t("Cost price"),
    };
}

function MappingStep({ data, fields }: { data: ImportData; fields: Field[] }) {
    const t = useT();
    const labels = useFieldLabels();
    const initial = Object.fromEntries(
        fields.map((field) => [field, data.mapping[field] ?? null]),
    ) as Record<Field, number | null>;
    const form = useForm<{ mapping: Record<Field, number | null> }>({
        mapping: initial,
    });
    const errors = form.errors as Record<string, string | undefined>;

    const setColumn = (field: Field, value: string) => {
        form.setData("mapping", {
            ...form.data.mapping,
            [field]: value === "" ? null : Number(value),
        });
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(route("products.import.update", data.id), {
            preserveScroll: true,
        });
    };

    const mappedFields = fields.filter(
        (field) => form.data.mapping[field] !== null,
    );

    return (
        <form onSubmit={submit} className="flex flex-col gap-7" noValidate>
            <section className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6">
                <div>
                    <h2 className="text-headline text-fg">
                        {t("Match the columns")}
                    </h2>
                    <p className="mt-1 text-callout text-fg-2">
                        {data.aiNotes !== null
                            ? t("The AI read your file and matched the columns. Fix anything that looks wrong.")
                            : t("We guessed from the column names. Fix anything that looks wrong.")}
                    </p>
                </div>
                {data.aiNotes !== null && data.aiNotes.length > 0 && (
                    <ul className="flex flex-col gap-2 rounded-xl bg-accent-soft px-4 py-3 text-footnote text-fg" aria-label={t("What the AI noticed")}>
                        {data.aiNotes.map((note) => (
                            <li key={note} className="flex gap-2">
                                <Sparkles className="mt-0.5 size-4 shrink-0 text-accent" aria-hidden="true" />
                                <span>{note}</span>
                            </li>
                        ))}
                    </ul>
                )}
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    {fields.map((field) => (
                        <div key={field} className="flex flex-col gap-1.5">
                            <MenuSelect<string>
                                label={field === "name" ? `${labels[field]} *` : labels[field]}
                                value={form.data.mapping[field] === null ? "" : String(form.data.mapping[field])}
                                onChange={(value) => setColumn(field, value)}
                                groups={[
                                    { options: [{ value: "", label: field === "name" ? t("Choose a column") : t("Skip (not in my file)") }] },
                                    { label: t("Columns in your file"), options: data.headers.map((header, index) => ({ value: String(index), label: header || t("Column :number", { number: index + 1 }) })) },
                                ]}
                            />
                            {errors[`mapping.${field}`] && (
                                <p role="alert" className="px-1 text-footnote text-danger">
                                    {errors[`mapping.${field}`]}
                                </p>
                            )}
                        </div>
                    ))}
                </div>
                {errors.mapping && (
                    <p className="text-footnote text-danger">
                        {errors.mapping}
                    </p>
                )}
            </section>

            <section className="flex flex-col gap-2">
                <h2 className="px-4 text-footnote font-semibold text-fg-2">
                    {t("Preview of the first rows")}
                </h2>
                <div className="scroll-area overflow-x-auto rounded-xl bg-surface shadow-card">
                    <table className="w-full min-w-max text-left text-footnote">
                        <thead className="table-head">
                            <tr>
                                {mappedFields.map((field) => (
                                    <th
                                        key={field}
                                        scope="col"
                                        className="px-4 py-3 font-semibold whitespace-nowrap text-fg-2"
                                    >
                                        {labels[field]}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="[&>tr+tr]:border-t [&>tr+tr]:border-separator">
                            {data.sampleRows.map((row, rowIndex) => (
                                <tr key={rowIndex}>
                                    {mappedFields.map((field) => {
                                        const value =
                                            row[
                                                form.data.mapping[
                                                    field
                                                ] as number
                                            ] ?? "";

                                        return (
                                            <td
                                                key={field}
                                                className={cn(
                                                    "max-w-56 truncate px-4 py-3 whitespace-nowrap",
                                                    value === ""
                                                        ? "text-fg-3"
                                                        : "text-fg",
                                                )}
                                            >
                                                {value === "" ? "—" : value}
                                            </td>
                                        );
                                    })}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <p className="px-4 text-footnote text-fg-3">
                    {t(":count rows in the file", { count: data.totalRows })}
                </p>
            </section>

            <p className="flex items-start gap-2.5 rounded-xl bg-accent-soft p-4 text-footnote text-fg-2">
                <ShieldCheck className="mt-px size-4.5 shrink-0 text-accent" aria-hidden="true" />
                {t("New products will be added and existing ones updated (found by SKU, or by name). Stock is set to the numbers in the file, empty cells change nothing, and nothing is deleted.")}
            </p>

            <div className="flex flex-col-reverse gap-3 sm:flex-row sm:justify-between">
                <Button
                    variant="secondary"
                    onClick={() =>
                        router.delete(route("products.import.destroy", data.id))
                    }
                >
                    {t("Choose another file")}
                </Button>
                <Button
                    type="submit"
                    loading={form.processing}
                    icon={<ArrowRight className="size-4.5" />}
                    className="sm:min-w-48"
                >
                    {t("Import :count rows", { count: data.totalRows })}
                </Button>
            </div>
        </form>
    );
}

function ProgressStep({ data }: { data: ImportData }) {
    const t = useT();
    const running = data.status === "queued" || data.status === "processing";

    // Check back while the queued job works; stop as soon as the page reports a final state.
    const poll = usePoll(1500, { only: ["import"] }, { autoStart: running });

    useEffect(() => {
        if (!running) {
            poll.stop();
        }
    }, [running, poll]);

    if (running) {
        return (
            <div
                className="enter-fade flex flex-col items-center rounded-xl bg-surface px-6 py-14 text-center shadow-card"
                aria-live="polite"
            >
                <Spinner className="size-7 text-accent" />
                <h2 className="mt-5 text-headline text-fg">
                    {t("Importing :count rows…", { count: data.totalRows })}
                </h2>
                <p className="mt-1.5 max-w-xs text-callout text-fg-2">
                    {t("You can leave this screen. The import keeps going.")}
                </p>
            </div>
        );
    }

    const failed = data.status === "failed";

    return (
        <div className="enter-fade flex flex-col gap-7" aria-live="polite">
            <div className="flex flex-col items-center rounded-xl bg-surface px-6 py-10 text-center shadow-card">
                <div
                    className={cn(
                        "mb-4 flex size-16 items-center justify-center rounded-xl",
                        failed
                            ? "bg-danger-soft text-danger"
                            : "bg-success-soft text-success",
                    )}
                >
                    {failed ? (
                        <CircleAlert className="size-7" />
                    ) : (
                        <CheckCircle2 className="size-7" />
                    )}
                </div>
                <h2 className="text-headline text-fg">
                    {failed ? t("Import failed") : t("Import finished")}
                </h2>
                {!failed && (
                    <dl className="mt-6 grid w-full max-w-sm grid-cols-1 gap-2 sm:grid-cols-3">
                        <Stat
                            label={t("New")}
                            value={data.createdCount}
                            tone="text-success"
                        />
                        <Stat
                            label={t("Updated")}
                            value={data.updatedCount}
                            tone="text-accent"
                        />
                        <Stat
                            label={t("Skipped")}
                            value={data.failedCount}
                            tone={
                                data.failedCount > 0
                                    ? "text-warning"
                                    : "text-fg-3"
                            }
                        />
                    </dl>
                )}
                {!failed && data.hiddenCount > 0 && (
                    <p className="mt-4 max-w-sm text-footnote text-pretty text-warning">
                        {t(":count saved hidden: over your plan’s product limit", { count: data.hiddenCount })}
                    </p>
                )}
                <div className="mt-7 flex flex-col gap-3 sm:flex-row">
                    <LinkButton href={route("products.index")}>
                        {t("View products")}
                    </LinkButton>
                    <LinkButton
                        href={route("products.import.create")}
                        variant="secondary"
                    >
                        {t("Import another file")}
                    </LinkButton>
                </div>
            </div>

            {data.errors.length > 0 && (
                <Group
                    title={t("Rows that were skipped")}
                    footer={
                        data.failedCount > data.errors.length
                            ? t("Showing the first :count.", {
                                  count: data.errors.length,
                              })
                            : undefined
                    }
                >
                    {data.errors.map((error, index) => (
                        <Row
                            key={index}
                            label={error.message}
                            detail={
                                error.row > 0
                                    ? t("Row :row", { row: error.row })
                                    : undefined
                            }
                        />
                    ))}
                </Group>
            )}
        </div>
    );
}

/** Phones: one row per number (label left, number right) so labels never break mid-word; three tiles from sm up. */
function Stat({
    label,
    value,
    tone,
}: {
    label: string;
    value: number;
    tone: string;
}) {
    return (
        <div className="flex items-center justify-between gap-3 rounded-xl bg-surface-2 px-4 py-2.5 text-left sm:block sm:px-2 sm:py-3 sm:text-center">
            <dt className="text-footnote text-fg-2">{label}</dt>
            <dd className={cn("text-title tabular-nums", tone)}>{value}</dd>
        </div>
    );
}
