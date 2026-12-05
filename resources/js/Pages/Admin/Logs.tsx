import { Head, Link, router } from "@inertiajs/react";
import { ChevronRight, X } from "lucide-react";
import { useState } from "react";
import { Pager, Panel, Pill, plural, type Paginated } from "@/Components/admin/shared";
import { SearchField } from "@/Components/SearchField";
import { cn } from "@/lib/cn";

type Level = "debug" | "info" | "notice" | "warning" | "error" | "critical" | "alert" | "emergency";
type Period = "1h" | "24h" | "7d" | "14d";

interface LogLine {
    id: number;
    level: Level;
    channel: string;
    message: string;
    context: Record<string, unknown> | null;
    requestId: string | null;
    userId: number | null;
    shopId: number | null;
    request: string | null;
    at: string;
    ago: string;
}

interface Filters {
    level: Level;
    period: Period;
    channel: string | null;
    request: string | null;
    q: string | null;
}

interface Props {
    logs: Paginated<LogLine>;
    filters: Filters;
    counts: Partial<Record<Level, number>>;
    channels: string[];
}

const LEVELS: { value: Level; label: string }[] = [
    { value: "debug", label: "Debug" },
    { value: "info", label: "Info" },
    { value: "warning", label: "Warning" },
    { value: "error", label: "Error" },
    { value: "critical", label: "Critical" },
];

const PERIODS: { value: Period; label: string }[] = [
    { value: "1h", label: "1 h" },
    { value: "24h", label: "24 h" },
    { value: "7d", label: "7 d" },
    { value: "14d", label: "14 d" },
];

function levelTone(level: Level): "neutral" | "accent" | "warning" | "danger" {
    if (level === "debug") {
        return "neutral";
    }

    if (level === "info" || level === "notice") {
        return "accent";
    }

    return level === "warning" ? "warning" : "danger";
}

/**
 * The app's log lines, newest first. Filter by minimum level, time, channel or text; a request id shows every line
 * of that one request (and the jobs it queued). Lines open to show their context.
 */
export default function AdminLogs({ logs, filters, counts, channels }: Props) {
    const visit = (next: Partial<Filters>) =>
        router.get(route("admin.logs"), { ...filters, ...next }, { preserveState: true, preserveScroll: true, replace: true });

    const problems = (counts.error ?? 0) + (counts.critical ?? 0) + (counts.alert ?? 0) + (counts.emergency ?? 0);

    return (
        <div className="flex flex-col gap-5">
            <Head title="Logs · Console" />
            <header className="flex flex-col gap-1">
                <h1 className="text-large-title text-fg">Logs</h1>
                <p className="text-callout text-fg-2">
                    Last 24 h: {counts.info ?? 0} info · {counts.warning ?? 0} warnings ·{" "}
                    <span className={problems > 0 ? "font-semibold text-danger" : undefined}>{problems} errors</span>
                </p>
            </header>

            <div className="flex flex-col gap-3 rounded-lg border border-separator bg-surface p-3 lg:flex-row lg:items-center">
                <Segments label="Level" options={LEVELS} value={filters.level} onChange={(level) => visit({ level })} suffix="+" />
                <Segments label="Time" options={PERIODS} value={filters.period} onChange={(period) => visit({ period })} />
                {channels.length > 1 && (
                    <select
                        aria-label="Channel"
                        value={filters.channel ?? ""}
                        onChange={(event) => visit({ channel: event.target.value || null })}
                        className="h-9 rounded-lg border border-separator bg-surface px-2.5 text-footnote text-fg"
                    >
                        <option value="">All channels</option>
                        {channels.map((channel) => (
                            <option key={channel} value={channel}>
                                {channel}
                            </option>
                        ))}
                    </select>
                )}
                <SearchField value={filters.q ?? ""} onSearch={(q) => visit({ q: q || null })} placeholder="Search messages" className="lg:ml-auto lg:w-72" />
            </div>

            {filters.request && (
                <div className="flex items-center gap-2 rounded-lg bg-accent-soft px-3 py-2 text-footnote text-accent">
                    <span>
                        Showing one request: <span className="font-mono">{filters.request}</span>
                    </span>
                    <button type="button" onClick={() => visit({ request: null })} className="ml-auto flex items-center gap-1 font-semibold" aria-label="Show all requests">
                        <X className="size-4" /> Clear
                    </button>
                </div>
            )}

            <Panel title={plural(logs.total, "line")}>
                {logs.data.length === 0 ? (
                    <p className="text-callout text-fg-3">No log lines match. Lines at info level and above are kept for 14 days.</p>
                ) : (
                    <ul className="-mx-4 divide-y divide-separator border-y border-separator sm:-mx-5">
                        {logs.data.map((line) => (
                            <LogRow key={line.id} line={line} onRequest={(request) => visit({ request })} />
                        ))}
                    </ul>
                )}
                <Pager page={logs} />
            </Panel>
        </div>
    );
}

