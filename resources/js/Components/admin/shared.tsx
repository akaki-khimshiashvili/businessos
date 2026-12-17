import { Link } from "@inertiajs/react";
import { ChevronLeft, ChevronRight } from "lucide-react";
import { useState, type ReactNode } from "react";
import { cn } from "@/lib/cn";
import { formatMoney } from "@/lib/money";
import type { CurrencyCode } from "@/types/global";

/** Admin screens are for the operator only, in English: money formats the English way. */
export const money = (minor: number, currency: CurrencyCode, whole = false) => formatMoney(minor, "en", { whole, currency });

/** Amounts per currency (never added together). */
export type MoneyByCurrency = Partial<Record<CurrencyCode, number>>;

/** "1 200 ₾ · $300": one amount per currency, lari first; "0 ₾" when there is nothing. */
export function moneyTotals(totals: MoneyByCurrency, whole = false): string {
    const order: CurrencyCode[] = ["GEL", "USD", "EUR"];
    const parts = order.filter((currency) => (totals[currency] ?? 0) !== 0).map((currency) => money(totals[currency] ?? 0, currency, whole));

    return parts.length > 0 ? parts.join(" · ") : money(0, "GEL");
}

/** "1 shop", "2 shops". */
export function plural(count: number, one: string, many = `${one}s`): string {
    return `${count.toLocaleString("en")} ${count === 1 ? one : many}`;
}

export type HealthStatus = "ok" | "warn" | "fail" | "info";

export interface HealthCheck {
    key: string;
    label: string;
    status: HealthStatus;
    detail: string;
    hint: string | null;
}

export interface PaymentRow {
    id: number;
    orderId: string;
    shop: { id: number; name: string } | null;
    kind: "subscription" | "renewal" | "top_up" | "card";
    plan: string | null;
    period: string | null;
    aiReplies: number | null;
    amount: number;
    currency: CurrencyCode;
    status: "pending" | "processing" | "approved" | "declined" | "expired" | "reversed";
    card: string | null;
    failureReason: string | null;
    createdAt: string;
}

export interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
}

/** A bento tile: a label, one big number, and a quiet line under it. */
export function StatTile({ label, value, detail, tone, className }: { label: string; value: ReactNode; detail?: ReactNode; tone?: "danger" | "warning" | "success"; className?: string }) {
    return (
        <div className={cn("flex flex-col gap-1 rounded-lg border border-separator bg-surface p-4", className)}>
            <span className="text-caption font-semibold tracking-wide text-fg-3 uppercase">{label}</span>
            <span
                className={cn(
                    "text-[1.375rem] leading-7 font-semibold tracking-[-0.015em] tabular-nums",
                    tone === "danger" ? "text-danger" : tone === "warning" ? "text-warning" : tone === "success" ? "text-success" : "text-fg",
                )}
            >
                {value}
            </span>
            {detail && <span className="text-footnote text-fg-3 tabular-nums">{detail}</span>}
        </div>
    );
}

/** A panel with a heading, for lists and charts. */
export function Panel({ title, trailing, children, className }: { title: string; trailing?: ReactNode; children: ReactNode; className?: string }) {
    return (
        <section className={cn("flex flex-col gap-4 rounded-lg border border-separator bg-surface p-4 sm:p-5", className)}>
            <div className="flex items-center justify-between gap-3">
                <h2 className="text-callout font-semibold text-fg">{title}</h2>
                {trailing}
            </div>
            {children}
        </section>
    );
}

const pillTones = {
    success: "bg-success-soft text-success",
    warning: "bg-warning-soft text-warning",
    danger: "bg-danger-soft text-danger",
    neutral: "bg-surface-2 text-fg-2",
    accent: "bg-accent-soft text-accent",
} as const;

/** A status word on a soft color: color always comes with a word, never alone. */
export function Pill({ tone, children }: { tone: keyof typeof pillTones; children: ReactNode }) {
    return <span className={cn("inline-flex h-5.5 shrink-0 items-center gap-1 rounded-md px-2 text-caption font-semibold whitespace-nowrap", pillTones[tone])}>{children}</span>;
}

const subscriptionStatus: Record<string, { label: string; tone: keyof typeof pillTones }> = {
    active: { label: "Active", tone: "success" },
    past_due: { label: "Past due", tone: "warning" },
    expired: { label: "Expired", tone: "danger" },
    none: { label: "Not paying", tone: "neutral" },
};

export function SubscriptionPill({ status, cancelling = false }: { status: string; cancelling?: boolean }) {
    if (cancelling && status !== "expired") {
        return <Pill tone="warning">Cancelling</Pill>;
    }

    const known = subscriptionStatus[status] ?? subscriptionStatus.none;

    return <Pill tone={known.tone}>{known.label}</Pill>;
}

const paymentStatus: Record<PaymentRow["status"], { label: string; tone: keyof typeof pillTones }> = {
    pending: { label: "Pending", tone: "neutral" },
    processing: { label: "Processing", tone: "accent" },
    approved: { label: "Paid", tone: "success" },
    declined: { label: "Declined", tone: "danger" },
    expired: { label: "Abandoned", tone: "neutral" },
    reversed: { label: "Refunded", tone: "warning" },
};

export function PaymentPill({ status }: { status: PaymentRow["status"] }) {
    return <Pill tone={paymentStatus[status].tone}>{paymentStatus[status].label}</Pill>;
}

