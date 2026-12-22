import { Link } from "@inertiajs/react";
import { Check, ChevronRight, CircleCheck, ClipboardList, MessageCircle, Package, TrendingUp, Truck, Wallet, type LucideIcon } from "lucide-react";
import { Card } from "@/Components/shop-details/Card";
import { MenuSelect } from "@/Components/ui/MenuSelect";
import { Toggle } from "@/Components/ui/Toggle";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

/** The keys of MorningSummary::TOPICS. */
export type SummaryTopic = "chats" | "orders" | "courier" | "stock" | "payments" | "yesterday";

export interface SummaryRow {
    topic: SummaryTopic;
    text: string;
    url: string;
}

const TOPICS: { value: SummaryTopic; label: string; icon: LucideIcon }[] = [
    { value: "chats", label: "Waiting chats", icon: MessageCircle },
    { value: "orders", label: "Orders to confirm and send", icon: ClipboardList },
    { value: "courier", label: "Orders with the courier", icon: Truck },
    { value: "stock", label: "Sold-out and low stock", icon: Package },
    { value: "payments", label: "Payments due", icon: Wallet },
    { value: "yesterday", label: "Yesterday’s sales", icon: TrendingUp },
];

const HOURS = [5, 6, 7, 8, 9, 10, 11, 12].map((hour) => ({ value: String(hour), label: `${String(hour).padStart(2, "0")}:00` }));

interface Props {
    /** Every part of the summary as it stands now; the picked ones are shown. */
    rows: SummaryRow[];
    enabled: boolean;
    onEnabledChange: (enabled: boolean) => void;
    hour: number;
    onHourChange: (hour: number) => void;
    topics: SummaryTopic[];
    onTopicsChange: (topics: SummaryTopic[]) => void;
    error?: string;
}

/** The owner's day at a glance, right here, with what it tells and when the bell brings it. */
export function MorningSummaryCard({ rows, enabled, onEnabledChange, hour, onHourChange, topics, onTopicsChange, error }: Props) {
    const t = useT();
    const shown = rows.filter((row) => topics.includes(row.topic));

    return (
        <>
            {enabled && (
                <Card title={t("Your day now")} description={t("Tap a line to go straight to it.")}>
                    {shown.length > 0 ? (
                        <ul className="-mx-2 flex flex-col">
                            {shown.map((row) => {
                                const Icon = TOPICS.find((topic) => topic.value === row.topic)?.icon ?? ClipboardList;

                                return (
                                    <li key={row.text}>
                                        <Link href={row.url} className="group flex min-h-12 items-center gap-3 rounded-lg px-2 py-2 transition-colors duration-150 hover:bg-surface-2/70 active:bg-surface-2">
                                            <span className="icon-tile flex size-9 shrink-0 items-center justify-center rounded-lg">
                                                <Icon className="size-4.5" strokeWidth={1.8} aria-hidden="true" />
                                            </span>
                                            <span className="min-w-0 flex-1 text-callout text-pretty text-fg">{row.text}</span>
                                            <ChevronRight className="nudge size-4 shrink-0 text-fg-3" aria-hidden="true" />
                                        </Link>
                                    </li>
                                );
                            })}
                        </ul>
                    ) : (
                        <p className="flex items-center gap-2 text-callout text-fg-2">
                            <CircleCheck className="size-5 shrink-0 text-success" aria-hidden="true" />
                            {t("Nothing needs you right now.")}
                        </p>
                    )}
                </Card>
            )}

            <Card title={t("Morning summary")}>
                <Toggle checked={enabled} onChange={onEnabledChange} label={t("Show me the morning summary")} description={t("You see it on this page and in the app’s notifications. No emails.")} />
                {enabled && (
                    <div className="enter-fade flex flex-col gap-5 border-t border-separator pt-4">
                        <MenuSelect label={t("When to notify me")} value={String(hour)} onChange={(value) => onHourChange(Number(value))} groups={[{ options: HOURS }]} className="sm:max-w-60" />
                        <div role="group" aria-label={t("What to show")} className="flex flex-col gap-2">
                            <span className="px-1 text-footnote font-medium text-fg-2">{t("What to show")}</span>
                            <div className="flex flex-wrap gap-2">
                                {TOPICS.map(({ value, label }) => {
                                    const selected = topics.includes(value);

                                    return (
                                        <button
                                            key={value}
                                            type="button"
                                            role="checkbox"
                                            aria-checked={selected}
                                            onClick={() => onTopicsChange(TOPICS.map((topic) => topic.value).filter((topic) => (topic === value ? !selected : topics.includes(topic))))}
                                            className={cn(
                                                "pressable flex min-h-10 items-center gap-1.5 rounded-lg px-3 py-2 text-left text-footnote font-semibold ring-1 transition-colors duration-150 ring-inset",
                                                selected ? "bg-fg text-canvas ring-transparent" : "text-fg-2 ring-separator hover:bg-fg/4.5 hover:text-fg",
                                            )}
                                        >
                                            {selected && <Check className="size-4 shrink-0" aria-hidden="true" />}
                                            {t(label)}
                                        </button>
                                    );
                                })}
                            </div>
                            {error && (
                                <p data-error className="px-1 text-footnote text-danger">
                                    {error}
                                </p>
                            )}
                        </div>
                    </div>
                )}
            </Card>
        </>
    );
}
