import { router } from "@inertiajs/react";
import { Building2, Check, MessagesSquare, Package, Plus, Users, Wallet } from "lucide-react";
import { useState } from "react";
import { PageHeader } from "@/Components/PageHeader";
import { UsageMeter, type AiUsage } from "@/Components/plan/UsageMeter";
import { Button } from "@/Components/ui/Button";
import { Group, Row } from "@/Components/ui/Group";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { formatGel } from "@/lib/money";

type Period = "monthly" | "yearly";

interface PlanOffer {
    id: string;
    name: string;
    pitch: string;
    /** Tetri per month. */
    monthly: number;
    /** Tetri per month without the sale; null when the plan is not on sale. */
    regular: number | null;
    /** Tetri for a year paid at once. */
    yearly: number;
    aiChats: number;
    popular: boolean;
}

interface Props {
    current: { plan: string; period: Period; isCustom: boolean };
    plans: PlanOffer[];
    usage: AiUsage & { topUps: number };
    topUp: { aiChats: number; price: number };
    customFrom: number;
    /** The sale behind the crossed-out prices; null when there is none. */
    sale: { label: string; endsOn: string | null } | null;
    freeMonths: number;
    /** Switching and top-ups work here (online payment is not connected yet). */
    selfServe: boolean;
}

/** What one plan costs for the chosen period, and the price it replaces (null when there is none). */
function priceOf(plan: PlanOffer, period: Period) {
    if (period === "yearly") {
        return { now: plan.yearly, was: (plan.regular ?? plan.monthly) * 12, perMonth: Math.round(plan.yearly / 12) };
    }

    return { now: plan.monthly, was: plan.regular, perMonth: plan.monthly };
}

/**
 * The plan, the way a settings screen changes one: pick from a short list, then one button says what will happen.
 * Every plan has the whole app; they differ in how many chats the AI assistant answers each month.
 */
export default function PlanSettings({ current, plans, usage, topUp, customFrom, sale, freeMonths, selfServe }: Props) {
    const t = useT();
    const locale = useLocale();
    const [period, setPeriod] = useState<Period>(current.period);
    const [selected, setSelected] = useState(current.isCustom ? (plans.find((plan) => plan.popular)?.id ?? plans[0].id) : current.plan);
    const [processing, setProcessing] = useState(false);

    const currentPlan = plans.find((plan) => plan.id === current.plan);
    const chosen = plans.find((plan) => plan.id === selected) ?? plans[0];
    const chosenPrice = priceOf(chosen, period);
    const isUnchanged = !current.isCustom && chosen.id === current.plan && period === current.period;

    const switchPlan = () =>
        router.put(
            route("settings.plan.update"),
            { plan: chosen.id, period },
            { preserveScroll: true, onStart: () => setProcessing(true), onFinish: () => setProcessing(false) },
        );

    return (
        <div className="mx-auto w-full max-w-5xl">
            <PageHeader back={{ href: route("more"), label: t("More") }} title={t("Plan")} />

            {/* Phones: your plan, then the plans, then the rest. Wide screens: the plans on the left, the rest beside them. */}
            <div className="grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)] lg:items-start lg:gap-x-10">
                <section className="flex flex-col gap-4 rounded-3xl bg-surface p-5 shadow-card sm:p-6 lg:col-start-2 lg:row-start-1">
                        <div className="flex flex-col gap-0.5">
                            <span className="text-footnote font-semibold text-fg-2">{t("Your plan")}</span>
                            <div className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                                <h2 className="text-title text-fg">{current.isCustom ? t("Custom") : currentPlan?.name}</h2>
                                {currentPlan && !current.isCustom && (
                                    <span className="text-callout text-fg-2 tabular-nums">
                                        {current.period === "yearly"
                                            ? t(":price a year", { price: formatGel(currentPlan.yearly, locale) })
                                            : t(":price a month", { price: formatGel(currentPlan.monthly, locale) })}
                                    </span>
                                )}
                            </div>
                        </div>
                        <UsageMeter usage={usage} />
                        {usage.topUps > 0 && <p className="px-1 text-footnote text-fg-3">{t("Includes :count extra AI chats added this month.", { count: usage.topUps })}</p>}
                </section>


                {/* The plans. */}
                <section className="flex flex-col gap-4 lg:col-start-1 lg:row-span-2 lg:row-start-1" aria-labelledby="plans-heading">
                    <div className="flex flex-col gap-3 px-1 sm:flex-row sm:items-center sm:justify-between">
                        <h2 id="plans-heading" className="text-headline text-fg">
                            {t("Choose a plan")}
                        </h2>
                        <SegmentedControl<Period>
                            label={t("Billing period")}
                            value={period}
                            onChange={setPeriod}
                            options={[
                                { value: "monthly", label: t("Monthly") },
                                { value: "yearly", label: t("Yearly") },
                            ]}
                            className="h-10 w-full sm:w-60 [&>button]:text-callout"
                        />
                    </div>

                    <div role="radiogroup" aria-labelledby="plans-heading" className="overflow-hidden rounded-3xl bg-surface shadow-card [&>*+*]:border-t [&>*+*]:border-separator">
                        {plans.map((plan) => (
                            <PlanRow
                                key={plan.id}
                                plan={plan}
                                period={period}
                                isSelected={plan.id === selected}
                                isCurrent={!current.isCustom && plan.id === current.plan}
                                onSelect={() => setSelected(plan.id)}
                            />
                        ))}
                    </div>

                    <p className="px-1 text-footnote text-fg-3">
                        {[
                            sale ? `${sale.label}: ${sale.endsOn ? t("Sale prices until :date.", { date: sale.endsOn }) : t("Sale prices for shops that join now.")}` : null,
                            t("Pay for a year: :count months free", { count: freeMonths }) + ".",
                        ]
                            .filter(Boolean)
                            .join(" ")}
                    </p>

                    {/* One button that says exactly what happens. */}
                    <div className="flex flex-col gap-2 pt-1">
                        <Button
                            variant={isUnchanged ? "secondary" : "primary"}
                            size="lg"
                            fullWidth
                            disabled={isUnchanged || !selfServe}
                            loading={processing}
                            onClick={switchPlan}
                            icon={isUnchanged ? <Check className="size-5" /> : undefined}
                        >
                            {isUnchanged ? t("Your plan") : !selfServe ? t("Coming soon") : t("Switch to :plan", { plan: chosen.name })}
                        </Button>
                        <p className="text-center text-footnote text-fg-3 tabular-nums">
                            {!selfServe
                                ? t("Prices in lari. Online payment is coming soon: until then your plan stays as it is.")
                                : isUnchanged
                                  ? t("Prices in lari. Change your plan any time.")
                                  : period === "yearly"
                                    ? t(":price a year", { price: formatGel(chosenPrice.now, locale) }) + " · " + t("Works out at :price a month", { price: formatGel(chosenPrice.perMonth, locale, { whole: true }) })
                                    : t(":price a month", { price: formatGel(chosenPrice.now, locale) }) + " · " + t("Change your plan any time.")}
                        </p>
                    </div>
                </section>

                <aside className="flex flex-col gap-8 lg:col-start-2 lg:row-start-2">
                    <Group title={t("Every plan includes")}>
                        <Row icon={<Package />} iconTint="bg-[#ff9f0a]" label={t("Orders, products and stock")} />
                        <Row icon={<MessagesSquare />} iconTint="bg-[#7088b0]" label={t("Instagram and Facebook chats in one inbox")} />
                        <Row icon={<Wallet />} iconTint="bg-[#34c759]" label={t("Finances and expenses")} />
                        <Row icon={<Users />} iconTint="bg-[#30b0c7]" label={t("Your team with their own access")} />
                    </Group>

                    <Group title={t("More AI chats")}>
                        <Row
                            icon={<Plus />}
                            iconTint="bg-accent"
                            label={t("+:count AI chats", { count: topUp.aiChats })}
                            detail={t("For this month only. For a busy month without changing your plan.")}
                            trailing={<TopUpButton price={topUp.price} selfServe={selfServe} />}
                        />
                        <Row
                            icon={<Building2 />}
                            iconTint="bg-[#8e8e93]"
                            label={t("Bigger shop?")}
                            detail={t("From :price a month. Write to us.", { price: formatGel(customFrom, locale, { whole: true }) })}
                        />
                    </Group>
                </aside>
            </div>
        </div>
    );
}