const healthTones: Record<HealthStatus, { label: string; tone: keyof typeof pillTones; dot: string }> = {
    ok: { label: "OK", tone: "success", dot: "bg-success" },
    warn: { label: "Check", tone: "warning", dot: "bg-warning" },
    fail: { label: "Down", tone: "danger", dot: "bg-danger" },
    info: { label: "Info", tone: "neutral", dot: "bg-fg-3" },
};

export function HealthPill({ status }: { status: HealthStatus }) {
    return (
        <Pill tone={healthTones[status].tone}>
            <span className={cn("size-1.5 rounded-full", healthTones[status].dot)} aria-hidden="true" />
            {healthTones[status].label}
        </Pill>
    );
}

export function describePayment(payment: PaymentRow): string {
    if (payment.kind === "top_up") {
        return `+${(payment.aiReplies ?? 0).toLocaleString("en")} AI replies`;
    }

    if (payment.kind === "card") {
        return "Card saved";
    }

    return `${payment.plan ?? "Plan"} · ${payment.period ?? "monthly"}${payment.kind === "renewal" ? " · renewal" : ""}`;
}

/** Previous / next, with "page x of y". */
export function Pager({ page }: { page: Paginated<unknown> }) {
    if (page.last_page <= 1) {
        return null;
    }

    const arrow = "flex size-8 items-center justify-center rounded-lg border border-separator bg-surface text-fg transition-colors duration-100 hover:bg-surface-3 aria-disabled:pointer-events-none aria-disabled:opacity-40";

    return (
        <nav className="flex items-center justify-end gap-3" aria-label="Pages">
            <span className="text-footnote text-fg-3 tabular-nums">
                Page {page.current_page} of {page.last_page} · {page.total} total
            </span>
            <Link href={page.prev_page_url ?? "#"} preserveScroll aria-disabled={page.prev_page_url === null} className={arrow} aria-label="Previous page">
                <ChevronLeft className="size-4.5" />
            </Link>
            <Link href={page.next_page_url ?? "#"} preserveScroll aria-disabled={page.next_page_url === null} className={arrow} aria-label="Next page">
                <ChevronRight className="size-4.5" />
            </Link>
        </nav>
    );
}

/**
 * A single-series column chart: thin bars from the baseline, a hover readout above the plot (no legend: the panel
 * title names the series). Every bar's hit target is its whole column, taller than the bar.
 */
export function Columns<T>({
    data,
    value,
    label,
    format,
    tone = "accent",
    ariaLabel,
    height = 120,
}: {
    data: T[];
    value: (item: T) => number;
    label: (item: T) => string;
    format: (item: T) => string;
    tone?: "accent" | "danger";
    ariaLabel: string;
    height?: number;
}) {
    const [active, setActive] = useState<number | null>(null);
    const max = Math.max(1, ...data.map(value));
    const shown = active !== null ? data[active] : null;

    return (
        <figure className="flex flex-col gap-2">
            <figcaption className="h-5 text-footnote text-fg-2 tabular-nums" aria-live="polite">
                {shown ? `${label(shown)} · ${format(shown)}` : <span className="text-fg-3">Hover a bar for its value</span>}
            </figcaption>
            <div className="flex items-end gap-0.5 border-b border-separator" style={{ height }} role="img" aria-label={ariaLabel} onPointerLeave={() => setActive(null)}>
                {data.map((item, index) => {
                    const amount = value(item);

                    return (
                        <div key={index} className="flex h-full min-w-0 flex-1 items-end" onPointerEnter={() => setActive(index)}>
                            <div
                                className={cn(
                                    "w-full rounded-t-[4px] transition-opacity duration-100",
                                    tone === "danger" ? "bg-danger" : "bg-accent",
                                    active !== null && active !== index && "opacity-45",
                                )}
                                style={{ height: amount > 0 ? `${Math.max(3, (amount / max) * 100)}%` : 0 }}
                            />
                        </div>
                    );
                })}
            </div>
            <div className="flex justify-between text-caption text-fg-3 tabular-nums" aria-hidden="true">
                <span>{data.length > 0 ? label(data[0]) : ""}</span>
                <span>{data.length > 0 ? label(data[data.length - 1]) : ""}</span>
            </div>
        </figure>
    );
}

/** A dense list table that scrolls sideways on phones instead of squashing. */
export function Table({ head, children, empty }: { head: string[]; children: ReactNode; empty?: string }) {
    return (
        <div className="scroll-area -mx-4 overflow-x-auto sm:-mx-5">
            <table className="w-full min-w-[720px] text-left text-footnote">
                <thead>
                    <tr className="text-footnote text-fg-3">
                        {head.map((cell, index) => (
                            <th key={cell} scope="col" className={cn("px-3 pb-2 text-caption font-semibold tracking-wide uppercase", index === 0 && "pl-4 sm:pl-5")}>
                                {cell}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="[&>tr]:border-t [&>tr]:border-separator [&_td]:px-3 [&_td]:py-2.5 [&_td:first-child]:pl-4 sm:[&_td:first-child]:pl-5">{children}</tbody>
            </table>
            {empty && <p className="px-4 py-8 text-center text-callout text-fg-3 sm:px-5">{empty}</p>}
        </div>
    );
}
