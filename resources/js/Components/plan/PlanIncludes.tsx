import { BookOpen, CalendarDays, ChartColumn, Globe, MessagesSquare, ShoppingBag, Smartphone, Sparkles, Tag, Wallet, type LucideIcon } from "lucide-react";
import { useT } from "@/lib/i18n";
import { useIsClinic, useIsResponder } from "@/lib/shop";

interface IncludedGroup {
    title: string;
    icon: LucideIcon;
    items: string[];
}

/**
 * Everything the app does, grouped. Every plan has all of it (they differ only in amounts), so the list sits once under
 * the plan cards. The same list, wording and look (ka and en) is on the landing site's pricing
 * section (businessos-website, src/components/Pricing.astro and src/i18n/*.ts `pricing.included`): change both together.
 */
const GROUPS: IncludedGroup[] = [
    {
        title: "AI assistant",
        icon: Sparkles,
        items: [
            "Answers Instagram and Facebook buyers in seconds, day and night",
            "Collects the whole order, even from a photo or screenshot",
            "Follows up with buyers who did not finish an order",
        ],
    },
    {
        title: "Chats",
        icon: MessagesSquare,
        items: ["Instagram and Facebook in one inbox, WhatsApp can be pasted in", "Every chat sorted into orders, questions and returns"],
    },
    {
        title: "Orders and customers",
        icon: ShoppingBag,
        items: ["Turn a chat into an order in one tap", "Every buyer saved, with their order history", "Blacklist for buyers who refuse orders"],
    },
    {
        title: "Products",
        icon: Tag,
        items: ["Import from Excel or CSV", "Two-way sync with Shopify"],
    },
    {
        title: "Your website",
        icon: Globe,
        items: ["A ready shop website, designed for your type of shop", "Product and price changes show up right away"],
    },
    {
        title: "Marketing",
        icon: ChartColumn,
        items: ["AI ads advisor: what works and what to fix", "Ready ad campaigns and post ideas"],
    },
    {
        title: "Money",
        icon: Wallet,
        items: ["Revenue, profit and best sellers", "Expenses, with bill reminders", "A short summary every morning"],
    },
    {
        title: "App",
        icon: Smartphone,
        items: ["Works on your phone like an app", "Instant notifications about new chats"],
    },
];

/** The AI responder app: an AI that answers customers' questions from what the business wrote, nothing to sell in the app. */
const RESPONDER_GROUPS: IncludedGroup[] = [
    {
        title: "AI assistant",
        icon: Sparkles,
        items: ["Answers Instagram and Facebook customers in seconds, day and night", "Knows your services, prices and business information"],
    },
    {
        title: "Chats",
        icon: MessagesSquare,
        items: ["Instagram and Facebook in one inbox, WhatsApp can be pasted in", "Every new chat sorted by the AI"],
    },
    {
        title: "What the AI knows",
        icon: BookOpen,
        items: ["Your services and prices", "Answers to the questions customers ask again and again"],
    },
    {
        title: "App",
        icon: Smartphone,
        items: ["Works on your phone like an app", "Instant notifications about new chats"],
    },
];

/** The clinic app: services and patients' chats instead of products, orders, a website and money reports. */
const CLINIC_GROUPS: IncludedGroup[] = [
    {
        title: "AI assistant",
        icon: Sparkles,
        items: ["Answers Instagram and Facebook patients in seconds, day and night", "Knows your services, prices and clinic information"],
    },
    {
        title: "Chats",
        icon: MessagesSquare,
        items: ["Instagram and Facebook in one inbox, WhatsApp can be pasted in", "Every new chat sorted by the AI"],
    },
    {
        title: "Calendar",
        icon: CalendarDays,
        items: ["Appointments for every doctor in one calendar", "Working hours, breaks and time off", "Each doctor can have a login with their own calendar"],
    },
    {
        title: "App",
        icon: Smartphone,
        items: ["Works on your phone like an app", "Instant notifications about new chats"],
    },
];

/** "Every plan includes": the whole app in groups, so owners see what they get without asking. */
export function PlanIncludes() {
    const t = useT();
    const isClinic = useIsClinic();
    const isResponder = useIsResponder();

    return (
        <section className="flex flex-col gap-6" aria-labelledby="plan-includes-title">
            <div className="flex max-w-2xl flex-col gap-1.5 px-1">
                <h2 id="plan-includes-title" className="font-display text-[clamp(1.5rem,1.2rem+1.2vw,2.1rem)] leading-tight font-medium tracking-[-0.02em] text-fg">
                    {t("Every plan includes")}
                </h2>
                <p className="text-callout text-pretty text-fg-2">
                    {isResponder
                        ? t("The whole app, on every plan. Bigger plans add team members and AI replies.")
                        : isClinic
                        ? t("The whole app, on every plan. Bigger plans add doctors, staff and AI replies.")
                        : t("The whole app, on every plan. Bigger plans add AI replies, products, team members and ads advice.")}
                </p>
            </div>

            <ul className="grid grid-cols-[repeat(auto-fill,minmax(min(100%,16.5rem),1fr))] gap-4 lg:gap-5">
                {(isResponder ? RESPONDER_GROUPS : isClinic ? CLINIC_GROUPS : GROUPS).map(({ title, icon: Icon, items }) => (
                    <li key={title} className="flex flex-col gap-3.5 rounded-xl bg-surface p-6 shadow-[inset_0_0_0_1px_var(--line)]">
                        {/* The icon is pinned to the title's first line, so it sits at the same height on every card even when a title wraps. */}
                        <h3 className="flex items-start gap-2.5 text-callout leading-[1.3] font-semibold text-fg">
                            <span className="flex h-[1.3em] shrink-0 items-center text-accent" aria-hidden="true">
                                <Icon className="size-5" />
                            </span>
                            {t(title)}
                        </h3>
                        <ul className="flex flex-col gap-2">
                            {items.map((item) => (
                                <li
                                    key={item}
                                    className="relative pl-3.5 text-footnote leading-[1.5] text-pretty text-fg-2 before:absolute before:top-[0.62em] before:left-0 before:size-1.5 before:rounded-full before:bg-fg-3"
                                >
                                    {t(item)}
                                </li>
                            ))}
                        </ul>
                    </li>
                ))}
            </ul>
        </section>
    );
}
