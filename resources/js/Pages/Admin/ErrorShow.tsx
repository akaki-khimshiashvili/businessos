import { Head, Link, router } from "@inertiajs/react";
import { ChevronLeft } from "lucide-react";
import { useState } from "react";
import { Panel, Pill } from "@/Components/admin/shared";
import { Button } from "@/Components/ui/Button";

interface Props {
    error: {
        id: number;
        exception: string;
        message: string;
        place: string | null;
        url: string | null;
        method: string | null;
        userId: number | null;
        shopId: number | null;
        occurrences: number;
        firstSeen: string;
        lastSeen: string;
        resolved: boolean;
        trace: string | null;
        requestId: string | null;
    };
}

/**
 * One error group with everything needed to fix it: where it happened, on which page, for whom, and the stack trace.
 */
export default function AdminErrorShow({ error }: Props) {
    const [processing, setProcessing] = useState(false);

    const toggle = () =>
        router.patch(route("admin.health.errors.resolve", error.id), { resolved: !error.resolved }, { onStart: () => setProcessing(true), onFinish: () => setProcessing(false) });

    const facts: [string, string | null][] = [
        ["Where", error.place],
        ["Request", error.url ? `${error.method ?? ""} ${error.url}` : null],
        ["Happened", `${error.occurrences} times`],
        ["First seen", error.firstSeen],
        ["Last seen", error.lastSeen],
        ["User id", error.userId !== null ? String(error.userId) : null],
    ];

    return (
        <div className="flex flex-col gap-6">
            <Head title="Error · Console" />
            <header className="flex flex-col gap-2">
                <Link href={route("admin.health")} className="flex w-fit items-center gap-1 text-callout font-medium text-accent hover:opacity-80">
                    <ChevronLeft className="size-4.5" /> Health
                </Link>
                <div className="flex flex-wrap items-center gap-3">
                    <h1 className="text-title break-all text-fg">{error.exception}</h1>
                    <Pill tone={error.resolved ? "success" : "danger"}>{error.resolved ? "Resolved" : "Open"}</Pill>
                </div>
                <p className="text-callout whitespace-pre-wrap text-fg-2">{error.message}</p>
                <div className="flex flex-wrap gap-2">
                    <Button variant="secondary" size="sm" loading={processing} onClick={toggle}>
                        {error.resolved ? "Reopen" : "Mark resolved"}
                    </Button>
                    {error.requestId && (
                        <Link href={route("admin.logs", { request: error.requestId, level: "debug" })} className="flex h-9 items-center rounded-[10px] px-3.5 text-footnote font-semibold text-accent hover:bg-accent-soft">
                            Logs from this request →
                        </Link>
                    )}
                </div>
            </header>

            <Panel title="Details">
                <dl className="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2">
                    {facts
                        .filter((fact): fact is [string, string] => fact[1] !== null)
                        .map(([label, value]) => (
                            <div key={label} className="min-w-0">
                                <dt className="text-footnote text-fg-3">{label}</dt>
                                <dd className="font-mono text-footnote break-all text-fg">
                                    {label === "Request" && error.shopId !== null ? (
                                        <>
                                            {value} ·{" "}
                                            <Link href={route("admin.shops.show", error.shopId)} className="text-accent">
                                                shop #{error.shopId}
                                            </Link>
                                        </>
                                    ) : (
                                        value
                                    )}
                                </dd>
                            </div>
                        ))}
                </dl>
            </Panel>

            {error.trace && (
                <Panel title="Stack trace">
                    <pre className="scroll-area max-h-[60vh] overflow-auto rounded-2xl bg-surface-2 p-4 font-mono text-caption leading-relaxed text-fg-2">{error.trace}</pre>
                </Panel>
            )}
        </div>
    );
}
