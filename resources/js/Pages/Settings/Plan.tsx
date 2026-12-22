import { Link, router } from "@inertiajs/react";
import { Briefcase, Building2, CalendarClock, Check, ChevronRight, CircleAlert, CircleCheck, CreditCard, Crown, Flame, Gift, Lock, PauseCircle, Plus, Receipt, Rocket, Sprout, Undo2 } from "lucide-react";
import { createContext, useContext, useEffect, useRef, useState, type ReactNode } from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { PlanIncludes } from "@/Components/plan/PlanIncludes";
import type { AiUsage } from "@/Components/plan/UsageMeter";
import { Button, LinkButton } from "@/Components/ui/Button";
import { Group, Row } from "@/Components/ui/Group";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { Sheet } from "@/Components/ui/Sheet";
import { Spinner } from "@/Components/ui/Spinner";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { useHasBookings, useIsResponder } from "@/lib/shop";
import { formatMoney } from "@/lib/money";
import { formatCount } from "@/lib/count";
import type { CurrencyCode } from "@/types/global";

const CURRENCY_NAMES: Record<CurrencyCode, string> = { GEL: "Georgian lari", USD: "US dollar", EUR: "Euro" };

/** The currency every price on this page is in: the subscription's, else the shop's (it can differ from the shop's money elsewhere). */
const BillingCurrency = createContext<CurrencyCode>("GEL");

function useMoney() {
    const locale = useLocale();
    const currency = useContext(BillingCurrency);

    return (minor: number, options: { whole?: boolean } = {}) => formatMoney(minor, locale, { ...options, currency });
}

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
    aiReplies: number;
    /** People besides the owner who may join the team; null: no limit. */
    teamSeats: number | null;
    /** Bookable doctors on a clinic plan; null on shop plans. */
    doctorSeats: number | null;
    /** AI ads advice a month. */
    aiAdvice: number;
    /** Products for sale at once; null on clinic plans (no limit). */
    productLimit: number | null;
    popular: boolean;
    /**
     * How it can be bought while a paid plan runs: "now" (starts today), "queue" (the last days of the current plan:
     * starts when it ends), or "locked" (AI replies are left: it can be bought from opensOn, or once they run out).
     */
    change: { mode: "now" | "queue" | "locked"; opensOn: string | null };
    /** No listed price: it is agreed with us. */
    byAgreement: boolean;
}

/** The free trial: running, or ended without a plan. Null once a plan is bought. */
interface Trial {
    plan: string;
    planId: string;
    endsOn: string;
    daysLeft: number;
    ended: boolean;
    /** The phone number already had a trial: this shop started without one. */
    repeat: boolean;
    aiReplies: number;
}

interface Props {
    /** What every price on the page is in. */
    currency: CurrencyCode;
    current: { plan: string; period: Period; isCustom: boolean };
    trial: Trial | null;
    plans: PlanOffer[];
    usage: AiUsage;
    topUp: { aiReplies: number; price: number };
    /** The sale behind the crossed-out prices; null when there is none. */
    sale: { label: string; endsOn: string | null } | null;
    freeMonths: number;
    /** Switching and top-ups work here: through Flitt, or for free on local machines. */
    selfServe: boolean;
    /** Clinics: the price is agreed with us, so nothing is listed or bought here. */
    byAgreement: boolean;
    /** "flitt": pay at Flitt's checkout; "free": local machines switch for free; "off": coming soon. */
    billing: { mode: "flitt" | "free" | "off"; testMode: boolean };
    subscription: Subscription | null;
    /** The card renewals are charged to; null when none is saved. */
    card: SavedCard | null;
    /** The last payment while it can still be refunded, or the refund already on its way. */
    refund: Refund | null;
    /** The payment the owner just came back from. */
    returnedPayment: { status: "pending" | "processing" | "approved" | "declined" | "expired" | "reversed"; kind: "subscription" | "renewal" | "top_up" | "card" } | null;
    payments: { id: number; description: string; amount: number; currency: CurrencyCode; paidOn: string | null; card: string | null; refunded: boolean }[];
}

interface SavedCard {
    brand: string | null;
    lastFour: string | null;
}

interface Refund {
    processing: boolean;
    paymentId: number;
    description: string;
    kind: "subscription" | "renewal" | "top_up";
    amount: number;
    currency: CurrencyCode;
    /** Date and time the offer ends, in the shop's timezone. */
    until: string;
}

/** A saved card as it is named everywhere: "Visa •••• 1111". */
function cardLabel(card: SavedCard): string {
    return [card.brand, card.lastFour && `•••• ${card.lastFour}`].filter(Boolean).join(" ");
}

