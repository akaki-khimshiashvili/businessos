import { Head, Link, router } from "@inertiajs/react";
import { money, Pager, plural, Panel, SubscriptionPill, Table, type Paginated } from "@/Components/admin/shared";
import { SearchField } from "@/Components/SearchField";
import { cn } from "@/lib/cn";
import type { ShopRow } from "./Overview";

type StatusFilter = "paying" | "past_due" | "expired" | "none" | null;

interface Props {
    shops: Paginated<ShopRow>;
    filters: { q: string | null; status: StatusFilter };
    counts: { all: number; paying: number; past_due: number; expired: number; none: number };
}

/**
 * Every shop with its owner, plan, payment state and how much it uses BusinessOS. Filter by payment state, search by
 * shop name, phone or a member's email.
 */
export default function AdminShops({ shops, filters, counts }: Props) {
    const visit = (next: Partial<Props["filters"]>) =>
        router.get(route("admin.shops.index"), { ...filters, ...next }, { preserveState: true, preserveScroll: true, replace: true });

    const chips: { value: StatusFilter; label: string; count: number }[] = [
        { value: null, label: "All", count: counts.all },
        { value: "paying", label: "Paying", count: counts.paying },
        { value: "past_due", label: "Past due", count: counts.past_due },
        { value: "expired", label: "Expired", count: counts.expired },
        { value: "none", label: "Never paid", count: counts.none },
    ];

    return (
        <div className="flex flex-col gap-6">
            <Head title="Shops · Console" />
            <header className="flex flex-col gap-1">
                <h1 className="text-large-title text-fg">Shops</h1>
                <p className="text-callout text-fg-2">Who uses BusinessOS, what they pay, and how active they are.</p>
            </header>

            <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                <div className="flex flex-wrap gap-2" role="group" aria-label="Payment state">
                    {chips.map((chip) => (
                        <button
                            key={chip.label}
                            type="button"
                            aria-pressed={filters.status === chip.value}
                            onClick={() => visit({ status: chip.value })}
                            className={cn(
                                "flex h-8 items-center gap-1.5 rounded-lg px-3 text-footnote font-semibold transition-colors duration-100",
                                filters.status === chip.value ? "bg-fg text-canvas" : "border border-separator bg-surface text-fg-2 hover:text-fg",
                            )}
                        >
                            {chip.label}
                            <span className="tabular-nums opacity-70">{chip.count}</span>
                        </button>
                    ))}
                </div>
                <SearchField value={filters.q ?? ""} onSearch={(q) => visit({ q: q || null })} placeholder="Shop, phone or email" className="lg:w-80" />
            </div>

            <Panel title={plural(shops.total, "shop")}>
                <Table head={["Shop", "Owner", "Plan", "Status", "Paid until", "Orders (30 d)", "AI replies this month", "Joined"]} empty={shops.data.length === 0 ? "No shops match." : undefined}>
                    {shops.data.map((shop) => (
                        <tr key={shop.id} className="cursor-pointer transition-colors duration-100 hover:bg-surface-2/60" onClick={() => router.visit(route("admin.shops.show", shop.id))}>
                            <td>
                                <Link href={route("admin.shops.show", shop.id)} className="font-semibold text-fg" onClick={(event) => event.stopPropagation()}>
                                    {shop.name}
                                </Link>
                                <p className="text-footnote text-fg-3">
                                    {shop.city ?? "—"} · {shop.members} {shop.members === 1 ? "member" : "members"}
                                </p>
                            </td>
                            <td className="text-fg-2">
                                <p className="max-w-56 truncate">{shop.owner?.email ?? "—"}</p>
                            </td>
                            <td>
                                <p className="text-fg">{shop.plan}</p>
                                <p className="text-footnote text-fg-3 tabular-nums">{shop.mrr > 0 ? `${money(shop.mrr, shop.currency)}/mo · ${shop.period}` : shop.period}</p>
                            </td>
                            <td>
                                <SubscriptionPill status={shop.status} cancelling={shop.cancelAtPeriodEnd} />
                            </td>
                            <td className="text-fg-2 tabular-nums">{shop.paidUntil ?? "—"}</td>
                            <td className="text-fg-2 tabular-nums">
                                {shop.orders30d} <span className="text-fg-3">/ {shop.orders}</span>
                            </td>
                            <td className="text-fg-2 tabular-nums">
                                {shop.aiRepliesUsed.toLocaleString("en")} <span className="text-fg-3">/ {shop.aiRepliesAllowance.toLocaleString("en")}</span>
                            </td>
                            <td className="text-fg-3 tabular-nums">{shop.createdAt}</td>
                        </tr>
                    ))}
                </Table>
                <Pager page={shops} />
            </Panel>
        </div>
    );
}
