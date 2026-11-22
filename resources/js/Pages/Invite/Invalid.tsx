import { Head } from "@inertiajs/react";
import { LinkIcon } from "lucide-react";
import { LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { useT } from "@/lib/i18n";

export default function Invalid() {
    const t = useT();

    return (
        <>
            <Head title={t("Invite not valid")} />
            <EmptyState
                icon={<LinkIcon />}
                title={t("This invite is no longer valid")}
                description={t(
                    "It may have expired, been used or been cancelled. Ask the shop owner for a new link.",
                )}
                action={
                    <LinkButton href={route("login")} variant="secondary">
                        {t("Go to log in")}
                    </LinkButton>
                }
            />
        </>
    );
}
