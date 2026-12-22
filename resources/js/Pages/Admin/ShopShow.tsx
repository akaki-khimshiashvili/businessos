import { Head, Link, useForm } from "@inertiajs/react";
import { ChevronLeft } from "lucide-react";
import type { FormEvent } from "react";
import { describePayment, money, PaymentPill, Panel, Pill, StatTile, SubscriptionPill, Table, type PaymentRow } from "@/Components/admin/shared";
import { Button } from "@/Components/ui/Button";
import { TextField } from "@/Components/ui/TextField";
import type { ShopRow } from "./Overview";

interface Props {
    shop: ShopRow & {
        phone: string | null;
        address: string | null;
        type: string;
        aiReplies: boolean;
        aiReplyCredits: number;
        customAiReplies: number | null;
        planId: string;
    };
    /** Plans whose price is agreed (clinics); empty for everyone else. */
    agreedPlans: { id: string; name: string; doctors: number | null }[];
    members: { name: string; email: string; role: string; verified: boolean }[];
    counts: Record<"products" | "customers" | "orders" | "chat_conversations" | "expenses", number>;
    channels: { provider: string; name: string; status: string; lastError: string | null; demo: boolean }[];
    payments: PaymentRow[];
    monthlyOrders: Record<string, number>;
}

/**
 * One shop: billing, usage, team, connected accounts and payments, plus the two support actions (free days, AI replies).
 */
