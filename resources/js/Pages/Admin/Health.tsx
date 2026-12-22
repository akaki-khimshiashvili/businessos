import { Head, Link, router } from "@inertiajs/react";
import { Check, ChevronRight, RotateCw } from "lucide-react";
import { useState } from "react";
import { Columns, HealthPill, Panel, Pill, StatTile, type HealthCheck, type HealthStatus } from "@/Components/admin/shared";
import { Button } from "@/Components/ui/Button";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { cn } from "@/lib/cn";

interface TrafficPoint {
    hour: string;
    requests: number;
    errors: number;
    slow: number;
    avgMs: number;
    maxMs: number;
}

interface ErrorGroup {
    id: number;
    exception: string;
    exceptionClass: string;
    message: string;
    place: string | null;
    url: string | null;
    method: string | null;
    occurrences: number;
    firstSeen: string;
    lastSeen: string;
    resolved: boolean;
}

interface Props {
    overall: HealthStatus;
    checks: HealthCheck[];
    traffic: {
        series: TrafficPoint[];
        totals: { requests: number; errors: number; clientErrors: number; slow: number; avgMs: number; maxMs: number; errorRate: number };
    };
    /** The AI assistant's bookings across all shops: numbers only. */
    assistantBookings: { days: number; booked: number; cancelledSoon: number; rate: number; soonHours: number };
    showResolved: boolean;
    errors: ErrorGroup[];
    failedJobs: { uuid: string; queue: string; job: string; error: string; failedAt: string }[];
}

type TrafficView = "requests" | "speed" | "errors";

/**
 * Website health: is every part running, how fast and reliable the site was over the last day, and what broke.
 * Each problem says what to do about it.
 */
