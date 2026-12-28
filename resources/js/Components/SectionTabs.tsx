import { Link, usePage } from "@inertiajs/react";
import { BarChart3, Flame, Globe, Hourglass, Newspaper, Package, Percent, Tags, Users, type LucideIcon } from "lucide-react";
import { motion, useReducedMotion } from "motion/react";
import { useLayoutEffect, useRef, useState, type ReactNode } from "react";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { spring } from "@/lib/motion";

/** Where the pill last was. Each tab is its own page, so the bar remounts: the new one starts here and glides to its tab. */
let lastPill: ({ section: Section } & Pill) | null = null;

interface Pill {
    x: number;
    y: number;
    width: number;
    height: number;
}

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
            label: "Leads",
            icon: Flame,
            route: "customers.leads",
            matches: ["customers.leads"],
            permission: "customers",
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
            permission: "customers",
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
    const [pill, setPill] = useState<Pill | null>(
        lastPill?.section === section ? lastPill : null,
    );

    useLayoutEffect(() => {
        const measure = () => {
            const item = selected ? items.current.get(selected) : undefined;

            if (item) {
                const next = { x: item.offsetLeft, y: item.offsetTop, width: item.offsetWidth, height: item.offsetHeight };
                lastPill = { section, ...next };
                setPill(next);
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
                className="min-w-0 max-w-full self-start rounded-xl bg-surface-2 p-1"
            >
                {/* Tabs that do not fit a narrow phone go to a second line: none is ever cut off. */}
                <ul className="relative flex flex-wrap gap-1">
                    {pill && (
                        <motion.span
                            aria-hidden="true"
                            initial={false}
                            animate={{ x: pill.x, y: pill.y, width: pill.width, height: pill.height }}
                            transition={
                                reduceMotion ? { duration: 0 } : spring.default
                            }
                            className="absolute top-0 left-0 rounded-lg bg-surface shadow-card dark:bg-surface-3"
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
                                        "relative flex h-9 items-center justify-center gap-2 rounded-lg px-3 text-footnote font-semibold whitespace-nowrap sm:px-4 transition-colors duration-150",
                                        active
                                            ? "text-fg"
                                            : "text-fg-2 hover:text-fg",
                                    )}
                                >
                                    <tab.icon
                                        className={cn("size-4.5 shrink-0", active ? "text-fg" : "text-fg-3")}
                                        strokeWidth={1.8}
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
