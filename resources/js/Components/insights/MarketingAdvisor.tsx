import { Link, router, usePage } from "@inertiajs/react";
import {
    ArrowUpRight,
    Check,
    CircleCheck,
    CircleX,
    Clapperboard,
    Copy,
    GalleryHorizontal,
    Image as ImageIcon,
    Megaphone,
    Smartphone,
    Target,
} from "lucide-react";
import { useEffect, useRef, useState, type ReactNode } from "react";
import { Button } from "@/Components/ui/Button";
import { PanelHeader } from "@/Components/ui/Glass";
import { TextArea } from "@/Components/ui/TextArea";
import { TextField } from "@/Components/ui/TextField";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { formatMoney } from "@/lib/money";
import { useMoneyAdornment } from "@/lib/shop";

export type AdviceKind =
    "ads" | "content" | "offer" | "sell" | "customers" | "channel";

export interface AdviceItem {
    kind: AdviceKind;
    title: string;
    /** Why: the product or ad and the numbers that show it. */
    detail: string;
    /** What to do, a few short actions (empty for advice from the rules). */
    steps: string[];
    /** What it should win or save, roughly. */
    impact: string | null;
    productId: number | null;
    productUrl: string | null;
}

export interface ProductRef {
    id: number;
    name: string;
    url: string;
}

export interface CampaignPlan {
    name: string;
    goal: "messages" | "sales" | "retarget" | "awareness";
    products: ProductRef[];
    /** Who and where, written by the AI. */
    audience: string;
    placements: string;
    /** Whole currency units per day. */
    dailyBudget: number;
    days: number;
    /** Whole currency units: dailyBudget * days. */
    totalBudget: number;
    creative: string;
    caption: string;
    offer: string | null;
    measure: string;
}

export interface ContentIdea {
    day: string;
    time: string;
    format: "reel" | "carousel" | "photo" | "story";
    idea: string;
    product: ProductRef | null;
}

export interface AdvisorSettings {
    goal: string | null;
    budget: number | null;
    note: string | null;
    goals: string[];
}

/* Your goal ----------------------------------------------------------------------------------------------------- */

const GOAL_LABELS: Record<string, string> = {
    more_sales: "More sales",
    new_buyers: "New buyers",
    repeat_buyers: "Bring buyers back",
    move_slow_sellers: "Sell slow products",
    launch: "Launch something new",
};

const NOTE_LIMIT = 300;