interface Subscription {
    status: "active" | "past_due" | "expired";
    plan: string;
    period: Period;
    endsOn: string;
    /** When this run of the plan began; null for plans bought before that was recorded. */
    startedOn: string | null;
    /** When pendingPlan takes over, if an early renewal has already paid for it. */
    switchOn: string | null;
    /** When the card is charged for the next period (3 days before endsOn). */
    renewsOn: string;
    /** False once the period ended unpaid: the AI assistant is off until a payment goes through. */
    aiActive: boolean;
    cancelAtPeriodEnd: boolean;
    pendingPlan: string | null;
    pendingPlanId: string | null;
    pendingPeriod: Period | null;
    /** The paid plan's name. */
    planName: string;
    /** Tetri the next renewal charges. */
    renewalAmount: number;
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
 * Every plan has the whole app; they differ in how many replies the AI assistant sends each month.
 */
export default function PlanSettings(props: Props) {
    return (
        <BillingCurrency.Provider value={props.currency}>
            <PlanSettingsPage {...props} />
        </BillingCurrency.Provider>
    );
}

function PlanSettingsPage({ current, trial, plans, usage, topUp, sale, freeMonths, selfServe, billing, subscription, card, refund, returnedPayment, payments, currency, byAgreement }: Props) {
    const t = useT();
    const locale = useLocale();
    const money = useMoney();
    const isClinic = useHasBookings();
    const isResponder = useIsResponder();
    const [period, setPeriod] = useState<Period>(current.period);
    const [processing, setProcessing] = useState<string | null>(null);

    const currentPlan = plans.find((plan) => plan.id === current.plan);
    // On the free trial nothing is bought yet: every plan, the trial's one too, can be purchased.
    const hasBoughtPlan = trial === null;
    const viaFlitt = billing.mode === "flitt";
    const paidUp = subscription !== null && subscription.status === "active";

    // A plan chosen while a paid one runs: the sheet says what happens before anything is paid.
    const [confirming, setConfirming] = useState<PlanOffer | null>(null);
    const hasPaidPlan = viaFlitt && paidUp;

    /** What a plan's button says, and whether it can be pressed. */
    const actionFor = (plan: PlanOffer) => {
        const isCurrentChoice = hasBoughtPlan && !current.isCustom && plan.id === current.plan && period === current.period;
        // Through Flitt the plan only counts as yours once it is paid; a planned change is undone by picking the plan again.
        const isUnchanged = viaFlitt ? isCurrentChoice && paidUp && subscription.pendingPlan === null : isCurrentChoice;
        const keepsCurrent = hasPaidPlan && isCurrentChoice && subscription.pendingPlan !== null;
        const isQueued = hasPaidPlan && subscription.pendingPlanId === plan.id && subscription.pendingPeriod === period;

        const label = isUnchanged
            ? t("Active")
            : isQueued
              ? t("Starts :date", { date: subscription?.endsOn ?? "" })
              : !selfServe
                ? t("Coming soon")
                : keepsCurrent
                  ? t("Stay on :plan", { plan: plan.name })
                  : t("Purchase");

        return { label, isUnchanged, isQueued, keepsCurrent, disabled: isUnchanged || isQueued || !selfServe };
    };

    const switchPlan = (plan: PlanOffer) =>
        router.put(
            route("settings.plan.update"),
            { plan: plan.id, period },
            {
                preserveScroll: true,
                onStart: () => setProcessing(plan.id),
                onFinish: () => setProcessing(null),
                onSuccess: () => setConfirming(null),
            },
        );

    /** "Purchase": straight to payment, unless a paid plan is running; then the sheet explains first. */
    const choose = (plan: PlanOffer, keepsCurrent: boolean) => {
        if (hasPaidPlan && !keepsCurrent) {
            setConfirming(plan);

            return;
        }

        switchPlan(plan);
    };

    return (
        <Page>
            <PageHeader back={{ href: route("more"), label: t("More") }} title={t("Plan")} />

            {returnedPayment && <ReturnedPayment key={returnedPayment.status} payment={returnedPayment} />}

            {/* Where the shop stands now, extra replies and payments: first, above the plans to choose from. */}
            <div className="mb-10 grid grid-cols-1 gap-8 lg:grid-cols-2 lg:items-start lg:gap-x-10">
                <section className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6">
                    <div className="flex flex-col gap-0.5">
                        <span className="text-footnote font-semibold text-fg-2">{t("Your plan")}</span>
                        <div className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                            <h2 className="text-title text-fg">
                                {trial ? (trial.ended ? t("No plan yet") : t(":plan free trial", { plan: trial.plan })) : current.isCustom ? t("Custom") : currentPlan?.name}
                            </h2>
                            {currentPlan && !byAgreement && !current.isCustom && !trial && (
                                <span className="text-callout text-fg-2 tabular-nums">
                                    {current.period === "yearly"
                                        ? t(":price a year", { price: money(currentPlan.yearly) })
                                        : t(":price a month", { price: money(currentPlan.monthly) })}
                                </span>
                            )}
                        </div>
                    </div>
                    {trial && <TrialStatus trial={trial} byAgreement={byAgreement} />}
                    {!trial?.ended && (
                        <Link href={route("settings.ai")} className="hit-area inline-flex items-center gap-0.5 self-start text-callout font-semibold text-accent hover:text-accent-hover">
                            {t("AI replies and limits")}
                            <ChevronRight className="size-4" aria-hidden="true" />
                        </Link>
                    )}
                    {subscription && <SubscriptionStatus subscription={subscription} card={card} byAgreement={byAgreement} />}
                </section>

                <aside className="flex flex-col gap-8">
                    {viaFlitt && !byAgreement && <PaymentCard card={card} />}
                    {refund && <RefundOffer refund={refund} />}

                    <Group>
                        <Row
                            icon={<Building2 />}
                            iconTint="bg-[#8e8e93]"
                            label={byAgreement ? t("Talk to us about your price") : t("For custom plans, contact us")}
                            href={route("support.index")}
                        />
                    </Group>

                    {payments.length > 0 && (
                        <Group title={t("Payment history")}>
                            {payments.map((payment) => (
                                <Row
                                    key={payment.id}
                                    icon={<Receipt />}
                                    iconTint="bg-[#34c759]"
                                    label={payment.description}
                                    detail={[payment.paidOn, payment.card, payment.refunded && t("Refunded")].filter(Boolean).join(" · ")}
                                    value={<span className={cn("tabular-nums", payment.refunded && "line-through")}>{formatMoney(payment.amount, locale, { currency: payment.currency })}</span>}
                                />
                            ))}
                        </Group>
                    )}
                </aside>
            </div>

            {/* The plans, as cards side by side: each says who it is for, its price, and everything it includes. */}
            <section className="flex flex-col gap-5" aria-label={t("Choose a plan")}>
                <div className="flex flex-col gap-3 px-1 sm:flex-row sm:items-end sm:justify-between">
                    <div className="flex min-w-0 flex-col gap-1">
                        <p className="text-callout text-pretty text-fg-2">{isResponder ? t("Every plan has the whole app and an AI that answers your customers. Bigger plans fit a bigger team and have more AI replies.") : isClinic ? t("Every plan has the whole app and an AI that answers your patients. Bigger plans fit more doctors and staff and have more AI replies.") : t("Every plan has the whole app and AI that sorts your chats. Bigger plans answer more buyers and fit a bigger team.")}</p>
                    </div>
                    {!byAgreement && <SegmentedControl<Period>
                        label={t("Billing period")}
                        value={period}
                        onChange={setPeriod}
                        options={[
                            { value: "monthly", label: t("Monthly") },
                            { value: "yearly", label: t("Yearly") },
                        ]}
                        className="h-10 w-full shrink-0 sm:w-60 [&>button]:text-callout"
                    />}
                </div>

                {/* The cards: stacked, then side by side (shops have three plans; clinics have four, two by two before one row,
                    never three and one). Each card spans four rows of this grid (header, price, features, button) through
                    subgrid, so the prices, lists and buttons of cards side by side line up even when a name, pitch or badge
                    takes more lines. pt-3 leaves room for the "Most popular" flag on the top edge. */}
                <div className={cn("grid grid-cols-1 gap-x-4 gap-y-8 pt-3 lg:gap-x-5", plans.length === 3 ? "lg:grid-cols-3" : "md:grid-cols-2 2xl:grid-cols-4")}>
                    {plans.map((plan, index) => {
                        const action = actionFor(plan);

                        return (
                            <PlanCard
                                key={plan.id}
                                plan={plan}
                                previous={index > 0 ? plans[index - 1] : null}
                                period={period}
                                isCurrent={hasBoughtPlan && !current.isCustom && plan.id === current.plan}
                                isTrial={trial !== null && !trial.ended && plan.id === trial.planId}
                                startsOn={action.isQueued ? (subscription?.endsOn ?? null) : null}
                                action={
                                    plan.byAgreement ? (
                                        <LinkButton href={route("support.index")} variant={plan.popular ? "primary" : "secondary"} size="lg" className="w-full">
                                            {t("Talk to us")}
                                        </LinkButton>
                                    ) : (
                                    <Button
                                        variant={plan.popular && !action.isUnchanged ? "primary" : "secondary"}
                                        size="lg"
                                        fullWidth
                                        disabled={action.disabled}
                                        loading={processing === plan.id}
                                        onClick={() => choose(plan, action.keepsCurrent)}
                                        icon={action.isUnchanged ? <Check className="size-5" /> : action.isQueued ? <CalendarClock className="size-5" /> : undefined}
                                        className="tabular-nums"
                                    >
                                        {action.label}
                                    </Button>
                                    )
                                }
                            />
                        );
                    })}
                </div>

                {confirming && subscription && (
                    <ChangePlanSheet
                        plan={confirming}
                        period={period}
                        subscription={subscription}
                        card={card}
                        usage={usage}
                        topUp={topUp}
                        processing={processing === confirming.id}
                        onConfirm={() => switchPlan(confirming)}
                        onClose={() => setConfirming(null)}
                    />
                )}

                <div className="flex flex-col gap-2 px-1">
                    {byAgreement ? (
                        <p className="text-footnote text-pretty text-fg-3">{t("The price is agreed with you. Write to us and we will set up your plan.")}</p>
                    ) : (
                    <p className="text-footnote text-pretty text-fg-3">
                        {[
                            !selfServe ? t("Prices in :currency. Online payment is coming soon: until then your plan stays as it is.", { currency: t(CURRENCY_NAMES[currency]) }) : t("Prices in :currency. Change your plan any time.", { currency: t(CURRENCY_NAMES[currency]) }),
                            sale ? `${sale.label}: ${sale.endsOn ? t("Sale prices until :date.", { date: sale.endsOn }) : t("Sale prices for shops that join now.")}` : null,
                            t("Pay for a year: :count months free", { count: freeMonths }) + ".",
                        ]
                            .filter(Boolean)
                            .join(" ")}
                    </p>
                    )}
                    {viaFlitt && !byAgreement && (
                        <p className="flex items-start gap-1.5 text-footnote text-fg-3">
                            <Lock className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                            {t("Secure card payment by Flitt. Your card is saved for renewals; cancel any time.")}
                        </p>
                    )}
                    {selfServe && !byAgreement && (
                        <p className="flex items-start gap-1.5 text-footnote text-fg-3">
                            <Undo2 className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                            {t("You can get the full amount of your last payment back within 24 hours of paying, right here. After that, payments are not refunded.")}
                        </p>
                    )}
                    {billing.testMode && !byAgreement && (
                        <p className="rounded-xl bg-warning-soft px-4 py-3 text-footnote text-warning">
                            {t("Test mode: no real money moves. Pay with card 4444 5555 1111 6666, any date and CVV.")}
                        </p>
                    )}
                </div>
            </section>

            {/* Every plan has the whole app: what it does, listed once under the cards. */}
            <div className="mt-10">
                <PlanIncludes />
            </div>
        </Page>
    );
}

/** A plan's look: its icon. Bigger plans get bolder ones. */
const PLAN_ICONS: Record<string, typeof Sprout> = {
    start: Rocket,
    business: Briefcase,
    pro: Crown,
    clinic_solo: Sprout,
    clinic_practice: Rocket,
    clinic_team: Briefcase,
    clinic_center: Crown,
    appointments_solo: Sprout,
    appointments_team: Rocket,
    appointments_studio: Briefcase,
    appointments_network: Crown,
    responder_start: Sprout,
    responder_standard: Rocket,
    responder_plus: Briefcase,
};

/** One line of what a plan includes; "lead" lines are the ones that set it apart. */
interface Feature {
    text: string;
    lead?: boolean;
}

/**
 * What a plan includes, built up plan by plan: the first lists the whole app, each next one says "Everything in X, plus"
 * and what it adds, so the step between two plans reads at a glance.
 */
function useFeatures(plan: PlanOffer, previous: PlanOffer | null): { intro: string | null; features: Feature[] } {
    const t = useT();
    const isClinic = useHasBookings();
    const isResponder = useIsResponder();
    const team = (lead: boolean): Feature => ({
        text: plan.teamSeats === null ? t("Unlimited team members") : t("Up to :count team members", { count: plan.teamSeats }),
        lead,
    });

    // An AI responder plan grows by AI replies and team seats; it has no products, doctors or ads advice.
    if (isResponder) {
        const features: Feature[] = [{ text: t(":count AI replies a month", { count: formatCount(plan.aiReplies) }), lead: true }];

        if (previous === null) {
            features.push({ text: t("AI answers customers in seconds, day and night") }, { text: t("AI reply suggestions in every chat") });
        }

        if (previous === null || previous.teamSeats !== plan.teamSeats) {
            features.push(team(previous !== null));
        }

        return { intro: previous ? t("Everything in :plan, plus:", { plan: previous.name }) : null, features };
    }

    // A clinic plan grows by doctors and staff; it has no ads advice.
    if (isClinic) {
        const features: Feature[] = [
            { text: t(":count AI replies a month", { count: formatCount(plan.aiReplies) }), lead: true },
            { text: plan.doctorSeats === 1 ? t("1 doctor") : t("Up to :count doctors", { count: plan.doctorSeats ?? 0 }), lead: true },
            { text: plan.teamSeats === null ? t("Unlimited staff members") : t("Up to :count staff members", { count: plan.teamSeats }) },
        ];

        if (previous === null) {
            features.push({ text: t("AI answers patients in seconds, day and night") }, { text: t("AI reply suggestions in every chat") });
        }

        return { intro: previous ? t("Everything in :plan, plus:", { plan: previous.name }) : null, features };
    }

    const features: Feature[] = [
        { text: t(":count AI replies a month", { count: formatCount(plan.aiReplies) }), lead: true },
    ];

    // The first plan says what the AI replies are; bigger plans only add replies.
    if (previous === null) {
        features.push({ text: t("AI answers buyers in seconds, day and night") }, { text: t("AI reply suggestions in every chat") });
    }

    // Products and the team grow with the plan: a card names them when they differ from the plan before it.
    if (plan.productLimit !== null && (previous === null || previous.productLimit !== plan.productLimit)) {
        features.push({ text: t("Up to :count products for sale", { count: formatCount(plan.productLimit) }), lead: previous !== null });
    }
    if (previous === null || previous.teamSeats !== plan.teamSeats) {
        features.push(team(previous !== null));
    }

    return { intro: previous ? t("Everything in :plan, plus:", { plan: previous.name }) : null, features };
}

/**
 * One plan as a card: icon, name, who it is for, the price, then everything it includes and one button that says
 * exactly what happens. The most popular plan is outlined and lifted so it is the one the eye lands on.
 */
function PlanCard({
    plan,
    previous,
    period,
    isCurrent,
    isTrial = false,
    startsOn,
    action,
}: {
    plan: PlanOffer;
    previous: PlanOffer | null;
    period: Period;
    isCurrent: boolean;
    /** The plan the shop is trying for free. */
    isTrial?: boolean;
    startsOn: string | null;
    action: ReactNode;
}) {
    const t = useT();
    const money = useMoney();
    const price = priceOf(plan, period);
    const { intro, features } = useFeatures(plan, previous);
    const Icon = PLAN_ICONS[plan.id] ?? Sprout;

    return (
        <article
            aria-label={plan.name}
            className={cn(
                // Hover: the card rises 2px and its shadow deepens, easing in and out both ways (Tailwind moves it with the `translate` property, so that is what transitions).
                "group relative row-span-4 grid grid-rows-subgrid gap-y-4 rounded-xl bg-surface p-5 shadow-card sm:p-6",
                "transition-[translate,box-shadow] duration-500 ease-[cubic-bezier(0.37,0,0.63,1)] hover:-translate-y-0.5 hover:shadow-raised motion-reduce:hover:translate-y-0",
                plan.popular && "shadow-raised ring-2 ring-accent",
                isCurrent && !plan.popular && "ring-2 ring-success/60",
            )}
        >
            {/* "Most popular" sits on the card's top edge, centered, so it never crowds the name. */}
            {plan.popular && (
                <span className="absolute top-0 left-1/2 inline-flex -translate-x-1/2 -translate-y-1/2 items-center gap-1 rounded-full bg-accent px-3 py-1 text-footnote font-semibold whitespace-nowrap text-accent-fg shadow-card">
                    <Flame className="size-3.5" aria-hidden="true" />
                    {t("Most popular")}
                </span>
            )}

            {/* Icon, name and pitch; the shop's own badges (active, trial, starts on) on a line of their own under them. */}
            <div className="flex items-start gap-3.5">
                <span
                    className={cn(
                        "flex size-11 shrink-0 items-center justify-center rounded-xl",
                        "transition-[rotate,scale] duration-500 ease-[cubic-bezier(0.37,0,0.63,1)] group-hover:-rotate-2 group-hover:scale-[1.04] motion-reduce:group-hover:rotate-0 motion-reduce:group-hover:scale-100",
                        plan.popular ? "sheen bg-accent text-accent-fg" : "bg-surface-2 text-fg shadow-[inset_0_0_0_1px_var(--line)]",
                    )}
                    aria-hidden="true"
                >
                    <Icon className="size-5" />
                </span>
                <div className="flex min-w-0 flex-1 flex-col gap-1">
                    <h3 className="text-title text-fg">{plan.name}</h3>
                    <p className="text-footnote leading-relaxed text-pretty text-fg-3">{plan.pitch}</p>
                    {(isCurrent || isTrial || startsOn) && (
                        <div className="mt-1 flex flex-wrap items-center gap-1.5">
                            {isCurrent && (
                                <span className="inline-flex items-center gap-1 rounded-full bg-success-soft px-2.5 py-0.5 text-footnote font-semibold text-success">
                                    <Check className="size-3.5" aria-hidden="true" />
                                    {t("Active")}
                                </span>
                            )}
                            {isTrial && (
                                <span className="inline-flex items-center gap-1 rounded-full bg-accent-soft px-2.5 py-0.5 text-footnote font-semibold text-accent">
                                    <Gift className="size-3.5" aria-hidden="true" />
                                    {t("Free trial")}
                                </span>
                            )}
                            {startsOn && (
                                <span className="inline-flex items-center gap-1 rounded-full bg-accent-soft px-2.5 py-0.5 text-footnote font-semibold text-accent">
                                    <CalendarClock className="size-3.5" aria-hidden="true" />
                                    {t("Starts :date", { date: startsOn })}
                                </span>
                            )}
                        </div>
                    )}
                </div>
            </div>

            {/* The amount actually paid is the big number: a year's price when paying yearly, with the monthly cost under it. */}
            {plan.byAgreement ? (
                <div className="flex flex-col gap-1">
                    <span className="text-title text-fg">{t("Price by agreement")}</span>
                    <p className="text-footnote leading-relaxed text-fg-3">{t("We work it out with you")}</p>
                </div>
            ) : (
            <div className="flex flex-col gap-1">
                <div className="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
                    <span className="text-[clamp(1.875rem,1.6rem+1vw,2.375rem)] leading-none font-semibold tracking-tight text-fg tabular-nums">
                        {money(price.now)}
                    </span>
                    <span className="text-footnote text-fg-2">/ {period === "yearly" ? t("a year") : t("a month")}</span>
                </div>
                {/* The crossed-out price goes on this line, not beside the price, so every card's price row reads the same. */}
                <p className="text-footnote leading-relaxed text-fg-3 tabular-nums">
                    {period === "yearly" ? t("That is :price a month", { price: money(price.perMonth, { whole: true }) }) : t("Billed monthly, change any time")}
                    {price.was !== null && price.was > price.now && <s className="ml-2">{money(price.was)}</s>}
                </p>
            </div>
            )}

            <div className="flex flex-col gap-3 border-t border-separator pt-4">
                <p className="text-footnote leading-relaxed text-fg-2">{intro ?? t("What’s included:")}</p>
                <ul className="flex flex-col gap-2.5">
                    {features.map((feature) => (
                        <li
                            key={feature.text}
                            className={cn("flex items-start gap-2.5 text-footnote leading-relaxed text-pretty text-fg", feature.lead && "font-semibold")}
                        >
                            {/* The icon is pinned to the first line's height, so it stays level with the text when a line wraps. */}
                            <span className="flex h-[1.625em] shrink-0 items-center" aria-hidden="true">
                                <CircleCheck className="size-4 text-success" />
                            </span>
                            {feature.text}
                        </li>
                    ))}
                </ul>
            </div>

            {action}
        </article>
    );
}

/**
 * Buying a plan while a paid one runs: says plainly what happens before anything is paid.
 * - now: the new plan starts today with all its AI replies; the old plan's unused days become extra time.
 * - queue: the current plan keeps working with its replies; the new one starts when it ends and the card is charged then.
 * - locked: AI replies are left, so the next plan can be bought from a date (or once they run out); extra replies meanwhile.
 */
function ChangePlanSheet({
    plan,
    period,
    subscription,
    card,
    usage,
    topUp,
    processing,
    onConfirm,
    onClose,
}: {
    plan: PlanOffer;
    period: Period;
    subscription: Subscription;
    card: SavedCard | null;
    usage: AiUsage;
    topUp: { aiReplies: number; price: number };
    processing: boolean;
    onConfirm: () => void;
    onClose: () => void;
}) {
    const t = useT();
    const money = useMoney();
    const price = money(period === "yearly" ? plan.yearly : plan.monthly);
    const repliesLeft = Math.max(0, usage.allowance - usage.used) + usage.credits;
    const { mode, opensOn } = plan.change;

    const title =
        mode === "locked"
            ? t("You already have :plan", { plan: subscription.planName })
            : mode === "queue"
              ? t(":plan starts on :date", { plan: plan.name, date: subscription.endsOn })
              : t(":plan starts today", { plan: plan.name });

    return (
        <Sheet open onOpenChange={(open) => !open && onClose()} title={title}>
            <div className="flex flex-col gap-5">
                {mode === "locked" && (
                    <>
                        <p className="text-callout leading-relaxed text-fg-2">
                            {t("It is paid until :date, and :count AI replies are left this month. You can buy your next plan from :opens, or as soon as the AI replies run out.", {
                                date: subscription.endsOn,
                                count: formatCount(repliesLeft),
                                opens: opensOn ?? "",
                            })}
                        </p>
                        <div className="flex flex-col gap-2.5">
                            <Button variant="secondary" size="lg" fullWidth onClick={onClose}>
                                {t("OK")}
                            </Button>
                            {usage.allowance > 0 && (
                                <p className="text-center text-footnote text-fg-3">
                                    {t("Need more replies now? Add :count AI replies for :price on the AI assistant page.", { count: formatCount(topUp.aiReplies), price: money(topUp.price) })}
                                </p>
                            )}
                        </div>
                    </>
                )}

                {mode === "queue" && (
                    <>
                        <ul className="flex flex-col gap-3 text-callout leading-relaxed text-fg-2">
                            <li className="flex items-start gap-2.5">
                                <CircleCheck className="mt-1 size-4 shrink-0 text-success" aria-hidden="true" />
                                {t("Until then you keep :plan and its AI replies.", { plan: subscription.planName })}
                            </li>
                            <li className="flex items-start gap-2.5">
                                <CircleCheck className="mt-1 size-4 shrink-0 text-success" aria-hidden="true" />
                                {t("On :date :plan starts with :count new AI replies.", { date: subscription.endsOn, plan: plan.name, count: formatCount(plan.aiReplies) })}
                            </li>
                            <li className="flex items-start gap-2.5">
                                <CreditCard className="mt-1 size-4 shrink-0 text-fg-3" aria-hidden="true" />
                                {t("Nothing to pay now: your card :card is charged :price 3 days before that.", { card: card ? cardLabel(card) : "", price })}
                            </li>
                        </ul>
                        <Button size="lg" fullWidth loading={processing} onClick={onConfirm}>
                            {t("Confirm")}
                        </Button>
                    </>
                )}

                {mode === "now" && (
                    <>
                        <ul className="flex flex-col gap-3 text-callout leading-relaxed text-fg-2">
                            <li className="flex items-start gap-2.5">
                                <CircleCheck className="mt-1 size-4 shrink-0 text-success" aria-hidden="true" />
                                {t(":plan starts today with :count new AI replies.", { plan: plan.name, count: formatCount(plan.aiReplies) })}
                            </li>
                            <li className="flex items-start gap-2.5">
                                <CircleCheck className="mt-1 size-4 shrink-0 text-success" aria-hidden="true" />
                                {t("The days left on :plan are not lost: they are added to the new plan.", { plan: subscription.planName })}
                            </li>
                        </ul>
                        <Button size="lg" fullWidth loading={processing} onClick={onConfirm} className="tabular-nums">
                            {t("Pay :price", { price })}
                        </Button>
                    </>
                )}
            </div>
        </Sheet>
    );
}

/**
 * The free trial in plain words: how long it runs and what it includes, or that it ended and the AI waits for a plan.
 */
function TrialStatus({ trial, byAgreement }: { trial: Trial; byAgreement: boolean }) {
    const isClinic = useHasBookings();
    const isResponder = useIsResponder();
    const t = useT();

    if (trial.ended) {
        return (
            <Notice tone="warning" icon={<PauseCircle />}>
                {byAgreement
                    ? t("Your free trial has ended, so the AI assistant is paused. Chats and everything else still work. Write to us to agree on your plan.")
                    : trial.repeat
                    ? t("This phone number already had a free trial, so this shop starts without one. Choose a plan to turn on the AI assistant.")
                    : (isClinic || isResponder ? t("Your free trial has ended, so the AI assistant is paused. Chats and everything else still work. Choose a plan to turn it back on.") : t("Your free trial has ended, so the AI assistant is paused. Orders, chats and everything else still work. Choose a plan to turn it back on."))}
            </Notice>
        );
    }

    return (
        <Notice tone="neutral" icon={<Gift />}>
            {t("You are trying :plan for free until :date (:days days left), with :replies AI replies. When the days or the replies run out, the AI pauses until you choose a plan. Everything else keeps working.", {
                plan: trial.plan,
                date: trial.endsOn,
                days: trial.daysLeft,
                replies: formatCount(trial.aiReplies),
            })}
        </Notice>
    );
}

/**
 * Where the paid plan stands: renews on a date, ends on a date, waits for a card, or has ended; with the one action that fits.
 */
function SubscriptionStatus({ subscription, card, byAgreement }: { subscription: Subscription; card: SavedCard | null; byAgreement: boolean }) {
    const isClinic = useHasBookings();
    const isResponder = useIsResponder();
    const t = useT();
    const money = useMoney();
    const [processing, setProcessing] = useState(false);
    const [confirming, setConfirming] = useState(false);
    const options = {
        preserveScroll: true,
        onStart: () => setProcessing(true),
        onFinish: () => setProcessing(false),
        onSuccess: () => setConfirming(false),
    };

    const cancel = () => router.delete(route("settings.plan.cancel"), options);
    const resume = () => router.post(route("settings.plan.resume"), {}, options);

    // Paid outside the app: no card, no renewal, only the date it runs to.
    if (byAgreement) {
        return subscription.aiActive ? (
            <p className="border-t border-separator pt-4 text-callout text-fg tabular-nums">{t("Paid until :date", { date: subscription.endsOn })}</p>
        ) : (
            <Notice tone="danger" icon={<CircleAlert />}>
                {t("Your plan ended on :date, so the AI assistant is off. Chats and everything else still work. Write to us to continue it.", { date: subscription.endsOn })}
            </Notice>
        );
    }

    if (!subscription.aiActive) {
        return (
            <Notice tone="danger" icon={<CircleAlert />}>
                {isClinic || isResponder
                    ? t("Your plan ended on :date, so the AI assistant is off. Chats and everything else still work. Choose a plan to turn the AI back on.", { date: subscription.endsOn })
                    : t("Your plan ended on :date, so the AI assistant is off. Orders, chats and everything else still work. Choose a plan to turn the AI back on.", { date: subscription.endsOn })}
            </Notice>
        );
    }

    // No more charges are coming: the owner cancelled, or every renewal attempt failed.
    const ending = subscription.cancelAtPeriodEnd || subscription.status === "expired";

    return (
        <div className="flex flex-col gap-3 border-t border-separator pt-4">
            {!ending && !card ? (
                <Notice tone="warning" icon={<CircleAlert />}>
                    {t("There is no card to renew your plan from. Add one by :date, or the AI assistant stops that day.", { date: subscription.endsOn })}
                </Notice>
            ) : !ending && subscription.status === "past_due" ? (
                <Notice tone="warning" icon={<CircleAlert />}>
                    {t("We could not charge your card. We will try again; if it is not paid by :date, the AI assistant stops. You can change your card here.", { date: subscription.endsOn })}
                </Notice>
            ) : null}
            <div className="flex items-start gap-3">
                <CalendarClock className="mt-0.5 size-5 shrink-0 text-fg-3" aria-hidden="true" />
                <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <span className="text-callout text-fg tabular-nums">
                        {ending
                            ? t("Ends on :date. You keep everything until then.", { date: subscription.endsOn })
                            : card && subscription.status === "active"
                              ? t("Renews on :date for :price", { date: subscription.renewsOn, price: money(subscription.renewalAmount) })
                              : t("Paid until :date", { date: subscription.endsOn })}
                    </span>
                    {subscription.pendingPlan && subscription.switchOn ? (
                        <span className="text-footnote text-fg-2">{t(":plan is paid for and starts on :date.", { plan: subscription.pendingPlan, date: subscription.switchOn })}</span>
                    ) : subscription.pendingPlan && !ending ? (
                        <span className="text-footnote text-fg-2">{t(":plan starts on :date.", { plan: subscription.pendingPlan, date: subscription.endsOn })}</span>
                    ) : null}
                    {subscription.startedOn && <span className="text-footnote text-fg-3">{t("Started on :date", { date: subscription.startedOn })}</span>}
                </div>
            </div>
            {subscription.status === "expired" ? null : subscription.cancelAtPeriodEnd ? (
                <Button variant="secondary" size="sm" loading={processing} onClick={resume} className="self-start">
                    {t("Keep my plan")}
                </Button>
            ) : (
                <button type="button" onClick={() => setConfirming(true)} disabled={processing} className="hit-area self-start text-footnote font-semibold text-fg-3 transition-colors duration-100 hover:text-danger disabled:opacity-50">
                    {t("Cancel plan")}
                </button>
            )}

            <Sheet open={confirming} onOpenChange={setConfirming} title={t("Cancel your plan?")}>
                <div className="flex flex-col gap-5">
                    <ul className="flex flex-col gap-3 text-callout leading-relaxed text-fg-2">
                        <li className="flex items-start gap-2.5">
                            <CircleCheck className="mt-1 size-4 shrink-0 text-success" aria-hidden="true" />
                            {t("You keep your plan and the AI assistant until :date.", { date: subscription.endsOn })}
                        </li>
                        <li className="flex items-start gap-2.5">
                            <CircleCheck className="mt-1 size-4 shrink-0 text-success" aria-hidden="true" />
                            {t("Your card will not be charged again.")}
                        </li>
                        <li className="flex items-start gap-2.5">
                            <PauseCircle className="mt-1 size-4 shrink-0 text-fg-3" aria-hidden="true" />
                            {t("After that only the AI assistant stops. Everything else keeps working.")}
                        </li>
                    </ul>
                    <div className="flex flex-col gap-2.5">
                        <Button variant="danger-soft" size="lg" fullWidth loading={processing} onClick={cancel}>
                            {t("Cancel plan")}
                        </Button>
                        <Button variant="secondary" size="lg" fullWidth onClick={() => setConfirming(false)}>
                            {t("Keep my plan")}
                        </Button>
                    </div>
                </div>
            </Sheet>
        </div>
    );
}

/**
 * The card renewals are charged to: add one, change it for another, or remove it. Adding and changing happen on Flitt's
 * page, so the card number never touches the app.
 */
function PaymentCard({ card }: { card: SavedCard | null }) {
    const t = useT();
    const [processing, setProcessing] = useState<"save" | "remove" | null>(null);
    const [removing, setRemoving] = useState(false);

    const save = () => router.post(route("settings.plan.card.store"), {}, { preserveScroll: true, onStart: () => setProcessing("save"), onFinish: () => setProcessing(null) });
    const remove = () =>
        router.delete(route("settings.plan.card.destroy"), {
            preserveScroll: true,
            onStart: () => setProcessing("remove"),
            onFinish: () => setProcessing(null),
            onSuccess: () => setRemoving(false),
        });

    return (
        <Group title={t("Payment card")} footer={t("Your plan renews from this card. Adding a card holds a small amount for a moment and releases it.")}>
            {card ? (
                <div className="flex flex-col gap-4 p-5">
                    <div className="flex items-center gap-3.5">
                        <span className="flex h-10 w-14 shrink-0 items-center justify-center rounded-lg bg-surface-2 text-fg-2 shadow-[inset_0_0_0_1px_var(--line)]" aria-hidden="true">
                            <CreditCard className="size-6" />
                        </span>
                        <div className="flex min-w-0 flex-col">
                            <span className="text-callout font-semibold text-fg">{card.brand ?? t("Card")}</span>
                            {card.lastFour && (
                                <span className="text-footnote tracking-wider text-fg-2 tabular-nums" aria-label={t("Card ending in :digits", { digits: card.lastFour })}>
                                    •••• {card.lastFour}
                                </span>
                            )}
                        </div>
                    </div>
                    <div className="flex flex-wrap gap-2.5">
                        <Button variant="secondary" size="sm" loading={processing === "save"} onClick={save}>
                            {t("Change card")}
                        </Button>
                        <Button variant="danger-soft" size="sm" onClick={() => setRemoving(true)}>
                            {t("Remove")}
                        </Button>
                    </div>
                </div>
            ) : (
                <Row icon={processing === "save" ? <Spinner /> : <Plus />} label={t("Add a card")} detail={t("No card saved")} onClick={processing ? undefined : save} />
            )}

            {card && (
                <Sheet open={removing} onOpenChange={setRemoving} title={t("Remove this card?")}>
                    <div className="flex flex-col gap-5">
                        <p className="text-callout leading-relaxed text-pretty text-fg-2">
                            {t(":card will not be charged any more. Your plan keeps working until the paid date, and to renew it you will need to add a card.", { card: cardLabel(card) })}
                        </p>
                        <div className="flex flex-col gap-2.5">
                            <Button variant="danger-soft" size="lg" fullWidth loading={processing === "remove"} onClick={remove}>
                                {t("Remove card")}
                            </Button>
                            <Button variant="secondary" size="lg" fullWidth onClick={() => setRemoving(false)}>
                                {t("Keep the card")}
                            </Button>
                        </div>
                    </div>
                </Sheet>
            )}
        </Group>
    );
}

/**
 * The refund of the last payment, while it is offered: what comes back, what is taken away, and until when.
 */
function RefundOffer({ refund }: { refund: Refund }) {
    const t = useT();
    const locale = useLocale();
    const [confirming, setConfirming] = useState(false);
    const [processing, setProcessing] = useState(false);
    const amount = formatMoney(refund.amount, locale, { currency: refund.currency });

    const send = () =>
        router.post(
            route("settings.plan.refund"),
            { payment: refund.paymentId },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => {
                    setProcessing(false);
                    setConfirming(false);
                },
            },
        );

