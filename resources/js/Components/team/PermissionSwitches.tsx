import { Globe, ShieldCheck, Store } from "lucide-react";
import type { ReactNode } from "react";
import { Toggle } from "@/Components/ui/Toggle";
import { useT } from "@/lib/i18n";
import { useHasBookings, useIsResponder } from "@/lib/shop";

/** One switch: what it is called, what it allows, where it applies and whether new staff get it. */
export interface PermissionInfo {
    key: string;
    label: string;
    description: string;
    area: "shop" | "website";
    default: boolean;
}

export type Permissions = Record<string, boolean>;

type Translate = ReturnType<typeof useT>;

/**
 * A staff member's access in a few words for their row: the first switches that are on, then how many more.
 */
export function accessSummary(permissions: Permissions, list: PermissionInfo[], t: Translate): string {
    const on = list.filter((permission) => permissions[permission.key]).map((permission) => permission.label);

    if (on.length === 0) {
        // Without a products switch (a clinic, an AI responder) there are no products to fall back to.
        return list.some((permission) => permission.key === "products") ? t("Sees products only") : t("No access switched on");
    }

    if (on.length === list.length) {
        return t("Can do everything you allow staff");
    }

    return on.length > 3 ? t(":list and :count more", { list: on.slice(0, 3).join(", "), count: on.length - 3 }) : on.join(", ");
}

/**
 * The owner's switches for one person, grouped by where they apply (in the shop, on the website), each with a
 * sentence on what it lets them see and do. What stays the owner's alone is said underneath.
 */
export function PermissionSwitches({
    permissions,
    list,
    onChange,
    doctor = false,
}: {
    permissions: Permissions;
    list: PermissionInfo[];
    onChange: (permissions: Permissions) => void;
    /** A doctor's few switches: their title says what they are about. */
    doctor?: boolean;
}) {
    const t = useT();
    const isClinic = useHasBookings();
    const isResponder = useIsResponder();
    const isShop = !isClinic && !isResponder;
    const website = list.filter((permission) => permission.area === "website");

    const set = (key: string, value: boolean) => onChange({ ...permissions, [key]: value });

    return (
        <div className="flex flex-col gap-5">
            <Area icon={isShop ? <Store className="size-4" aria-hidden="true" /> : <ShieldCheck className="size-4" aria-hidden="true" />} title={isShop ? t("In the shop") : doctor ? t("Besides their own calendar") : t("Access")}>
                {list
                    .filter((permission) => permission.area === "shop")
                    .map((permission) => (
                        <Toggle
                            key={permission.key}
                            checked={Boolean(permissions[permission.key])}
                            onChange={(value) => set(permission.key, value)}
                            label={permission.label}
                            description={permission.description}
                            className="py-2.5"
                        />
                    ))}
            </Area>
            {website.length > 0 && (
            <Area icon={<Globe className="size-4" aria-hidden="true" />} title={t("On the website")}>
                {website
                    .map((permission) => (
                        <Toggle
                            key={permission.key}
                            checked={Boolean(permissions[permission.key])}
                            onChange={(value) => set(permission.key, value)}
                            label={permission.label}
                            description={permission.description}
                            className="py-2.5"
                        />
                    ))}
            </Area>
            )}
            <p className="text-footnote leading-relaxed text-pretty text-fg-3">
                {doctor
                    ? t("A doctor never sees colleagues’ patients, only when colleagues are free. Always only you: clinic details, connected accounts, the team, the plan and payments.")
                    : isClinic
                    ? t("Always only you: clinic details, connected accounts, the team, the plan and payments.")
                    : isResponder
                      ? t("Always only you: business details, connected accounts, the team, the plan and payments.")
                      : t("Always only you: shop details, connected accounts, the team, the plan and payments.")}
            </p>
        </div>
    );
}

function Area({ icon, title, children }: { icon: ReactNode; title: string; children: ReactNode }) {
    return (
        <section className="flex flex-col">
            <h3 className="flex items-center gap-1.5 pb-1 text-footnote font-semibold text-fg-2">
                {icon}
                {title}
            </h3>
            <div className="flex flex-col divide-y divide-separator">{children}</div>
        </section>
    );
}