export default function AdminHealth({ overall, checks, traffic, assistantBookings, showResolved, errors, failedJobs }: Props) {
    const [view, setView] = useState<TrafficView>("requests");
    const [refreshing, setRefreshing] = useState(false);
    const totals = traffic.totals;

    const refresh = () => router.reload({ onStart: () => setRefreshing(true), onFinish: () => setRefreshing(false) });

    return (
        <div className="flex flex-col gap-6">
            <Head title="Health · Console" />
            <header className="flex flex-wrap items-end justify-between gap-3">
                <div className="flex flex-col gap-1">
                    <div className="flex items-center gap-3">
                        <h1 className="text-large-title text-fg">Health</h1>
                        <HealthPill status={overall} />
                    </div>
                    <p className="text-callout text-fg-2">The parts BusinessOS needs, the last 24 hours of traffic, and errors to fix.</p>
                </div>
                <Button variant="secondary" size="sm" onClick={refresh} loading={refreshing} icon={<RotateCw className="size-4" />}>
                    Check again
                </Button>
            </header>

            <ul className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                {checks.map((check) => (
                    <li
                        key={check.key}
                        className={cn(
                            "flex flex-col gap-1.5 rounded-lg border border-separator bg-surface p-4",
                            check.status === "fail" && "border-danger",
                        )}
                    >
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-callout font-semibold text-fg">{check.label}</span>
                            <HealthPill status={check.status} />
                        </div>
                        <span className="text-footnote text-fg-2">{check.detail}</span>
                        {check.hint && <span className="text-footnote text-fg-3">{check.hint}</span>}
                    </li>
                ))}
            </ul>

            <div className="stat-strip grid-cols-2 lg:grid-cols-4">
                <StatTile label="Requests, 24 h" value={totals.requests.toLocaleString("en")} detail={`${totals.clientErrors} not found / refused`} />
                <StatTile label="Average response" value={`${totals.avgMs} ms`} tone={totals.avgMs > 800 ? "warning" : undefined} detail={`Slowest ${totals.maxMs.toLocaleString("en")} ms`} />
                <StatTile label="Server errors" value={totals.errors} tone={totals.errors > 0 ? "danger" : undefined} detail={`${totals.errorRate}% of requests`} />
                <StatTile label="Slow requests" value={totals.slow} tone={totals.slow > 0 ? "warning" : undefined} detail="Took over 1 second" />
            </div>

            <p className="text-footnote text-fg-2">
                Assistant bookings, last {assistantBookings.days} days: {assistantBookings.booked.toLocaleString("en")} booked, {assistantBookings.cancelledSoon.toLocaleString("en")} cancelled within {assistantBookings.soonHours} h ({assistantBookings.rate}%)
            </p>

            <Panel
                title="Last 24 hours"
                trailing={
                    <SegmentedControl<TrafficView>
                        label="Show"
                        value={view}
                        onChange={setView}
                        options={[
                            { value: "requests", label: "Requests" },
                            { value: "speed", label: "Speed" },
                            { value: "errors", label: "Errors" },
                        ]}
                        className="h-9 w-64 [&>button]:text-footnote"
                    />
                }
            >
                {view === "requests" && (
                    <Columns data={traffic.series} value={(point) => point.requests} label={(point) => point.hour} format={(point) => `${point.requests} requests`} ariaLabel="Requests per hour" />
                )}
                {view === "speed" && (
                    <Columns
                        data={traffic.series}
                        value={(point) => point.avgMs}
                        label={(point) => point.hour}
                        format={(point) => `${point.avgMs} ms average · slowest ${point.maxMs} ms · ${point.slow} slow`}
                        ariaLabel="Average response time per hour"
                    />
                )}
                {view === "errors" && (
                    <Columns
                        data={traffic.series}
                        value={(point) => point.errors}
                        label={(point) => point.hour}
                        format={(point) => `${point.errors} server errors of ${point.requests}`}
                        tone="danger"
                        ariaLabel="Server errors per hour"
                    />
                )}
            </Panel>

            <Panel
                title={showResolved ? "All errors" : "Open errors"}
                trailing={
                    <Link href={route("admin.health", showResolved ? {} : { resolved: 1 })} preserveScroll className="text-footnote font-semibold text-accent hover:opacity-80">
                        {showResolved ? "Hide resolved" : "Show resolved"}
                    </Link>
                }
            >
                {errors.length === 0 ? (
                    <p className="text-callout text-fg-3">No errors. When something breaks it appears here, grouped, with how often it happened.</p>
                ) : (
                    <ul className="flex flex-col divide-y divide-separator">
                        {errors.map((error) => (
                            <li key={error.id} className="flex items-start gap-3 py-3 first:pt-0 last:pb-0">
                                <Link href={route("admin.health.errors.show", error.id)} className="group min-w-0 flex-1">
                                    <p className="flex items-center gap-2 text-callout font-semibold text-fg">
                                        <span className="truncate">{error.exception}</span>
                                        <Pill tone={error.resolved ? "neutral" : "danger"}>{error.occurrences}×</Pill>
                                        <ChevronRight className="size-4 shrink-0 text-fg-3 transition-transform duration-150 group-hover:translate-x-0.5" />
                                    </p>
                                    <p className="line-clamp-2 text-footnote text-fg-2">{error.message}</p>
                                    <p className="truncate font-mono text-caption text-fg-3">
                                        {error.place} {error.url ? `· ${error.method ?? ""} ${error.url}` : ""}
                                    </p>
                                    <p className="text-caption text-fg-3">
                                        Last {error.lastSeen} · first {error.firstSeen}
                                    </p>
                                </Link>
                                <ResolveButton error={error} />
                            </li>
                        ))}
                    </ul>
                )}
            </Panel>

            <Panel title="Failed background jobs">
                {failedJobs.length === 0 ? (
                    <p className="text-callout text-fg-3">No failed jobs.</p>
                ) : (
                    <>
                        <ul className="flex flex-col divide-y divide-separator">
                            {failedJobs.map((job) => (
                                <li key={job.uuid} className="py-2.5 first:pt-0 last:pb-0">
                                    <p className="text-callout font-semibold text-fg">
                                        {job.job} <span className="font-normal text-fg-3">· {job.queue} · {job.failedAt}</span>
                                    </p>
                                    <p className="line-clamp-2 font-mono text-caption text-fg-2">{job.error}</p>
                                </li>
                            ))}
                        </ul>
                        <p className="text-footnote text-fg-3">
                            Retry after fixing the cause: <code className="font-mono">php artisan queue:retry all</code>
                        </p>
                    </>
                )}
            </Panel>
        </div>
    );
}

function ResolveButton({ error }: { error: ErrorGroup }) {
    const [processing, setProcessing] = useState(false);

    const toggle = () =>
        router.patch(
            route("admin.health.errors.resolve", error.id),
            { resolved: !error.resolved },
            { preserveScroll: true, onStart: () => setProcessing(true), onFinish: () => setProcessing(false) },
        );

    return (
        <Button variant="secondary" size="sm" loading={processing} onClick={toggle} icon={error.resolved ? undefined : <Check className="size-4" />}>
            {error.resolved ? "Reopen" : "Resolved"}
        </Button>
    );
}
