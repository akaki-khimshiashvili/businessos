import { Head, Link } from "@inertiajs/react";
import { Store } from "lucide-react";
import { EmptyState } from "@/Components/ui/EmptyState";
import { useT } from "@/lib/i18n";

export default function NoShop({ email }: { email: string | null }) {
    const t = useT();

    return (
        <>
            <Head title={t("No shop yet")} />
            <EmptyState
                icon={<Store />}
                title={t("You are not on a shop team")}
                description={t(
                    "Ask the shop owner to send you an invite link for :email.",
                    { email: email ?? "" },
                )}
                action={
                    <Link
                        href={route("logout")}
                        method="post"
                        as="button"
                        className="pressable rounded-xl bg-surface-2 px-5 py-3 text-callout font-semibold text-fg"
                    >
                        {t("Log out")}
                    </Link>
                }
            />
        </>
    );
}
