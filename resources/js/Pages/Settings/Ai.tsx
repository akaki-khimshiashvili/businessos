import { router } from "@inertiajs/react";
import { Bot, Building2, CircleHelp, CreditCard, Hand, Megaphone, MessageSquareText, MessagesSquare, Package, Plus, Truck, Undo2, BookOpen, ConciergeBell, Stethoscope } from "lucide-react";
import { useEffect, useState, type ReactNode } from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { TopUpButton } from "@/Components/plan/TopUpButton";
import { UsageMeter, type AiUsage } from "@/Components/plan/UsageMeter";
import { Group, Row } from "@/Components/ui/Group";
import { Toggle } from "@/Components/ui/Toggle";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { formatCount } from "@/lib/count";
import { useIsClinic, useIsResponder } from "@/lib/shop";
import type { CurrencyCode } from "@/types/global";

interface Props {
    /** Whether the AI assistant answers buyers (off by default). */
    aiReplies: boolean;
    /** Whether an account is connected, so there are messages to answer. */
    hasConnections: boolean;
    /** This month's AI replies: sent so far, the plan's allowance, and the day it starts again. */
    aiUsage: AiUsage;
    /** Extra AI replies for sale; null on the free trial. */
    topUp: { aiReplies: number; price: number; currency: CurrencyCode; selfServe: boolean; viaFlitt: boolean } | null;
    /** The AI ads advice of this month: how many are left out of the plan's. */
    advice: { left: number; limit: number };
}

/**
 * Everything about the AI in one place: the assistant's switch, what is left of its limits, and where its first
 * message and the facts it answers from are written.
 */
export default function AiSettings({ aiReplies, hasConnections, aiUsage, topUp, advice }: Props) {
    const isClinic = useIsClinic();
    const isResponder = useIsResponder();
    const t = useT();

    return (
        <Page narrow>
            <PageHeader
                back={{ href: route("more"), label: t("More") }}
                title={t("AI assistant")}
                subtitle={t("Switch it on or off, see its limits and set what it says.")}
            />

            <div className="flex flex-col gap-6">
                <AssistantCard enabled={aiReplies} hasConnections={hasConnections} />

                <section className="flex flex-col gap-2.5" aria-labelledby="ai-limits">
                    <h2 id="ai-limits" className="px-5 text-footnote font-semibold text-fg-2">
                        {t("Limits")}
                    </h2>
                    <div className="rounded-xl bg-surface p-3 shadow-card">
                        <UsageMeter usage={aiUsage} className="rounded-lg" />
                    </div>
                    <Group>
                        {topUp && (
                            // On a phone the button goes under the text, which would otherwise be squeezed into a thin column.
                            <div className="flex flex-col gap-3 px-5 py-3.5 sm:flex-row sm:items-center">
                                <div className="flex min-w-0 flex-1 items-center gap-3.5">
                                    <span className="flex size-8 shrink-0 items-center justify-center text-fg-2" aria-hidden="true">
                                        <Plus className="size-5 stroke-[1.8]" />
                                    </span>
                                    <div className="min-w-0">
                                        <p className="text-callout text-fg">{t("+:count AI replies", { count: formatCount(topUp.aiReplies) })}</p>
                                        <p className="text-footnote text-pretty text-fg-3">{t("They do not expire: used only after your monthly replies run out.")}</p>
                                    </div>
                                </div>
                                <div className="flex justify-end">
                                    <TopUpButton price={topUp.price} currency={topUp.currency} selfServe={topUp.selfServe} viaFlitt={topUp.viaFlitt} />
                                </div>
                            </div>
                        )}
                        {!isClinic && !isResponder && (
                        <Row
                            icon={<Megaphone />}
                            label={t("AI ads advice")}
                            detail={
                                advice.left > 0
                                    ? t(":left of :limit AI advice left this month", { left: advice.left, limit: advice.limit })
                                    : t("All :limit AI advice used this month, more on the 1st", { limit: advice.limit })
                            }
                            href={route("marketing.ads")}
                        />
                        )}
                        <Row icon={<CreditCard />} label={t("Plan")} detail={isClinic || isResponder ? t("Bigger plans have more AI replies.") : t("Bigger plans have more AI replies and ads advice.")} href={route("settings.plan")} />
                    </Group>
                </section>

                {isResponder ? (
                    <Group title={t("What the assistant answers from")} footer={t("Change these and the assistant’s answers change with them.")}>
                        <Row icon={<ConciergeBell />} label={t("Services")} detail={t("What you offer and its prices")} href={route("services.index")} />
                        <Row icon={<BookOpen />} label={t("What the AI knows")} detail={t("What you want customers to be told")} href={route("knowledge.index")} />
                        <Row icon={<Building2 />} label={t("Business details")} detail={t("Name, address and phone")} href={route("settings.shop")} />
                        <Row icon={<CircleHelp />} label={t("Common questions")} href={`${route("settings.shop")}#answers`} />
                        <Row icon={<MessageSquareText />} label={t("First message to customers")} href={`${route("settings.shop")}#first-message`} />
                    </Group>
                ) : isClinic ? (
                    <Group title={t("What the assistant answers from")} footer={t("Change these and the assistant’s answers change with them.")}>
                        <Row icon={<Stethoscope />} label={t("Services")} detail={t("Prices and durations")} href={route("services.index")} />
                        <Row icon={<BookOpen />} label={t("AI knowledge")} detail={t("What you want patients to be told")} href={route("knowledge.index")} />
                        <Row icon={<Building2 />} label={t("Clinic details")} detail={t("Name, address and phone")} href={route("settings.shop")} />
                        <Row icon={<CircleHelp />} label={t("Questions patients often ask")} href={`${route("settings.shop")}#answers`} />
                        <Row icon={<MessageSquareText />} label={t("First message to buyers")} href={`${route("settings.shop")}#first-message`} />
                    </Group>
                ) : (
                    <Group title={t("What the assistant answers from")} footer={t("Change these and the assistant’s answers change with them.")}>
                        <Row icon={<Package />} label={t("Products")} detail={t("Prices, sizes and stock")} href={route("products.index")} />
                        <Row icon={<Truck />} label={t("Delivery")} href={`${route("settings.shop")}#delivery`} />
                        <Row icon={<Building2 />} label={t("Shop details")} detail={t("About the shop, sizes, warranty and more")} href={route("settings.shop")} />
                        <Row icon={<CreditCard />} label={t("Payment")} href={`${route("settings.shop")}#payments`} />
                        <Row icon={<Undo2 />} label={t("Returns and trust")} href={`${route("settings.shop")}#returns`} />
                        <Row icon={<CircleHelp />} label={t("Common questions")} href={`${route("settings.shop")}#answers`} />
                        <Row icon={<MessageSquareText />} label={t("First message to buyers")} href={`${route("settings.shop")}#first-message`} />
                    </Group>
                )}
            </div>
        </Page>
    );
}

