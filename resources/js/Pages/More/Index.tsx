import { usePage } from "@inertiajs/react";
import {
    BookOpen,
    History,
    CalendarClock,
    Bot,
    CalendarCog,
    CircleHelp,
    FileText,
    Gauge,
    LifeBuoy,
    ListChecks,
    LogOut,
    Megaphone,
    MessagesSquare,
    Plug,
    Shield,
    ShieldCheck,
    Sparkles,
    Store,
    Globe,
    Truck,
    UserRound,
    Users,
    Wallet,
} from "lucide-react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { LanguageSwitcher, ThemeSwitcher } from "@/Components/Preferences";
import { Group, Row } from "@/Components/ui/Group";
import { useT } from "@/lib/i18n";

export default function MoreIndex() {
    const t = useT();
    const { auth, shop, can, features } = usePage().props;
    // The booking engine: a clinic or an appointments business (their words come through t()).
    const isClinic = shop?.businessType === "clinic" || shop?.businessType === "appointments";
    const isResponder = shop?.businessType === "responder";
    // A clinic's doctor opens only their calendar, their account and the help.
    const isDoctor = shop?.role === "doctor";
    const initials = (auth.user?.name ?? "?")
        .split(/\s+/)
        .map((part) => part[0])
        .slice(0, 2)
        .join("")
        .toUpperCase();

    return (
        <Page>
            <PageHeader title={t("More")} />

            {/* Phones: one column. Desktop: the shop on the left, help and account on the right. */}
            <div className="flex flex-col gap-8 lg:grid lg:grid-cols-2 lg:items-start">
                <div className="flex items-center gap-4 rounded-xl bg-surface p-4 shadow-card lg:col-span-2 lg:p-5">
                    <span className="flex size-14 shrink-0 items-center justify-center rounded-full bg-accent-soft text-headline text-accent">
                        {initials}
                    </span>
                    <div className="min-w-0">
                        <p className="truncate text-headline text-fg">
                            {auth.user?.name}
                        </p>
                        <p className="truncate text-footnote text-fg-2">
                            {shop?.name} ·{" "}
                            {shop?.role === "owner" ? t("Owner") : isDoctor ? t("Doctor") : isClinic ? t("Operator") : t("Staff")}
                        </p>
                    </div>
                </div>

                <div className="contents lg:flex lg:flex-col lg:gap-8">
                {/* A doctor's own calendar settings (also for an owner who treats). */}
                {isClinic && (isDoctor || shop?.doctorId != null) && (
                <Group className={isDoctor ? undefined : "lg:hidden"}>
                    <Row
                        icon={<CalendarClock />}
                        iconTint="bg-[#0ea5a4]"
                        label={t("Profile")}
                        detail={t("Working days, hours and how patients book you")}
                        href={route("my-schedule")}
                    />
                </Group>
                )}
                {/* The sections that are in the desktop sidebar but not in the phone tab bar. */}
                {isClinic && !isDoctor && (
                <Group className="lg:hidden">
                    {(
                        <Row
                            icon={<UserRound />}
                            label={t("Doctors")}
                            detail={t("Hours, time off and logins")}
                            href={route("doctors.index")}
                        />
                    )}
                    {can.chats && (
                        <Row
                            icon={<History />}
                            label={t("Booking chats")}
                            detail={t("Chats visits were booked in, to write back if something changes")}
                            href={route("booking-chats.index")}
                        />
                    )}
                    <Row
                        icon={<BookOpen />}
                        label={t("AI knowledge")}
                        detail={t("What you want patients to be told")}
                        href={route("knowledge.index")}
                    />
                </Group>
                )}
                {isResponder && can.posts && (
                <Group className="lg:hidden">
                    <Row
                        icon={<Megaphone />}
                        iconTint="bg-[#e0457b]"
                        label={t("Posts")}
                        detail={t("Publish on Instagram and Facebook, and see how posts did")}
                        href={route("posts.index")}
                    />
                </Group>
                )}
                {!isClinic && !isResponder && (
                <Group className="lg:hidden">
                    {can.chats && (
                        <Row
                            icon={<MessagesSquare />}
                            iconTint="bg-[#7088b0]"
                            label={t("Chats")}
                            detail={t("Messages from Instagram and Facebook")}
                            href={route("inbox.index")}
                        />
                    )}
                    {shop?.role === "owner" && can.customers && (
                        <Row
                            icon={<Users />}
                            iconTint="bg-[#0ea5a4]"
                            label={t("Customers")}
                            href={route("customers.index")}
                        />
                    )}
                    <Row
                        icon={<Megaphone />}
                        iconTint="bg-[#e0457b]"
                        label={t("Marketing")}
                        detail={t(
                            "Posts, promotions and your website",
                        )}
                        href={route("marketing")}
                    />
                    {can.viewFinancials && (
                        <Row
                            icon={<Wallet />}
                            iconTint="bg-[#30a46c]"
                            label={t("Money")}
                            detail={t("Income, profit and expenses")}
                            href={route("money.index")}
                        />
                    )}
                </Group>
                )}

                {(can.manageShop || can.manageTeam) && (
                    <Group title={isClinic ? t("Clinic") : isResponder ? t("Business") : t("Shop")}>
                        {can.manageShop && !isClinic && !isResponder && (
                            <Row
                                icon={<ListChecks />}
                                iconTint="bg-[#34c759]"
                                label={t("First steps")}
                                detail={t("Show the setup checklist again")}
                                href={route("start.restart")}
                                method="post"
                            />
                        )}
                        {can.manageShop && isClinic && (
                            <Row
                                icon={<CalendarCog />}
                                label={t("Booking settings")}
                                detail={t("Opening hours, holidays and booking rules")}
                                href={route("booking.settings")}
                            />
                        )}
                        {can.manageShop && isClinic && (
                            <Row
                                icon={<Globe />}
                                iconTint="bg-[#0a84ff]"
                                label={t("Website")}
                                detail={t("Your clinic’s own page with a Book button")}
                                href={route("clinic-website.index")}
                            />
                        )}
                        {can.manageShop && (
                            <Row
                                icon={<Bot />}
                                label={t("AI assistant")}
                                detail={t("Switch it on or off, see its limits and set what it says.")}
                                href={route("settings.ai")}
                            />
                        )}
                        {can.manageShop && (
                            <Row
                                icon={<Store />}
                                iconTint="bg-[#ff9f0a]"
                                label={isClinic ? t("Clinic details") : isResponder ? t("Business details") : t("Shop details")}
                                href={route("settings.shop")}
                            />
                        )}
                        {can.manageShop && (
                            <Row
                                icon={<Plug />}
                                iconTint="bg-[linear-gradient(135deg,#f9a03f,#e0457b_55%,#8a3ab9)]"
                                label={t("Connected accounts")}
                                detail={t(
                                    "Instagram and Facebook messages arrive by themselves",
                                )}
                                href={route("settings.channels")}
                            />
                        )}
                        {/* Delivery services are switched off for now (config/features.php); the row comes back with the flag. */}
                        {features.deliveryServices && can.manageShop && !isClinic && !isResponder && (
                            <Row
                                icon={<Truck />}
                                iconTint="bg-[#0ea5a4]"
                                label={t("Delivery")}
                                detail={t("Couriers and how orders reach your buyers")}
                                href={route("settings.delivery")}
                            />
                        )}
                        {can.manageShop && (
                            <Row
                                icon={<Sparkles />}
                                iconTint="bg-[#7c5cff]"
                                label={t("Plan")}
                                detail={t(
                                    "Your plan and payments",
                                )}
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

                {auth.user?.isAdmin && (
                    <Group title="BusinessOS">
                        <Row
                            icon={<Gauge />}
                            iconTint="bg-[#1c1c1e]"
                            label="Admin panel"
                            detail="Shops, payments and website health"
                            href={route("admin.overview")}
                        />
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

                </div>

                <div className="contents lg:flex lg:flex-col lg:gap-8">
                <Group title={t("Help")}>
                    <Row
                        icon={<CircleHelp />}
                        label={t("Help center")}
                        detail={t("Answers to common questions, step by step.")}
                        href={route("help.index")}
                    />
                    {!isDoctor && (
                    <>
                    <Row
                        icon={<BookOpen />}
                        iconTint="bg-[#34c759]"
                        label={t("Setup guide")}
                        detail={t(
                            "Connect Instagram and Facebook, step by step",
                        )}
                        href={route("guide")}
                    />
                    <Row
                        icon={<LifeBuoy />}
                        iconTint="bg-[#0a84ff]"
                        label={t("Help and ideas")}
                        detail={t(
                            "Ask for help, report a problem or suggest a feature",
                        )}
                        href={route("support.index")}
                    />
                    </>
                    )}
                </Group>

                <Group title={t("Legal")}>
                    <Row
                        icon={<Shield />}
                        iconTint="bg-[#30b0c7]"
                        label={t("Privacy Policy")}
                        href={route("legal.privacy")}
                    />
                    <Row
                        icon={<FileText />}
                        iconTint="bg-[#8e8e93]"
                        label={t("Terms of Service")}
                        detail={t(
                            "Terms, data processing agreement, data deletion",
                        )}
                        href={route("legal.terms")}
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
            </div>
        </Page>
    );
}
