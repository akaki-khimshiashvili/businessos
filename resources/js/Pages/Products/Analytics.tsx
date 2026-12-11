import {
    PeriodSwitch,
    ProductAnalytics,
    type ProductReport,
} from "@/Components/insights/Reports";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SectionTabs } from "@/Components/SectionTabs";
import { Ambient } from "@/Components/ui/Glass";
import { useT } from "@/lib/i18n";

/**
 * Products → Analytics: what sells and earns, what people want but don't buy, what to restock or clear out.
 */
export default function ProductAnalyticsPage({
    products,
}: {
    products: ProductReport;
}) {
    const t = useT();

    return (
        <Page>
            <Ambient />
            <PageHeader title={t("Products")} />
            <SectionTabs
                section="products"
                trailing={
                    <PeriodSwitch
                        routeName="products.analytics"
                        days={products.days}
                        options={[
                            { value: 30, label: t("30 days") },
                            { value: 90, label: t("90 days") },
                            { value: 365, label: t("12 months") },
                        ]}
                    />
                }
            />
            <ProductAnalytics report={products} />
        </Page>
    );
}