/** What the owner wants from the advice: a goal, a monthly ad budget and a note. Shown as one line until edited. */
export function AdvisorGoal({ settings }: { settings: AdvisorSettings }) {
    const t = useT();
    const moneyField = useMoneyAdornment();
    const locale = useLocale();
    const errors = usePage().props.errors as Record<string, string> | undefined;
    const [editing, setEditing] = useState(false);
    const [saving, setSaving] = useState(false);
    const [goal, setGoal] = useState<string | null>(settings.goal);
    const [budget, setBudget] = useState(
        settings.budget !== null ? String(settings.budget) : "",
    );
    const [note, setNote] = useState(settings.note ?? "");

    const isSet =
        settings.goal !== null ||
        settings.budget !== null ||
        Boolean(settings.note);

    const open = () => {
        setGoal(settings.goal);
        setBudget(settings.budget !== null ? String(settings.budget) : "");
        setNote(settings.note ?? "");
        setEditing(true);
    };

    const save = () => {
        setSaving(true);
        router.put(
            route("marketing.advisor.update"),
            {
                goal,
                budget: budget.trim() === "" ? null : Number(budget),
                note: note.trim() === "" ? null : note.trim(),
            },
            {
                preserveScroll: true,
                onSuccess: () => setEditing(false),
                onFinish: () => setSaving(false),
            },
        );
    };

    const summary = [
        settings.goal
            ? t("Goal: :goal", {
                  goal: t(GOAL_LABELS[settings.goal] ?? settings.goal),
              })
            : null,
        settings.budget !== null
            ? t("Budget: :amount a month", {
                  amount: formatMoney(settings.budget * 100, locale, {
                      whole: true,
                  }),
              })
            : null,
        settings.note || null,
    ].filter(Boolean);

    if (!editing) {
        return (
            <div className="flex flex-wrap items-start gap-x-3 gap-y-1 rounded-xl glass-well px-4 py-3">
                <Target
                    className="mt-0.5 size-4 shrink-0 text-fg-3"
                    aria-hidden="true"
                />
                <p className="min-w-[12rem] flex-1 text-callout text-pretty text-fg-2">
                    {isSet ? summary.join(" · ") : t("No goal set yet")}
                </p>
                <button
                    type="button"
                    onClick={open}
                    className="pressable -my-1 -mr-2 rounded-full px-2 py-1.5 text-footnote font-semibold text-accent transition-colors duration-150 hover:bg-surface-2"
                >
                    {isSet ? t("Edit") : t("Set your goal")}
                </button>
            </div>
        );
    }

    return (
        <form
            className="flex flex-col gap-4 rounded-xl glass-well px-4 py-4 sm:px-5"
            onSubmit={(event) => {
                event.preventDefault();
                save();
            }}
        >
            <fieldset className="flex flex-col gap-2">
                <legend className="px-1 text-footnote font-medium text-fg-2">
                    {t("Your goal")}
                </legend>
                <div className="flex flex-wrap gap-2">
                    {settings.goals.map((key) => {
                        const selected = goal === key;

                        return (
                            <button
                                key={key}
                                type="button"
                                aria-pressed={selected}
                                onClick={() => setGoal(selected ? null : key)}
                                className={cn(
                                    "pressable rounded-lg border px-3.5 py-2 text-callout text-pretty transition-colors duration-150",
                                    selected
                                        ? "border-accent bg-accent-soft font-semibold text-accent"
                                        : "border-transparent bg-surface-2 text-fg-2 hover:text-fg",
                                )}
                            >
                                {t(GOAL_LABELS[key] ?? key)}
                            </button>
                        );
                    })}
                </div>
                {errors?.goal && (
                    <p role="alert" className="px-1 text-footnote text-danger">
                        {errors.goal}
                    </p>
                )}
            </fieldset>

            <div className="grid grid-cols-1 gap-4 md:grid-cols-[minmax(0,16rem)_minmax(0,1fr)]">
                <TextField
                    label={t("Monthly ad budget")}
                    type="number"
                    inputMode="numeric"
                    min={0}
                    step={1}
                    value={budget}
                    onChange={(event) => setBudget(event.target.value)}
                    {...moneyField}
                    hint={t("The plan will fit this budget.")}
                    error={errors?.budget}
                />
                <div className="flex flex-col gap-1.5">
                    <TextArea
                        label={t("Anything the AI should know?")}
                        rows={3}
                        maxLength={NOTE_LIMIT}
                        value={note}
                        onChange={(event) => setNote(event.target.value)}
                        placeholder={t(
                            "New Year collection arrives on 15 December",
                        )}
                        error={errors?.note}
                    />
                    <span
                        className="self-end px-1 text-caption text-fg-3 tabular-nums"
                        aria-hidden="true"
                    >
                        {note.length}/{NOTE_LIMIT}
                    </span>
                </div>
            </div>

            <p className="text-footnote text-pretty text-fg-3">
                {t("The AI uses this the next time it writes advice.")}
            </p>

            <div className="flex flex-wrap gap-2">
                <Button type="submit" size="sm" loading={saving}>
                    {t("Save")}
                </Button>
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    disabled={saving}
                    onClick={() => setEditing(false)}
                >
                    {t("Cancel")}
                </Button>
            </div>
        </form>
    );
}

/* What worked, what did not ------------------------------------------------------------------------------------- */

