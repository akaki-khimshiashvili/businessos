import { ClipboardList, Plus } from "lucide-react";
import { PageHeader } from "@/Components/PageHeader";
import { LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { useT } from "@/lib/i18n";

export default function OrdersIndex() {
    const t = useT();

    return (
        <>
            <PageHeader title={t("Orders")} />
            <EmptyState
                icon={<ClipboardList />}
                title={t("No orders yet")}
                description={t(
                    'When a buyer says "I will take it", add the order here. Paste the chat and we fill in the rest.',
                )}
                action={
                    <LinkButton
                        href={route("orders.create")}
                        icon={<Plus className="size-5" />}
                    >
                        {t("New order")}
                    </LinkButton>
                }
            />
        </>
    );
}