    if (refund.processing) {
        return (
            <Group title={t("Refund")}>
                <Row icon={<Spinner />} label={t("Your refund is being processed")} detail={`${refund.description} · ${amount}`} />
            </Group>
        );
    }

    return (
        <Group title={t("Refund")} footer={t("Available until :date.", { date: refund.until })}>
            <Row icon={<Undo2 />} label={t("Get a full refund")} detail={`${refund.description} · ${amount}`} onClick={() => setConfirming(true)} />

            <Sheet open={confirming} onOpenChange={setConfirming} title={t("Refund :amount?", { amount })}>
                <div className="flex flex-col gap-5">
                    <ul className="flex flex-col gap-3 text-callout leading-relaxed text-fg-2">
                        <li className="flex items-start gap-2.5">
                            <CircleCheck className="mt-1 size-4 shrink-0 text-success" aria-hidden="true" />
                            {t("The full :amount goes back to the card you paid with. Banks usually show it within a few days.", { amount })}
                        </li>
                        <li className="flex items-start gap-2.5">
                            <PauseCircle className="mt-1 size-4 shrink-0 text-fg-3" aria-hidden="true" />
                            {refund.kind === "top_up"
                                ? t("The extra AI replies from this payment are removed.")
                                : refund.kind === "renewal"
                                  ? t("The period this payment added is taken off. You keep what you had paid for before, and your plan will not renew.")
                                  : t("What this payment gave you ends now. If you had paid time or a free trial before it, you get that back. Your plan will not renew.")}
                        </li>
                    </ul>
                    <div className="flex flex-col gap-2.5">
                        <Button variant="danger-soft" size="lg" fullWidth loading={processing} onClick={send} className="tabular-nums">
                            {t("Refund :amount", { amount })}
                        </Button>
                        <Button variant="secondary" size="lg" fullWidth onClick={() => setConfirming(false)}>
                            {t("Close")}
                        </Button>
                    </div>
                </div>
            </Sheet>
        </Group>
    );
}

