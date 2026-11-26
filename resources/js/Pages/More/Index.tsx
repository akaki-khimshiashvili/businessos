import { usePage } from "@inertiajs/react";
import { Contact, LogOut, MessagesSquare, Plug, ShieldCheck, Sparkles, Store, Users } from "lucide-react";
import { PageHeader } from "@/Components/PageHeader";
import { LanguageSwitcher, ThemeSwitcher } from "@/Components/Preferences";
import { Group, Row } from "@/Components/ui/Group";
import { useT } from "@/lib/i18n";

export default function MoreIndex() {
    const t = useT();
    const { auth, shop, can } = usePage().props;
    const initials = (auth.user?.name ?? "?")
        .split(/\s+/)
        .map((part) => part[0])
        .slice(0, 2)
        .join("")
        .toUpperCase();

    return (
        <>
            <PageHeader title={t("More")} />

            <div className="flex flex-col gap-8 lg:grid lg:grid-cols-2 lg:items-start lg:gap-x-8 lg:gap-y-8">
                <div className="flex items-center gap-4 rounded-2xl bg-surface p-4 shadow-card lg:col-span-2 lg:p-5">
                    <span className="flex size-14 shrink-0 items-center justify-center rounded-full bg-accent-soft text-headline text-accent">
                        {initials}
                    </span>
                    <div className="min-w-0">
                        <p className="truncate text-headline text-fg">
                            {auth.user?.name}
                        </p>
                        <p className="truncate text-footnote text-fg-2">
                            {shop?.name} ·{" "}
                            {shop?.role === "owner" ? t("Owner") : t("Staff")}
                        </p>
                    </div>
                </div>

                <Group>
                    <Row
                        icon={<MessagesSquare />}
                        iconTint="bg-[#7088b0]"
                        label={t("Chats")}
                        detail={t("Buyer chats sorted by what they want")}
                        href={route("inbox.index")}
                    />
                    <Row
                        icon={<Contact />}
                        iconTint="bg-accent"
                        label={t("Customers")}
                        detail={t("Phones, addresses, refused deliveries")}
                        href={route("customers.index")}
                    />
                </Group>

                {(can.manageShop || can.manageTeam) && (
                    <Group title={t("Shop")}>
                        {can.manageShop && (
                            <Row
                                icon={<Store />}
                                iconTint="bg-[#ff9f0a]"
                                label={t("Shop details")}
                                href={route("settings.shop")}
                            />
                        )}
                        {can.manageShop && (
                            <Row
                                icon={<Plug />}
                                iconTint="bg-[linear-gradient(135deg,#f9a03f,#e0457b_55%,#8a3ab9)]"
                                label={t("Connected accounts")}
                                detail={t("Instagram and Facebook messages arrive by themselves")}
                                href={route("settings.channels")}
                            />
                        )}
                        {can.manageShop && (
                            <Row
                                icon={<Sparkles />}
                                iconTint="bg-[#7c5cff]"
                                label={t("Plan")}
                                detail={t("Your plan, AI chats this month, extra chats")}
                                href={route("settings.plan")}
                            />
                        )}
                        {can.manageTeam && (
                            <Row
                                icon={<Users />}
                                iconTint="bg-[#30b0c7]"
                                label={t("Team")}
                                detail={t("Invite staff, manage access")}
                                href={route("team.index")}
                            />
                        )}
                    </Group>
                )}

                <Group title={t("Preferences")}>
                    <Row
                        label={t("Language")}
                        trailing={<LanguageSwitcher className="w-32" />}
                    />
                    <Row
                        label={t("Appearance")}
                        trailing={<ThemeSwitcher className="w-32" />}
                    />
                </Group>

                <Group title={t("Account")}>
                    <Row
                        icon={<ShieldCheck />}
                        iconTint="bg-[#34c759]"
                        label={t("Account and security")}
                        detail={auth.user?.email}
                        href={route("account")}
                    />
                    <Row
                        icon={<LogOut />}
                        iconTint="bg-danger"
                        label={t("Log out")}
                        href={route("logout")}
                        method="post"
                        danger
                        trailing={<span />}
                    />
                </Group>
            </div>
        </>
    );
}
