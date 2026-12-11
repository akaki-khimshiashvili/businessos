import { AdsTab, type AdsPageProps } from "@/Components/insights/AdsTab";
import { PeriodSwitch } from "@/Components/insights/Reports";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SectionTabs } from "@/Components/SectionTabs";
import { Ambient } from "@/Components/ui/Glass";
import { useT } from "@/lib/i18n";

/**
 * Marketing → Ads: the shop's Meta ads, what they brought, and the AI's advice on what to do next. Owners only.
 */
export default function AdsPage({ ads }: { ads: AdsPageProps }) {
    const t = useT();

    return (
        <Page>
            <Ambient />
            <PageHeader
                back={{
                    href: route("more"),
                    label: t("More"),
                    mobileOnly: true,
                }}
                title={t("Marketing")}
            />
            <SectionTabs
                section="marketing"
                trailing={
                    ads.report && (
                        <PeriodSwitch
                            routeName="marketing.ads"
                            days={ads.days}
                            options={ads.ranges.map((range) => ({
                                value: range,
                                label: t(":count days", { count: range }),
                            }))}
                        />
                    )
                }
            />
            <AdsTab data={ads} />
        </Page>
    );
}
