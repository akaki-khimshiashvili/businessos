import { Head, Link, router } from "@inertiajs/react";
import { Pager, Panel, Pill, StatTile, Table, type Paginated } from "@/Components/admin/shared";
import { SearchField } from "@/Components/SearchField";
import { cn } from "@/lib/cn";

interface SecurityEvent {
    id: number;
    type: string;
    worrying: boolean;
    identifier: string | null;
    user: { name: string; email: string } | null;
    shopId: number | null;
    ip: string | null;
    device: string | null;
    meta: Record<string, unknown> | null;
    at: string;
}

interface Props {
    events: Paginated<SecurityEvent>;
    filters: { type: string | null; q: string | null; problems: boolean };
    types: string[];
    last24h: { signIns: number; failed: number; locked: number };
}

const label = (type: string) => type.replace(/_/g, " ").replace(/^\w/, (letter) => letter.toUpperCase());

/**
 * The security log: sign-ins to shops and the console, failed passwords and codes, locked accounts, password resets
 * and invites. "Only problems" shows what may need a look.
 */
export default function AdminSecurity({ events, filters, types, last24h }: Props) {
    const visit = (next: Partial<Props["filters"]>) => router.get(route("admin.security"), { ...filters, ...next }, { preserveState: true, preserveScroll: true, replace: true });

    return (
        <div className="flex flex-col gap-5">
            <Head title="Security · Console" />
            <header className="flex flex-col gap-1">
                <h1 className="text-large-title text-fg">Security</h1>
                <p className="text-callout text-fg-2">Who signed in, and every failed or blocked attempt.</p>
            </header>

            <div className="grid grid-cols-3 gap-3 sm:gap-4">
                <StatTile label="Sign-ins, 24 h" value={last24h.signIns} />
                <StatTile label="Failed attempts, 24 h" value={last24h.failed} tone={last24h.failed > 20 ? "warning" : undefined} />
                <StatTile label="Locked accounts, 24 h" value={last24h.locked} tone={last24h.locked > 0 ? "warning" : undefined} />
            </div>

            <div className="flex flex-col gap-3 rounded-xl border border-separator bg-surface p-3 lg:flex-row lg:items-center">
                <button
                    type="button"
                    aria-pressed={filters.problems}
                    onClick={() => visit({ problems: !filters.problems })}
                    className={cn("h-9 rounded-lg px-3 text-footnote font-semibold", filters.problems ? "bg-fg text-canvas" : "border border-separator text-fg-2 hover:text-fg")}
                >
                    Only problems
                </button>
                <select aria-label="Event" value={filters.type ?? ""} onChange={(event) => visit({ type: event.target.value || null })} className="h-9 rounded-lg border border-separator bg-surface px-2.5 text-footnote text-fg">
                    <option value="">All events</option>
                    {types.map((type) => (
                        <option key={type} value={type}>
                            {label(type)}
                        </option>
                    ))}
                </select>
                <SearchField value={filters.q ?? ""} onSearch={(q) => visit({ q: q || null })} placeholder="Email, phone or IP" className="lg:ml-auto lg:w-72" />
            </div>

            <Panel title="Events">
                <Table head={["When", "Event", "Account", "Shop", "IP", "Device"]} empty={events.data.length === 0 ? "No events match." : undefined}>
                    {events.data.map((event) => (
                        <tr key={event.id}>
                            <td className="font-mono text-caption whitespace-nowrap text-fg-3">{event.at}</td>
                            <td>
                                <Pill tone={event.worrying ? "warning" : event.type.includes("succeeded") || event.type === "registered" ? "success" : "neutral"}>{label(event.type)}</Pill>
                                {event.meta && Object.keys(event.meta).length > 0 && (
                                    <p className="mt-1 text-caption text-fg-3">
                                        {Object.entries(event.meta)
                                            .map(([key, value]) => `${key}: ${String(value)}`)
                                            .join(" · ")}
                                    </p>
                                )}
                            </td>
                            <td className="text-fg-2">
                                <p className="max-w-56 truncate">{event.user?.email ?? event.identifier ?? "—"}</p>
                            </td>
                            <td>
                                {event.shopId !== null ? (
                                    <Link href={route("admin.shops.show", event.shopId)} className="text-accent hover:opacity-80">
                                        #{event.shopId}
                                    </Link>
                                ) : (
                                    <span className="text-fg-3">—</span>
                                )}
                            </td>
                            <td className="font-mono text-caption text-fg-2">{event.ip ?? "—"}</td>
                            <td>
                                <p className="max-w-64 truncate text-caption text-fg-3" title={event.device ?? undefined}>
                                    {event.device ?? "—"}
                                </p>
                            </td>
                        </tr>
                    ))}
                </Table>
                <Pager page={events} />
            </Panel>
        </div>
    );
}
