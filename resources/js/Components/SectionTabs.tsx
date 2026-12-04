import { Link, usePage } from "@inertiajs/react";
import type { ReactNode } from "react";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

export type Section = "products" | "customers" | "marketing";

interface Tab {
    label: string;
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
            route: "products.index",
            matches: ["products.index"],
        },
        {
            label: "Categories",
            route: "products.categories.index",
            matches: ["products.categories.*"],
        },
        {
            label: "Analytics",
            route: "products.analytics",
            matches: ["products.analytics"],
        },
    ],
    customers: [
        {
            label: "All customers",
            route: "customers.index",
            matches: ["customers.index"],
        },
        {
            label: "Analytics",
            route: "customers.analytics",
            matches: ["customers.analytics"],
        },
        {
            label: "Waiting for restock",
            route: "customers.waiting",
            matches: ["customers.waiting"],
        },
    ],
    marketing: [
        { label: "Posts", route: "posts.index", matches: ["posts.*"], permission: "posts" },
        { label: "Promotions", route: "sales.index", matches: ["sales.*"] },
        {
            label: "Ads",
            route: "marketing.ads",
            matches: ["marketing.ads"],
            permission: "ads",
        },
        { label: "Website", route: "website.index", matches: ["website.*"] },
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

    return (
        <div className="mb-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <nav
                aria-label={t("Sections")}
                className="glass -mx-1 overflow-x-auto rounded-2xl p-1 sm:mx-0 [scrollbar-width:none]"
            >
                <ul className="flex min-w-max gap-0.5">
                    {tabs.map((tab) => {
                        const active = tab.matches.some((name) =>
                            route().current(name),
                        );

                        return (
                            <li key={tab.route} className="flex-1">
                                <Link
                                    href={route(tab.route)}
                                    prefetch="hover"
                                    aria-current={active ? "page" : undefined}
                                    className={cn(
                                        "flex h-10 items-center justify-center rounded-xl px-4 text-footnote font-semibold whitespace-nowrap transition-colors duration-150",
                                        active
                                            ? "bg-surface text-fg shadow-[0_1px_2px_rgb(0_0_0/0.08),inset_0_0_0_1px_var(--glass-well-edge)] dark:bg-white/10"
                                            : "text-fg-2 hover:text-fg",
                                    )}
                                >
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