/**
 * The owner's switch for the AI assistant, with what it does and when it hands over, in plain words.
 */
function AssistantCard({ enabled, hasConnections }: { enabled: boolean; hasConnections: boolean }) {
    const isClinic = useIsClinic();
    const isResponder = useIsResponder();
    const t = useT();

    const [isOn, setIsOn] = useState(enabled);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        setIsOn(enabled);
    }, [enabled]);

    /** Flip at once and save in the background; a failed save puts the switch back. */
    const toggle = (next: boolean) => {
        if (saving) {
            return;
        }

        const previous = isOn;
        setIsOn(next);
        setSaving(true);
        router.put(
            route("settings.ai.assistant"),
            { enabled: next },
            {
                preserveScroll: true,
                onError: () => setIsOn(previous),
                onHttpException: () => setIsOn(previous),
                onNetworkError: () => setIsOn(previous),
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <section className="flex flex-col gap-5 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            <div className="flex items-start gap-3.5">
                <span
                    className={cn(
                        "flex size-11 shrink-0 items-center justify-center rounded-xl transition-colors duration-200",
                        isOn ? "sheen bg-accent text-accent-fg" : "bg-surface-2 text-fg-3",
                        "max-sm:hidden",
                    )}
                    aria-hidden="true"
                >
                    <Bot className="size-5.5" />
                </span>
                <fieldset disabled={saving} aria-busy={saving} className="contents">
                    <Toggle
                        className="min-w-0 flex-1"
                        checked={isOn}
                        onChange={toggle}
                        label={<span className="text-headline">{t("AI assistant answers buyers")}</span>}
                        description={
                            hasConnections
                                ? t("It replies to new Instagram and Facebook messages in a few seconds, any time of day.")
                                : t("Connect Instagram or Facebook first: the assistant answers the messages that arrive there.")
                        }
                    />
                </fieldset>
            </div>

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-5">
                <Fact icon={<MessagesSquare />} title={t("What it does")}>
                    {isResponder
                        ? t("Answers customers’ questions about your services and business from what you wrote. It takes no orders and never gives advice it was not given.")
                        : isClinic
                        ? t("Answers about your services, prices and visits from what you wrote, and notes when a patient wants to book. It never gives medical advice.")
                        : t("Answers prices, sizes, stock and delivery from your products, and asks buyers for the size, phone and address an order needs.")}
                </Fact>
                <Fact icon={<Hand />} title={t("When you take over")}>
                    {isResponder
                        ? t("When a customer asks for a person or you need to step in, the chat moves to “Needs a person” and your team is notified.")
                        : isClinic
                        ? t("When a patient asks for a person, wants to book, or describes something urgent, the chat moves to “Needs a person” and your team is notified.")
                        : t("When a buyer asks for a person, an order is ready to confirm, or there is a return or problem, the chat moves to “Needs a person” and your team is notified.")}
                </Fact>
            </div>
        </section>
    );
}

function Fact({ icon, title, children }: { icon: ReactNode; title: string; children: ReactNode }) {
    return (
        <div className="flex items-start gap-3">
            <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent [&>svg]:size-4.5" aria-hidden="true">
                {icon}
            </span>
            <div className="min-w-0">
                <p className="text-callout font-semibold text-fg">{title}</p>
                <p className="mt-0.5 text-footnote text-fg-2">{children}</p>
            </div>
        </div>
    );
}
