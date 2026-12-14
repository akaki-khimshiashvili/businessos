import { Head, Link, router } from "@inertiajs/react";
import { describePayment, money, moneyTotals, type MoneyByCurrency, Pager, plural, Panel, PaymentPill, StatTile, Table, type Paginated, type PaymentRow } from "@/Components/admin/shared";
import { SearchField } from "@/Components/SearchField";
import { cn } from "@/lib/cn";

interface Props {
    payments: Paginated<PaymentRow>;
    filters: { status: PaymentRow["status"] | null; q: string | null };
    totals: { approved: MoneyByCurrency; approvedCount: number; failedCount: number };
}

/**
 * Every Flitt payment, newest first: what it was for, whether it went through, and why not.
 */
export default function AdminPayments({ payments, filters, totals }: Props) {
    const visit = (next: Partial<Props["filters"]>) =>
        router.get(route("admin.payments.index"), { ...filters, ...next }, { preserveState: true, preserveScroll: true, replace: true });

    const chips: { value: Props["filters"]["status"]; label: string }[] = [
        { value: null, label: "All" },
        { value: "approved", label: "Paid" },
        { value: "declined", label: "Declined" },
        { value: "pending", label: "Pending" },
        { value: "expired", label: "Abandoned" },
        { value: "reversed", label: "Refunded" },
    ];

    return (
        <div className="flex flex-col gap-6">
            <Head title="Payments · Console" />
            <header className="flex flex-col gap-1">
                <h1 className="text-large-title text-fg">Payments</h1>
                <p className="text-callout text-fg-2">Plans, renewals and AI reply top-ups paid through Flitt.</p>
            </header>

            <div className="stat-strip grid-cols-2 lg:grid-cols-3">
                <StatTile label="Collected, all time" value={moneyTotals(totals.approved, true)} detail={`${totals.approvedCount} payments`} />
                <StatTile label="Failed" value={totals.failedCount} tone={totals.failedCount > 0 ? "warning" : undefined} detail="Declined or abandoned" />
            </div>

            <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                <div className="flex flex-wrap gap-2" role="group" aria-label="Status">
                    {chips.map((chip) => (
                        <button
                            key={chip.label}
                            type="button"
                            aria-pressed={filters.status === chip.value}
                            onClick={() => visit({ status: chip.value })}
                            className={cn(
                                "h-8 rounded-lg px-3 text-footnote font-semibold transition-colors duration-100",
                                filters.status === chip.value ? "bg-fg text-canvas" : "border border-separator bg-surface text-fg-2 hover:text-fg",
                            )}
                        >
                            {chip.label}
                        </button>
                    ))}
                </div>
                <SearchField value={filters.q ?? ""} onSearch={(q) => visit({ q: q || null })} placeholder="Shop or order id" className="lg:w-80" />
            </div>

            <Panel title={plural(payments.total, "payment")}>
                <Table head={["Date", "Shop", "What", "Amount", "Status", "Card", "Flitt order"]} empty={payments.data.length === 0 ? "No payments match." : undefined}>
                    {payments.data.map((payment) => (
                        <tr key={payment.id}>
                            <td className="text-fg-2 tabular-nums">{payment.createdAt}</td>
                            <td>
                                {payment.shop ? (
                                    <Link href={route("admin.shops.show", payment.shop.id)} className="font-semibold text-fg hover:opacity-80">
                                        {payment.shop.name}
                                    </Link>
                                ) : (
                                    <span className="text-fg-3">Deleted shop</span>
                                )}
                            </td>
                            <td className="text-fg">{describePayment(payment)}</td>
                            <td className="text-fg tabular-nums">{money(payment.amount, payment.currency)}</td>
                            <td>
                                <PaymentPill status={payment.status} />
                                {payment.failureReason && <p className="mt-1 max-w-64 text-footnote text-fg-3">{payment.failureReason}</p>}
                            </td>
                            <td className="text-fg-2 tabular-nums">{payment.card ?? "—"}</td>
                            <td className="font-mono text-footnote text-fg-3">{payment.orderId}</td>
                        </tr>
                    ))}
                </Table>
                <Pager page={payments} />
            </Panel>
        </div>
    );
}
