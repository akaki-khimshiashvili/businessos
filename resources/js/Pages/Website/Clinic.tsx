import { ClinicWebsiteCard, type ClinicWebsitePanel } from '@/Components/clinic/WebsiteCard';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { useT } from '@/lib/i18n';

/** The clinic's own website: the same card as in Booking settings, with the Studio button. */
export default function ClinicWebsite(props: ClinicWebsitePanel) {
    const t = useT();

    return (
        <Page narrow className="pb-16">
            <PageHeader title={t('Website')} subtitle={t('Your clinic’s own page with services, doctors and a Book button')} back={{ href: route('more'), label: t('More'), mobileOnly: true }} />
            <div className="flex flex-col gap-6">
                <ClinicWebsiteCard panel={props} only="website" />
            </div>
        </Page>
    );
}
