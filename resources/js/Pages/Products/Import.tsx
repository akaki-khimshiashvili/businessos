import { useForm } from "@inertiajs/react";
import {
    CheckCircle2,
    CircleAlert,
    FileSpreadsheet,
    LoaderCircle,
    Upload,
} from "lucide-react";
import { useRef, useState, type DragEvent } from "react";
import { PageHeader } from "@/Components/PageHeader";
import { Button } from "@/Components/ui/Button";
import { Group, Row } from "@/Components/ui/Group";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

interface RecentImport {
    id: number;
    name: string;
    status: "uploaded" | "queued" | "processing" | "finished" | "failed";
    createdCount: number;
    updatedCount: number;
    date: string;
}

export default function ProductImport({ recent }: { recent: RecentImport[] }) {
    const t = useT();
    const input = useRef<HTMLInputElement>(null);
    const [dragging, setDragging] = useState(false);
    const form = useForm<{ file: File | null }>({ file: null });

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

    return (
        <>
            <PageHeader
                back={{ href: route("products.index"), label: t("Products") }}
                title={t("Import products")}
                subtitle={t(
                    "From Excel or CSV. You choose which column is which before anything is saved.",
                )}
            />

            <div className="flex flex-col gap-7 lg:grid lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)] lg:items-start lg:gap-6">
                <div
                    onDragOver={(event) => {
                        event.preventDefault();
                        setDragging(true);
                    }}
                    onDragLeave={() => setDragging(false)}
                    onDrop={onDrop}
                    className={cn(
                        "flex flex-col items-center rounded-3xl border-2 border-dashed px-6 py-10 text-center lg:min-h-96 lg:justify-center transition-colors duration-150",
                        dragging
                            ? "border-accent bg-accent-soft"
                            : "border-separator bg-surface",
                        form.errors.file && "border-danger",
                    )}
                >
                    <div className="mb-4 flex size-16 items-center justify-center rounded-[20px] bg-accent-soft text-accent">
                        <FileSpreadsheet className="size-7" />
                    </div>
                    <h2 className="text-headline text-fg">
                        {t("Choose a spreadsheet")}
                    </h2>
                    <p className="mt-1.5 max-w-sm text-callout text-fg-2">
                        {t(
                            "First row should have column names, like Name, Size, Color, Stock, Price.",
                        )}
                    </p>
                    <Button
                        className="mt-6"
                        loading={form.processing}
                        onClick={() => input.current?.click()}
                        icon={<Upload className="size-4.5" />}
                    >
                        {t("Upload file")}
                    </Button>
                    <p className="mt-3 text-footnote text-fg-3">
                        {t(".xlsx, .ods or .csv, up to 10 MB")}
                    </p>
                    {form.errors.file && (
                        <p
                            role="alert"
                            className="mt-3 text-footnote text-danger"
                        >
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

                <div className="flex flex-col gap-7">
                    <Group
                        title={t("Tips")}
                        footer={t(
                            "Rows with the same SKU, or the same name when there is no SKU, become one product with several sizes and colors.",
                        )}
                    >
                        <Tip
                            title={t("One row per size and color")}
                            text={t(
                                "“Dress, M, Black, 3” and “Dress, L, Black, 2” → one dress with two variants.",
                            )}
                        />
                        <Tip
                            title={t("Already have the product?")}
                            text={t(
                                "Its prices and the stock of matching sizes are updated.",
                            )}
                        />
                    </Group>

                    {recent.length > 0 && (
                        <Group title={t("Recent imports")}>
                            {recent.map((item) => (
                                <Row
                                    key={item.id}
                                    icon={
                                        <ImportStatusIcon
                                            status={item.status}
                                        />
                                    }
                                    iconTint={
                                        item.status === "failed"
                                            ? "bg-danger"
                                            : item.status === "finished"
                                              ? "bg-success"
                                              : "bg-fg-3"
                                    }
                                    label={item.name}
                                    detail={
                                        item.status === "finished"
                                            ? t(
                                                  ":created new, :updated updated · :date",
                                                  {
                                                      created:
                                                          item.createdCount,
                                                      updated:
                                                          item.updatedCount,
                                                      date: item.date,
                                                  },
                                              )
                                            : item.date
                                    }
                                    href={route(
                                        "products.import.show",
                                        item.id,
                                    )}
                                />
                            ))}
                        </Group>
                    )}
                </div>
            </div>
        </>
    );
}

/** Tips are short paragraphs, so they wrap instead of truncating like list rows. */
function Tip({ title, text }: { title: string; text: string }) {
    return (
        <div className="flex flex-col gap-0.5 px-4 py-3">
            <span className="text-callout text-fg">{title}</span>
            <span className="text-footnote text-fg-3">{text}</span>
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