export default function AdminShopShow({ shop, members, counts, channels, payments, monthlyOrders, agreedPlans }: Props) {
    return (
        <div className="flex flex-col gap-6">
            <Head title={`${shop.name} · Console`} />
            <header className="flex flex-col gap-2">
                <Link href={route("admin.shops.index")} className="flex w-fit items-center gap-1 text-callout font-medium text-accent hover:opacity-80">
                    <ChevronLeft className="size-4.5" /> Shops
                </Link>
                <div className="flex flex-wrap items-center gap-3">
                    <h1 className="text-large-title text-fg">{shop.name}</h1>
                    <SubscriptionPill status={shop.status} cancelling={shop.cancelAtPeriodEnd} />
                </div>
                <p className="text-callout text-fg-2">
                    {[shop.city, shop.phone, shop.type, `joined ${shop.createdAt}`].filter(Boolean).join(" · ")}
                </p>
            </header>

            <div className="stat-strip grid-cols-2 lg:grid-cols-4">
                <StatTile label="Plan" value={shop.plan} detail={shop.mrr > 0 ? `${money(shop.mrr, shop.currency)} a month · ${shop.period}` : agreedPlans.length > 0 ? "Price by agreement" : "Not paying"} />
                <StatTile
                    label="Paid until"
                    value={shop.paidUntil ?? "—"}
                    tone={shop.status === "past_due" ? "warning" : shop.status === "expired" ? "danger" : undefined}
                    detail={shop.failedAttempts > 0 ? `${shop.failedAttempts} failed renewal attempts` : shop.pendingPlan ? `Moves to ${shop.pendingPlan} at renewal` : (shop.card ?? "No saved card")}
                />
                <StatTile label="AI replies this month" value={`${shop.aiRepliesUsed.toLocaleString("en")} / ${shop.aiRepliesAllowance.toLocaleString("en")}`} detail={`${shop.aiReplyCredits.toLocaleString("en")} extra · assistant ${shop.aiReplies ? "on" : "off"}`} />
                <StatTile label="Orders" value={shop.orders} detail={`${shop.orders30d} in 30 days · last ${shop.lastOrderAt ?? "never"}`} />
            </div>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <Panel title="Support actions">
                    {agreedPlans.length > 0 ? (
                        <AgreedPlanForm plans={agreedPlans} current={shop.planId} action={route("admin.shops.extend", shop.id)} />
                    ) : (
                        <AddForm label="Give free days" unit="days" field="days" max={366} action={route("admin.shops.extend", shop.id)} hint="Extends the paid period (starts one on the current plan if the shop never paid)." />
                    )}
                    <AddForm label="Give AI replies" unit="replies" field="replies" max={200000} action={route("admin.shops.credits", shop.id)} hint="Extra replies never expire." />
                </Panel>

                <Panel title="Usage">
                    <dl className="grid grid-cols-2 gap-x-4 gap-y-3">
                        {(
                            [
                                ["Products", counts.products],
                                ["Customers", counts.customers],
                                ["Orders", counts.orders],
                                ["Chats", counts.chat_conversations],
                                ["Expenses", counts.expenses],
                            ] as const
                        ).map(([label, value]) => (
                            <div key={label}>
                                <dt className="text-footnote text-fg-3">{label}</dt>
                                <dd className="text-headline text-fg tabular-nums">{value.toLocaleString("en")}</dd>
                            </div>
                        ))}
                    </dl>
                    {Object.keys(monthlyOrders).length > 0 && (
                        <div className="flex flex-col gap-1.5 border-t border-separator pt-3">
                            <span className="text-footnote font-semibold text-fg-2">Orders per month</span>
                            {Object.entries(monthlyOrders).map(([month, total]) => (
                                <span key={month} className="flex justify-between text-callout tabular-nums">
                                    <span className="text-fg-2">{month}</span>
                                    <span className="text-fg">{total}</span>
                                </span>
                            ))}
                        </div>
                    )}
                </Panel>

                <Panel title="Team and accounts">
                    <ul className="flex flex-col gap-2.5">
                        {members.map((member) => (
                            <li key={member.email} className="flex items-center gap-2">
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-callout text-fg">{member.name}</p>
                                    <p className="truncate text-footnote text-fg-3">{member.email}</p>
                                </div>
                                {!member.verified && <Pill tone="warning">Unverified</Pill>}
                                <Pill tone={member.role === "owner" ? "accent" : "neutral"}>{member.role}</Pill>
                            </li>
                        ))}
                    </ul>
                    <div className="flex flex-col gap-2.5 border-t border-separator pt-3">
                        {channels.length === 0 && <p className="text-callout text-fg-3">No connected Instagram or Facebook accounts.</p>}
                        {channels.map((channel) => (
                            <div key={`${channel.provider}-${channel.name}`} className="flex items-start gap-2">
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-callout text-fg capitalize">
                                        {channel.provider} · {channel.name}
                                    </p>
                                    {channel.lastError && <p className="text-footnote text-danger">{channel.lastError}</p>}
                                </div>
                                {channel.demo && <Pill tone="neutral">Demo</Pill>}
                                <Pill tone={channel.status === "active" ? "success" : "danger"}>{channel.status}</Pill>
                            </div>
                        ))}
                    </div>
                </Panel>
            </div>

            <Panel title="Payments">
                <Table head={["Date", "What", "Amount", "Status", "Card", "Flitt order"]} empty={payments.length === 0 ? "This shop has not paid anything yet." : undefined}>
                    {payments.map((payment) => (
                        <tr key={payment.id}>
                            <td className="text-fg-2 tabular-nums">{payment.createdAt}</td>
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
            </Panel>
        </div>
    );
}

/** For a price agreed outside the app: the plan size and how many days are paid. */
function AgreedPlanForm({ plans, current, action }: { plans: Props["agreedPlans"]; current: string; action: string }) {
    const form = useForm({ plan: current, days: "" });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(action, { preserveScroll: true, onSuccess: () => form.setData("days", "") });
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-2">
            <label className="flex flex-col gap-1.5 text-footnote font-semibold text-fg-2">
                Agreed plan
                <select value={form.data.plan} onChange={(event) => form.setData("plan", event.target.value)} className="h-11 rounded-xl border border-separator bg-surface px-3 text-callout text-fg">
                    {plans.map((plan) => (
                        <option key={plan.id} value={plan.id}>
                            {plan.name} · {plan.doctors} {plan.doctors === 1 ? "doctor" : "doctors"}
                        </option>
                    ))}
                </select>
            </label>
            {form.errors.plan && <p className="text-footnote text-danger">{form.errors.plan}</p>}
            <div className="flex items-end gap-2">
                <TextField
                    label="Days paid or free"
                    type="number"
                    inputMode="numeric"
                    min={1}
                    max={366}
                    required
                    value={form.data.days}
                    onChange={(event) => form.setData("days", event.target.value)}
                    error={form.errors.days}
                    trailing={<span className="text-footnote text-fg-3">days</span>}
                    className="flex-1"
                />
                <Button type="submit" variant="secondary" loading={form.processing} disabled={form.data.days === ""}>
                    Add
                </Button>
            </div>
            <p className="text-footnote text-fg-3">Switches the clinic to this plan, ends its trial and extends the paid period. No card is charged.</p>
        </form>
    );
}

function AddForm({ label, unit, field, max, action, hint }: { label: string; unit: string; field: string; max: number; action: string; hint: string }) {
    const form = useForm<Record<string, string>>({ [field]: "" });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(action, { preserveScroll: true, onSuccess: () => form.reset() });
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-2">
            <div className="flex items-end gap-2">
                <TextField
                    label={label}
                    type="number"
                    inputMode="numeric"
                    min={1}
                    max={max}
                    required
                    value={form.data[field]}
                    onChange={(event) => form.setData(field, event.target.value)}
                    error={form.errors[field]}
                    trailing={<span className="text-footnote text-fg-3">{unit}</span>}
                    className="flex-1"
                />
                <Button type="submit" variant="secondary" loading={form.processing} disabled={form.data[field] === ""}>
                    Add
                </Button>
            </div>
            <p className="text-footnote text-fg-3">{hint}</p>
        </form>
    );
}