export function WorkedCards({
    worked,
    notWorking,
}: {
    worked: { title: string; evidence: string }[];
    notWorking: { title: string; evidence: string; fix: string }[];
}) {
    const t = useT();

    if (worked.length === 0 && notWorking.length === 0) {
        return null;
    }

    return (
        <div className="grid grid-cols-1 items-start gap-4 md:grid-cols-2 [&>*]:min-w-0">
            {worked.length > 0 && (
                <section className="rounded-xl glass-well px-4 py-4 sm:px-5">
                    <h3 className="text-footnote font-semibold text-fg-3">
                        {t("What worked")}
                    </h3>
                    <ul className="mt-3 flex flex-col gap-4">
                        {worked.map((entry, index) => (
                            <li key={index} className="flex gap-2.5">
                                <CircleCheck
                                    className="mt-[0.2em] size-4 shrink-0 text-success"
                                    aria-hidden="true"
                                />
                                <div className="min-w-0">
                                    <p className="text-callout font-semibold text-pretty text-fg">
                                        {entry.title}
                                    </p>
                                    <p className="mt-0.5 text-callout leading-relaxed text-pretty text-fg-2">
                                        {entry.evidence}
                                    </p>
                                </div>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
            {notWorking.length > 0 && (
                <section className="rounded-xl glass-well px-4 py-4 sm:px-5">
                    <h3 className="text-footnote font-semibold text-fg-3">
                        {t("What's not working")}
                    </h3>
                    <ul className="mt-3 flex flex-col gap-4">
                        {notWorking.map((entry, index) => (
                            <li key={index} className="flex gap-2.5">
                                <CircleX
                                    className="mt-[0.2em] size-4 shrink-0 text-danger"
                                    aria-hidden="true"
                                />
                                <div className="min-w-0">
                                    <p className="text-callout font-semibold text-pretty text-fg">
                                        {entry.title}
                                    </p>
                                    <p className="mt-0.5 text-callout leading-relaxed text-pretty text-fg-2">
                                        {entry.evidence}
                                    </p>
                                    {entry.fix && (
                                        <p className="mt-1.5 text-callout leading-relaxed text-pretty text-fg">
                                            <span className="font-semibold">
                                                {t("Fix:")}
                                            </span>{" "}
                                            {entry.fix}
                                        </p>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
        </div>
    );
}

/* Campaigns ----------------------------------------------------------------------------------------------------- */

const CAMPAIGN_GOALS: Record<CampaignPlan["goal"], string> = {
    messages: "More messages",
    sales: "More orders",
    retarget: "Win back people who wrote",
    awareness: "Get known",
};

function ProductLinks({ products }: { products: ProductRef[] }) {
    return (
        <div className="flex flex-wrap gap-2">
            {products.map((product) => (
                <Link
                    key={product.id}
                    prefetch
                    href={product.url}
                    className="pressable inline-flex max-w-full items-center gap-1 rounded-lg bg-surface-2 px-2.5 py-1.5 text-footnote font-medium text-pretty text-fg-2 transition-colors duration-150 hover:text-fg"
                >
                    {product.name}
                    <ArrowUpRight className="size-3.5 shrink-0" />
                </Link>
            ))}
        </div>
    );
}

function CopyCaption({ text }: { text: string }) {
    const t = useT();
    const [copied, setCopied] = useState(false);
    const timer = useRef<number | undefined>(undefined);

    useEffect(() => () => window.clearTimeout(timer.current), []);

    const copy = () => {
        void navigator.clipboard.writeText(text).then(() => {
            setCopied(true);
            window.clearTimeout(timer.current);
            timer.current = window.setTimeout(() => setCopied(false), 1500);
        });
    };

    return (
        <div className="rounded-lg glass-well px-3.5 py-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-footnote font-semibold text-fg-3">
                    {t("Text for the ad")}
                </p>
                <Button
                    size="sm"
                    variant="secondary"
                    icon={copied ? <Check /> : <Copy />}
                    onClick={copy}
                >
                    {copied ? t("Copied") : t("Copy text")}
                </Button>
            </div>
            <p className="mt-2 text-callout leading-relaxed text-pretty whitespace-pre-line text-fg">
                {text}
            </p>
            <span className="sr-only" role="status" aria-live="polite">
                {copied ? t("Copied") : ""}
            </span>
        </div>
    );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="grid grid-cols-1 gap-x-4 gap-y-0.5 py-2.5 sm:grid-cols-[7.5rem_minmax(0,1fr)]">
            <dt className="text-footnote font-semibold text-fg-3">{label}</dt>
            <dd className="min-w-0 text-callout leading-relaxed text-pretty text-fg">
                {children}
            </dd>
        </div>
    );
}

function CampaignCard({ plan }: { plan: CampaignPlan }) {
    const t = useT();
    const locale = useLocale();
    const gel = (amount: number) =>
        formatMoney(amount * 100, locale, { whole: true });

    return (
        <article className="flex min-w-0 flex-col gap-4 rounded-xl border border-separator px-4 py-4 sm:px-5">
            <header>
                <p className="text-footnote font-semibold text-fg-3">
                    {t(CAMPAIGN_GOALS[plan.goal] ?? plan.goal)}
                </p>
                <h3 className="mt-0.5 text-headline text-pretty text-fg">
                    {plan.name}
                </h3>
            </header>

            <div className="stat-strip grid-cols-3">
                {[
                    [t("Per day"), gel(plan.dailyBudget)],
                    [t("Days"), String(plan.days)],
                    [t("Total"), gel(plan.totalBudget)],
                ].map(([label, value]) => (
                    <div key={label} className="min-w-0 px-3 py-3 sm:px-4">
                        <p className="text-caption text-pretty text-fg-3">
                            {label}
                        </p>
                        <p className="mt-0.5 text-headline text-fg tabular-nums">
                            {value}
                        </p>
                    </div>
                ))}
            </div>

            <dl className="flex flex-col divide-y divide-separator">
                <Fact label={t("Who")}>{plan.audience}</Fact>
                <Fact label={t("Where")}>{plan.placements}</Fact>
                <Fact label={t("Creative")}>{plan.creative}</Fact>
                {plan.offer && <Fact label={t("Offer")}>{plan.offer}</Fact>}
                <Fact label={t("When to stop")}>{plan.measure}</Fact>
            </dl>

            <CopyCaption text={plan.caption} />

            {plan.products.length > 0 && (
                <ProductLinks products={plan.products} />
            )}
        </article>
    );
}

export function CampaignPlans({ campaigns }: { campaigns: CampaignPlan[] }) {
    const t = useT();

    if (campaigns.length === 0) {
        return null;
    }

    return (
        <section className="flex flex-col gap-3">
            <PanelHeader
                icon={<Megaphone />}
                title={t("Ad campaigns to launch")}
            />
            <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-2 [&>*]:min-w-0">
                {campaigns.map((plan, index) => (
                    <CampaignCard key={index} plan={plan} />
                ))}
            </div>
        </section>
    );
}

/* Posts for the week -------------------------------------------------------------------------------------------- */

const FORMATS: Record<
    ContentIdea["format"],
    { label: string; icon: ReactNode }
> = {
    reel: { label: "Reel", icon: <Clapperboard /> },
    carousel: { label: "Carousel", icon: <GalleryHorizontal /> },
    photo: { label: "Photo", icon: <ImageIcon /> },
    story: { label: "Story", icon: <Smartphone /> },
};

export function ContentPlan({ ideas }: { ideas: ContentIdea[] }) {
    const t = useT();

    if (ideas.length === 0) {
        return null;
    }

    return (
        <section className="flex flex-col gap-1">
            <PanelHeader
                icon={<Clapperboard />}
                title={t("Posts for this week")}
            />
            <ul className="mt-2">
                {ideas.map((idea, index) => {
                    const format = FORMATS[idea.format] ?? FORMATS.photo;

                    return (
                        <li
                            key={index}
                            className="grid grid-cols-1 gap-x-4 gap-y-1.5 border-t border-separator py-3.5 first:border-t-0 sm:grid-cols-[7rem_minmax(0,1fr)]"
                        >
                            <p className="text-callout font-semibold text-fg tabular-nums">
                                {idea.day}
                                <span className="block text-footnote font-normal text-fg-3">
                                    {idea.time}
                                </span>
                            </p>
                            <div className="flex min-w-0 flex-col items-start gap-2">
                                <span className="inline-flex items-center gap-1.5 rounded-lg bg-surface-2 px-2.5 py-1 text-footnote font-medium text-fg-2 [&_svg]:size-4">
                                    {format.icon}
                                    {t(format.label)}
                                </span>
                                <p className="text-callout leading-relaxed text-pretty text-fg">
                                    {idea.idea}
                                </p>
                                {idea.product && (
                                    <ProductLinks products={[idea.product]} />
                                )}
                            </div>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