/**
 * One plan in the list: a radio, its name and AI chats, and its price with the price it replaces.
 * Highlights on press and selects instantly; only the radio's dot animates.
 */
function PlanRow({ plan, period, isSelected, isCurrent, onSelect }: { plan: PlanOffer; period: Period; isSelected: boolean; isCurrent: boolean; onSelect: () => void }) {
    const t = useT();
    const locale = useLocale();
    const price = priceOf(plan, period);

    return (
        <button
            type="button"
            role="radio"
            aria-checked={isSelected}
            onClick={onSelect}
            className={cn(
                "flex w-full items-center gap-4 px-5 py-4 text-left transition-colors duration-100 sm:px-6",
                isSelected ? "bg-accent-soft" : "hover:bg-surface-2/60 active:bg-surface-2",
            )}
        >
            <span
                className={cn("flex size-5.5 shrink-0 items-center justify-center rounded-full border-2 transition-colors duration-150", isSelected ? "border-accent" : "border-separator")}
                aria-hidden="true"
            >
                <span
                    className={cn(
                        "size-2.5 rounded-full bg-accent transition-[transform,opacity] duration-150 ease-out motion-reduce:transition-none",
                        isSelected ? "scale-100 opacity-100" : "scale-60 opacity-0",
                    )}
                />
            </span>

            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
                    <span className="text-headline text-fg">{plan.name}</span>
                    {isCurrent ? (
                        <span className="text-footnote font-semibold text-success">{t("Your plan")}</span>
                    ) : (
                        plan.popular && <span className="text-footnote font-semibold text-accent">{t("Most popular")}</span>
                    )}
                </span>
                <span className="text-footnote text-fg-2 tabular-nums">{t(":count AI chats a month", { count: plan.aiChats.toLocaleString("en").replace(/,/g, " ") })}</span>
            </span>

            <span className="flex shrink-0 flex-col items-end gap-0.5 text-right">
                <span className="text-headline whitespace-nowrap text-fg tabular-nums">{formatGel(price.now, locale)}</span>
                <span className="flex items-baseline gap-1.5 text-footnote whitespace-nowrap tabular-nums">
                    {price.was !== null && price.was > price.now && <s className="text-fg-3">{formatGel(price.was, locale)}</s>}
                    <span className="text-fg-3">{period === "yearly" ? t("a year") : t("a month")}</span>
                </span>
            </span>
        </button>
    );
}

function TopUpButton({ price, selfServe }: { price: number; selfServe: boolean }) {
    const t = useT();
    const locale = useLocale();
    const [processing, setProcessing] = useState(false);

    const add = () => router.post(route("settings.plan.top-up"), {}, { preserveScroll: true, onStart: () => setProcessing(true), onFinish: () => setProcessing(false) });

    return (
        <Button variant="secondary" size="sm" disabled={!selfServe} loading={processing} onClick={add} className="shrink-0 tabular-nums">
            {selfServe ? formatGel(price, locale) : t("Coming soon")}
        </Button>
    );
}
