import { Head, Link, router } from "@inertiajs/react";
import { BellRing, Check, Mail, Send, ShieldCheck } from "lucide-react";
import { useState } from "react";
import { Panel, Pill } from "@/Components/admin/shared";
import { Button } from "@/Components/ui/Button";
import { cn } from "@/lib/cn";

interface Alert {
    id: number;
    key: string;
    level: "warning" | "error" | "critical";
    title: string;
    body: string | null;
    context: Record<string, unknown> | null;
    shopId: number | null;
    occurrences: number;
    firstSeen: string;
    lastSeen: string;
    notified: boolean;
    resolved: boolean;
    resolvedBy: string | null;
    errorId: number | null;
}

interface Props {
    showResolved: boolean;
    alerts: Alert[];
    delivery: { emails: string[]; telegram: boolean; statusUrl: boolean };
}

const LEVEL_TONE = { critical: "danger", error: "danger", warning: "warning" } as const;

/**
 * Everything the operators were alerted about, worst first. Each alert says what broke and what to do; resolve it
 * once fixed (it comes back if the problem does). Health-check alerts close by themselves when the check passes.
 */
export default function AdminAlerts({ showResolved, alerts, delivery }: Props) {
    const [testing, setTesting] = useState(false);
    const open = alerts.filter((alert) => !alert.resolved);

    const sendTest = () => router.post(route("admin.alerts.test"), {}, { preserveScroll: true, onStart: () => setTesting(true), onFinish: () => setTesting(false) });

    return (
        <div className="flex flex-col gap-5">
            <Head title="Alerts · Console" />
            <header className="flex flex-wrap items-end justify-between gap-3">
                <div className="flex flex-col gap-1">
                    <h1 className="text-large-title text-fg">Alerts</h1>
                    <p className="text-callout text-fg-2">
                        {open.length === 0 ? "Nothing needs fixing right now." : `${open.length} open: worst first. Resolve each once it is fixed.`}
                    </p>
                </div>
                <Link href={route("admin.alerts", showResolved ? {} : { resolved: 1 })} preserveScroll className="text-footnote font-semibold text-accent hover:opacity-80">
                    {showResolved ? "Hide resolved" : "Show resolved"}
                </Link>
            </header>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_20rem] lg:items-start">
                <Panel title={showResolved ? "All alerts" : "Open alerts"}>
                    {alerts.length === 0 ? (
                        <div className="flex items-center gap-3 rounded-lg bg-success-soft px-4 py-3 text-callout text-success">
                            <ShieldCheck className="size-5 shrink-0" />
                            All clear. When something breaks you get an email{delivery.telegram ? " and a Telegram message" : ""}, and it shows up here.
                        </div>
                    ) : (
                        <ul className="-mx-4 divide-y divide-separator border-y border-separator sm:-mx-5">
                            {alerts.map((alert) => (
                                <AlertRow key={alert.id} alert={alert} />
                            ))}
                        </ul>
                    )}
                </Panel>

                <Panel title="Where alerts go">
                    <ul className="flex flex-col gap-3 text-footnote">
                        <li className="flex items-start gap-2.5">
                            <Mail className="mt-0.5 size-4 shrink-0 text-fg-3" />
                            <div className="min-w-0">
                                <p className="font-semibold text-fg">Email</p>
                                {delivery.emails.length === 0 ? (
                                    <p className="text-danger">No recipients: no admin users and no ALERT_EMAILS.</p>
                                ) : (
                                    delivery.emails.map((email) => (
                                        <p key={email} className="truncate text-fg-2">
                                            {email}
                                        </p>
                                    ))
                                )}
                            </div>
                        </li>
                        <li className="flex items-start gap-2.5">
                            <Send className="mt-0.5 size-4 shrink-0 text-fg-3" />
                            <div>
                                <p className="font-semibold text-fg">Telegram</p>
                                <p className="text-fg-2">{delivery.telegram ? "On" : "Off: set TELEGRAM_BOT_TOKEN and TELEGRAM_ALERT_CHAT_ID for instant phone alerts."}</p>
                            </div>
                        </li>
                        <li className="flex items-start gap-2.5">
                            <BellRing className="mt-0.5 size-4 shrink-0 text-fg-3" />
                            <div>
                                <p className="font-semibold text-fg">Outside monitor</p>
                                <p className="text-fg-2">
                                    {delivery.statusUrl
                                        ? "Status URL is on. Make sure an uptime monitor checks /status/<token>."
                                        : "Off: set HEALTH_STATUS_TOKEN. Needed to hear about the server or scheduler being down."}
                                </p>
                            </div>
                        </li>
                    </ul>
                    <Button variant="secondary" size="sm" onClick={sendTest} loading={testing} icon={<Send className="size-4" />}>
                        Send a test alert
                    </Button>
                </Panel>
            </div>
        </div>
    );
}

function AlertRow({ alert }: { alert: Alert }) {
    const [open, setOpen] = useState(false);
    const [processing, setProcessing] = useState(false);

    const resolve = () => router.patch(route("admin.alerts.resolve", alert.id), {}, { preserveScroll: true, onStart: () => setProcessing(true), onFinish: () => setProcessing(false) });

    return (
        <li className={cn("flex flex-col gap-2 px-4 py-3 sm:px-5", alert.resolved && "opacity-60")}>
            <div className="flex items-start gap-3">
                <Pill tone={alert.resolved ? "neutral" : LEVEL_TONE[alert.level]}>{alert.resolved ? "resolved" : alert.level}</Pill>
                <button type="button" onClick={() => setOpen((value) => !value)} className="min-w-0 flex-1 text-left" aria-expanded={open}>
                    <p className="text-callout font-semibold text-fg">{alert.title}</p>
                    <p className="text-caption text-fg-3">
                        {alert.occurrences > 1 ? `${alert.occurrences} times · ` : ""}last {alert.lastSeen} · first {alert.firstSeen}
                        {alert.resolvedBy && ` · resolved by ${alert.resolvedBy}`}
                    </p>
                </button>
                {!alert.resolved && (
                    <Button variant="secondary" size="sm" loading={processing} onClick={resolve} icon={<Check className="size-4" />}>
                        Resolved
                    </Button>
                )}
            </div>
            {open && (
                <div className="flex flex-col gap-2 sm:pl-[5.5rem]">
                    {alert.body && <p className="text-footnote whitespace-pre-wrap text-fg-2">{alert.body}</p>}
                    {alert.context && <pre className="scroll-area max-h-60 overflow-auto rounded-lg bg-surface-2 p-3 font-mono text-caption text-fg-2">{JSON.stringify(alert.context, null, 2)}</pre>}
                    <div className="flex flex-wrap gap-3 text-caption font-semibold">
                        {alert.errorId !== null && (
                            <Link href={route("admin.health.errors.show", alert.errorId)} className="text-accent hover:opacity-80">
                                Error details →
                            </Link>
                        )}
                        {alert.shopId !== null && (
                            <Link href={route("admin.shops.show", alert.shopId)} className="text-accent hover:opacity-80">
                                Open shop #{alert.shopId} →
                            </Link>
                        )}
                        <Link href={route("admin.logs", { q: alert.title.slice(0, 60), period: "7d", level: "warning" })} className="text-accent hover:opacity-80">
                            Related logs →
                        </Link>
                    </div>
                </div>
            )}
        </li>
    );
}
