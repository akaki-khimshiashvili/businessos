import { Link, usePage } from "@inertiajs/react";
import { BarChart3, Globe, Hourglass, Newspaper, Package, Percent, Tags, Users, type LucideIcon } from "lucide-react";
import { motion, useReducedMotion } from "motion/react";
import { useLayoutEffect, useRef, useState, type ReactNode } from "react";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { spring } from "@/lib/motion";

/** Where the pill last was. Each tab is its own page, so the bar remounts: the new one starts here and glides to its tab. */
let lastPill: { section: Section; x: number; width: number } | null = null;

export type Section = "products" | "customers" | "marketing";

interface Tab {
    label: string;
    icon: LucideIcon;
    /** Route the tab opens. */
    route: string;
    /** Route names (wildcards allowed) that belong to the tab, so it stays selected on the tab's inner pages. */
    matches: string[];
    /** The switch it needs (Team → a person's access); hidden from people without it. */
    permission?: "customers" | "posts" | "ads";
}

/**
 * Every page of a topic lives in one section, so people find things where they expect them: all about products under
 * Products, all about buyers under Customers, everything that brings people in under Marketing.
 */
const SECTIONS: Record<Section, Tab[]> = {
    products: [
        {
            label: "All products",
            icon: Package,
            route: "products.index",
            matches: ["products.index"],
        },
        {
            label: "Categories",
            icon: Tags,
            route: "products.categories.index",
            matches: ["products.categories.*"],
        },
        {
            label: "Analytics",
            icon: BarChart3,
            route: "products.analytics",
            matches: ["products.analytics"],
        },
    ],
    customers: [
        {
            label: "All customers",
            icon: Users,
            route: "customers.index",
            matches: ["customers.index"],
        },
        {
            label: "Analytics",
            icon: BarChart3,
            route: "customers.analytics",
            matches: ["customers.analytics"],
        },
        {
            label: "Waiting for restock",
            icon: Hourglass,
            route: "customers.waiting",
            matches: ["customers.waiting"],
        },
    ],
    marketing: [
        {
            label: "Posts",
            icon: Newspaper,
            route: "posts.index",
            matches: ["posts.*"],
            permission: "posts",
        },
        { label: "Promotions",
            icon: Percent, route: "sales.index", matches: ["sales.*"] },
        // Ads is switched off for now; it will be worked on later.
        // {
        //     label: "Ads",
        //     route: "marketing.ads",
        //     matches: ["marketing.ads"],
        //     permission: "ads",
        // },
        { label: "Website", icon: Globe, route: "website.index", matches: ["website.*"] },
    ],
};

/** The routes of a section, for the sidebar and tab bar to know when the section is open. */
export function sectionRoutes(section: Section): string[] {
    return SECTIONS[section].flatMap((tab) => tab.matches);
}

/**
 * The tabs of a section, under the page title; `trailing` sits at the other end of the row (a period switch).
 * Plain links (each tab is its own page), styled like a segmented control.
 */
export function SectionTabs({
    section,
    trailing,
}: {
    section: Section;
    trailing?: ReactNode;
}) {
    const t = useT();
    const { can } = usePage().props;
    const tabs = SECTIONS[section].filter(
        (tab) => !tab.permission || can[tab.permission],
    );
    const reduceMotion = useReducedMotion();
    const items = useRef(new Map<string, HTMLLIElement>());
    const [pending, setPending] = useState<string | null>(null);
    const current = tabs.find((tab) =>
        tab.matches.some((name) => route().current(name)),
    )?.route;
    const selected = pending ?? current;
    const [pill, setPill] = useState<{ x: number; width: number } | null>(
        lastPill?.section === section ? lastPill : null,
    );

    useLayoutEffect(() => {
        const measure = () => {
            const item = selected ? items.current.get(selected) : undefined;

            if (item) {
                const next = { x: item.offsetLeft, width: item.offsetWidth };
                lastPill = { section, ...next };
                setPill(next);

                // On a narrow phone the row scrolls: keep the open tab fully visible.
                const nav = item.closest("nav");

                if (nav) {
                    const end = next.x + next.width + 8;

                    if (end > nav.scrollLeft + nav.clientWidth) {
                        nav.scrollLeft = end - nav.clientWidth;
                    } else if (next.x < nav.scrollLeft) {
                        nav.scrollLeft = next.x;
                    }
                }
            }
        };

        measure();

        const observer = new ResizeObserver(measure);
        items.current.forEach((item) => observer.observe(item));

        return () => observer.disconnect();
    }, [selected, section, tabs.length]);

    return (
        <div className="mb-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <nav
                aria-label={t("Sections")}
                className="material no-scrollbar min-w-0 max-w-full self-start overflow-x-auto rounded-xl border border-line p-1 shadow-card"
            >
                <ul className="relative flex w-max gap-1">
                    {pill && (
                        <motion.span
                            aria-hidden="true"
                            initial={false}
                            animate={{ x: pill.x, width: pill.width }}
                            transition={
                                reduceMotion ? { duration: 0 } : spring.default
                            }
                            className="absolute inset-y-0 left-0 rounded-lg bg-surface shadow-[0_1px_3px_rgb(0_0_0/0.12)] dark:bg-surface-3"
                        />
                    )}
                    {tabs.map((tab) => {
                        const active = tab.route === selected;

                        return (
                            <li
                                key={tab.route}
                                ref={(node) => {
                                    if (node) {
                                        items.current.set(tab.route, node);
                                    } else {
                                        items.current.delete(tab.route);
                                    }
                                }}
                            >
                                <Link
                                    href={route(tab.route)}
                                    prefetch={["mount", "hover", "click"]}
                                    aria-current={active ? "page" : undefined}
                                    onClick={() => setPending(tab.route)}
                                    className={cn(
                                        "relative flex h-10 items-center justify-center gap-2 rounded-lg px-3 text-footnote font-semibold whitespace-nowrap sm:px-4 transition-colors duration-150",
                                        active
                                            ? "text-fg"
                                            : "text-fg-2 hover:text-fg",
                                    )}
                                >
                                    <tab.icon
                                        className={cn("size-4.5 shrink-0", active ? "text-accent" : "text-fg-3")}
                                        strokeWidth={2.2}
                                        aria-hidden="true"
                                    />
                                    {t(tab.label)}
                                </Link>
                            </li>
                        );
                    })}
                </ul>
            </nav>
            {trailing}
        </div>
    );
}
