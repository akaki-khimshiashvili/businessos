import { AdsTab, type AdsPageProps } from "@/Components/insights/AdsTab";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SectionTabs } from "@/Components/SectionTabs";
import { Ambient } from "@/Components/ui/Glass";
import { useT } from "@/lib/i18n";

/**
 * Marketing → Ads: what to do about the shop's products and buyers, and what its Meta ads brought. Owners only.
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
            <SectionTabs section="marketing" />
            <AdsTab data={ads} />
        </Page>
    );
}
