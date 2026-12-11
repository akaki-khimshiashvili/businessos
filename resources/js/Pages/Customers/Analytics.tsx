import {
    CustomerAnalytics,
    PeriodSwitch,
    type CustomerReport,
} from "@/Components/insights/Reports";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SectionTabs } from "@/Components/SectionTabs";
import { Ambient } from "@/Components/ui/Glass";
import { useT } from "@/lib/i18n";

/**
 * Customers → Analytics: who buys, who comes back, who is slipping away, and where buyers live.
 */
export default function CustomerAnalyticsPage({
    customers,
}: {
    customers: CustomerReport;
}) {
    const t = useT();

    return (
        <Page>
            <Ambient />
            <PageHeader title={t("Customers")} />
            <SectionTabs
                section="customers"
                trailing={
                    <PeriodSwitch
                        routeName="customers.analytics"
                        days={customers.days}
                        options={[
                            { value: 30, label: t("30 days") },
                            { value: 90, label: t("90 days") },
                            { value: 365, label: t("12 months") },
                        ]}
                    />
                }
            />
            <CustomerAnalytics report={customers} />
        </Page>
    );
}