/**
 * The answer to the payment the owner just came back from, as a popup: it closes with the button, the X, a tap on the
 * background or (on phones) a swipe down, and leaves the page as it was. A payment still in progress at the bank is
 * checked again for a short while, so the popup updates by itself.
 */
function ReturnedPayment({ payment }: { payment: NonNullable<Props["returnedPayment"]> }) {
    const t = useT();
    const checks = useRef(0);
    const [open, setOpen] = useState(true);
    const waiting = payment.status === "pending" || payment.status === "processing";
    const approved = payment.status === "approved";

    useEffect(() => {
        if (!waiting || checks.current >= 6) {
            return;
        }

        const timer = window.setTimeout(() => {
            checks.current += 1;
            router.reload({ only: ["returnedPayment", "subscription", "card", "refund", "current", "usage", "payments", "plans"] });
        }, 2500);

        return () => window.clearTimeout(timer);
    }, [waiting, payment.status]);

    // Closed: drop ?payment= from the address too, so a refresh does not show it again.
    const close = () => {
        setOpen(false);
        const url = new URL(window.location.href);
        url.searchParams.delete("payment");
        window.history.replaceState(window.history.state, "", url.toString());
    };

    const isCard = payment.kind === "card";
    const title = approved
        ? isCard ? t("Card saved") : t("Payment received")
        : waiting
          ? isCard ? t("Checking your card") : t("Checking your payment")
          : isCard ? t("The card was not added") : t("Payment did not go through");
    const message = approved
        ? isCard
            ? t("Your plan will renew from this card.")
            : payment.kind === "top_up"
              ? t("Your extra AI replies are added.")
              : t("Your plan is active.")
        : waiting
          ? isCard ? t("Waiting for the bank to confirm your card…") : t("Waiting for the bank to confirm your payment…")
          : t("Nothing was charged. Try again or use another card.");

    return (
        <Sheet open={open} onOpenChange={(next) => !next && close()} title={title}>
            <div className="flex flex-col items-center gap-5 pt-2 text-center">
                <span
                    className={cn(
                        "flex size-16 items-center justify-center rounded-full",
                        approved ? "bg-success-soft text-success" : waiting ? "bg-surface-2 text-fg-2" : "bg-danger-soft text-danger",
                    )}
                    aria-hidden="true"
                >
                    {approved ? <Check className="size-8" /> : waiting ? <Spinner className="size-7" /> : <CircleAlert className="size-8" />}
                </span>
                <p className="text-callout leading-relaxed text-pretty text-fg-2" role="status">
                    {message}
                </p>
                <Button variant={approved ? "primary" : "secondary"} size="lg" fullWidth onClick={close}>
                    {t("Close")}
                </Button>
            </div>
        </Sheet>
    );
}

function Notice({ tone, icon, children, className }: { tone: "success" | "warning" | "danger" | "neutral"; icon: ReactNode; children: ReactNode; className?: string }) {
    const tones = {
        success: "bg-success-soft text-success",
        warning: "bg-warning-soft text-warning",
        danger: "bg-danger-soft text-danger",
        neutral: "bg-surface-2 text-fg-2",
    };

    return (
        <div role="status" className={cn("flex items-start gap-3 rounded-xl px-4 py-3 text-callout [&_svg]:mt-0.5 [&_svg]:size-5 [&_svg]:shrink-0", tones[tone], className)}>
            {icon}
            <span>{children}</span>
        </div>
    );
}