function LogRow({ line, onRequest }: { line: LogLine; onRequest: (requestId: string) => void }) {
    const [open, setOpen] = useState(false);
    const hasDetails = line.context !== null || line.request !== null;

    return (
        <li className={cn(open && "bg-surface-2/50")}>
            <button
                type="button"
                onClick={() => hasDetails && setOpen((value) => !value)}
                aria-expanded={hasDetails ? open : undefined}
                className={cn("flex w-full items-start gap-3 px-4 py-2.5 text-left sm:px-5", hasDetails && "hover:bg-surface-2/60")}
            >
                <span className="w-28 shrink-0 pt-0.5 font-mono text-caption text-fg-3" title={line.ago}>
                    {line.at}
                </span>
                <span className="w-20 shrink-0">
                    <Pill tone={levelTone(line.level)}>{line.level}</Pill>
                </span>
                <span className="min-w-0 flex-1">
                    <span className={cn("block font-mono text-footnote break-words text-fg", !open && "line-clamp-2")}>{line.message}</span>
                    <span className="block text-caption text-fg-3">
                        {line.channel}
                        {line.shopId !== null && ` · shop #${line.shopId}`}
                        {line.userId !== null && ` · user #${line.userId}`}
                    </span>
                </span>
                {hasDetails && <ChevronRight className={cn("mt-0.5 size-4 shrink-0 text-fg-3 transition-transform duration-150", open && "rotate-90")} aria-hidden="true" />}
            </button>
            {open && (
                <div className="flex flex-col gap-2 px-4 pb-3 sm:pl-[15.25rem]">
                    {line.request && <p className="font-mono text-caption break-all text-fg-2">{line.request}</p>}
                    {line.requestId && (
                        <button type="button" onClick={() => onRequest(line.requestId as string)} className="self-start text-caption font-semibold text-accent hover:opacity-80">
                            All lines of this request →
                        </button>
                    )}
                    {line.context && (
                        <pre className="scroll-area max-h-80 overflow-auto rounded-lg bg-surface-2 p-3 font-mono text-caption leading-relaxed text-fg-2">{JSON.stringify(line.context, null, 2)}</pre>
                    )}
                    {line.shopId !== null && (
                        <Link href={route("admin.shops.show", line.shopId)} className="self-start text-caption font-semibold text-accent hover:opacity-80">
                            Open shop #{line.shopId} →
                        </Link>
                    )}
                </div>
            )}
        </li>
    );
}

function Segments<T extends string>({ label, options, value, onChange, suffix = "" }: { label: string; options: { value: T; label: string }[]; value: T; onChange: (value: T) => void; suffix?: string }) {
    return (
        <div role="radiogroup" aria-label={label} className="flex h-9 shrink-0 rounded-lg bg-surface-2 p-0.5">
            {options.map((option) => (
                <button
                    key={option.value}
                    type="button"
                    role="radio"
                    aria-checked={value === option.value}
                    onClick={() => onChange(option.value)}
                    className={cn(
                        "rounded-md px-2.5 text-footnote font-medium transition-colors duration-100",
                        value === option.value ? "bg-surface font-semibold text-fg shadow-[0_1px_2px_rgb(0_0_0/0.08)]" : "text-fg-2 hover:text-fg",
                    )}
                >
                    {option.label}
                    {value === option.value && suffix}
                </button>
            ))}
        </div>
    );
}
