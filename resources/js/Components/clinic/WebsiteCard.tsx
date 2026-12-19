import { confirmDialog } from '@/Components/ui/Dialogs';
import { router, useForm, usePoll } from '@inertiajs/react';
import { Check, CircleAlert, Copy, ExternalLink, Globe, Paintbrush, PowerOff, Rocket } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import { AddressField, useAddressAvailability } from '@/Components/clinic/AddressField';
import { DesignPicker, type ClinicDesign } from '@/Components/clinic/DesignPicker';
import { Button, buttonClasses } from '@/Components/ui/Button';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

type Status = 'draft' | 'publishing' | 'live' | 'failed' | 'offline';

export interface ClinicWebsiteData {
    subdomain: string;
    url: string | null;
    status: Status;
    isPublic: boolean;
    error: string | null;
    publishedAt: string | null;
    tagline: string;
    about: string;
}

export interface ClinicWebsitePanel {
    canManage: boolean;
    /** The saved design (the first one before the first deploy). */
    template: string;
    /** The design that is online now; null before the first deploy. */
    publishedTemplate: string | null;
    templates: ClinicDesign[];
    /** Null until the first deploy. */
    website: ClinicWebsiteData | null;
    /** The address the clinic's name makes (before the first deploy). */
    suggestion: string | null;
    bookingUrl: string | null;
    host: { key: 'netlify' | 'local'; pattern: string };
    /** The website editor (the Studio); absent until the server provides it. */
    studioUrl?: string | null;
}

const STATUS: Record<Status, { label: string; className: string }> = {
    draft: { label: 'Not published yet', className: 'bg-surface-2 text-fg-2' },
    publishing: { label: 'Publishing…', className: 'bg-accent-soft text-accent' },
    live: { label: 'Live', className: 'bg-success-soft text-success' },
    failed: { label: 'Last publish failed', className: 'bg-danger-soft text-danger' },
    offline: { label: 'Offline', className: 'bg-warning-soft text-warning' },
};

/**
 * The clinic's website: the address, the Deploy website button (it saves the address and puts the site online), and how
 * it went. Shown on the Website page and in Booking settings. `only` names the page prop that holds the panel, so the
 * page can refresh just that while the site goes online.
 */
export function ClinicWebsiteCard({ panel, only }: { panel: ClinicWebsitePanel; only: string }) {
    const t = useT();
    const { website, host, canManage } = panel;
    const form = useForm({ subdomain: website?.subdomain ?? panel.suggestion ?? '' });
    const [copied, setCopied] = useState(false);
    // Before the first deploy the choice only lives here; on a site that exists it is saved at once.
    const [design, setDesign] = useState(panel.template);
    useEffect(() => setDesign(panel.template), [panel.template]);
    const designChanged = website !== null && panel.publishedTemplate !== null && design !== panel.publishedTemplate;
    const [prefix, suffix] = host.pattern.split('{name}');
    const name = form.data.subdomain.replace(/^-+|-+$/g, '');
    const unchanged = website !== null && name === website.subdomain;
    const publishing = website?.status === 'publishing';
    const live = !!website?.isPublic && !publishing;
    const status = website ? STATUS[website.status] : null;
    const address = website?.url ?? prefix + name + suffix;

    // While it is going online, the page checks every few seconds how it went, then stops.
    const { start, stop } = usePoll(2500, { only: [only, 'template', 'publishedTemplate'] }, { autoStart: false });

    useEffect(() => {
        if (publishing) {
            start();
        } else {
            stop();
        }
    }, [publishing, start, stop]);

    const { availability, alternatives } = useAddressAvailability(name, unchanged);

    const deploy = (event: FormEvent) => {
        event.preventDefault();
        form.transform(() => ({ subdomain: name, template: design }));
        form.post(route('clinic-website.publish'), { preserveScroll: true });
    };

    const chooseDesign = (value: string) => {
        const previous = design;
        setDesign(value);

        if (website !== null && value !== previous) {
            router.put(route('clinic-website.template'), { template: value }, { preserveScroll: true, only: [only, 'template', 'publishedTemplate'], onError: () => setDesign(previous) });
        }
    };

    const copy = async () => {
        await navigator.clipboard.writeText(address);
        setCopied(true);
        window.setTimeout(() => setCopied(false), 1800);
    };

    const takeOffline = async () => {
        if (await confirmDialog({ message: t('Take the website offline? Buyers will see that it is closed for now.'), confirmLabel: t('Take offline') })) {
            router.post(route('clinic-website.offline'), {}, { preserveScroll: true });
        }
    };

    const studioHref = panel.studioUrl ?? null;

    return (
        <section className="flex flex-col gap-5 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            <div className="flex items-center justify-between gap-3">
                <div className="flex items-center gap-3">
                    <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-accent-soft text-accent">
                        <Globe className="size-5" />
                    </span>
                    <div>
                        <h2 className="text-headline text-fg">{t('Your website')}</h2>
                        <p className="text-footnote text-pretty text-fg-3">{t('Services, doctors and a Book button, online in one click.')}</p>
                    </div>
                </div>
                {status && (
                    <span className={cn('flex h-7 shrink-0 items-center gap-1.5 rounded-full px-3 text-footnote font-semibold', status.className)}>
                        {website?.status === 'live' && <span className="size-1.5 rounded-full bg-current" aria-hidden="true" />}
                        {t(status.label)}
                    </span>
                )}
            </div>

            {live && website && (
                <div className="flex flex-col gap-3 rounded-xl bg-success-soft px-4 py-3">
                    <div className="min-w-0">
                        <p className="text-footnote font-medium text-success">{t('Your website is live')}</p>
                        <p className="mt-0.5 text-headline break-all text-fg">{address.replace(/^https?:\/\//, '')}</p>
                        {website.publishedAt && <p className="mt-0.5 text-footnote text-fg-3">{t('Published :time', { time: website.publishedAt })}</p>}
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <a href={address} target="_blank" rel="noopener" className="pressable inline-flex h-9 items-center gap-1.5 rounded-lg bg-surface px-3.5 text-footnote font-semibold text-fg shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3">
                            <ExternalLink className="size-4" />
                            {t('Open site')}
                        </a>
                        <Button variant="secondary" size="sm" onClick={copy} icon={copied ? <Check className="size-4" /> : <Copy className="size-4" />}>
                            {copied ? t('Link copied') : t('Copy link')}
                        </Button>
                    </div>
                </div>
            )}

            {website?.status === 'failed' && website.error && (
                <p className="flex gap-2 rounded-xl bg-danger-soft px-4 py-3 text-footnote text-pretty text-danger">
                    <CircleAlert className="mt-0.5 size-4 shrink-0" />
                    {website.error}
                </p>
            )}

            {canManage && studioHref && (
                <a href={studioHref} className={buttonClasses('secondary', 'lg', true, 'gap-2')}>
                    <Paintbrush className="size-4.5" />
                    {t('Customize your website')}
                </a>
            )}

            {canManage ? (
                <form onSubmit={deploy} className="flex flex-col gap-3" noValidate>
                    <DesignPicker designs={panel.templates} value={design} onSelect={chooseDesign} />
                    <AddressField value={form.data.subdomain} onChange={(value) => form.setData('subdomain', value)} suffix={suffix} showSuffix={host.key === 'netlify'} availability={availability} alternatives={alternatives} error={form.errors.subdomain} />
                    {website?.isPublic && !unchanged && <p className="px-1 text-footnote text-pretty text-warning">{t('Changing it breaks the old link: links already shared in chats and posts stop working.')}</p>}
                    <Button type="submit" size="lg" fullWidth loading={publishing || form.processing} disabled={name.length < 3 || availability === 'taken'} icon={<Rocket className="size-4.5" />}>
                        {website === null ? t('Deploy website') : website.status === 'failed' ? t('Try again') : t('Publish changes')}
                    </Button>
                    {designChanged && <p className="px-1 text-footnote text-pretty text-warning">{t('Your new design is not online yet.')}</p>}
                    <p className="px-1 text-footnote text-pretty text-fg-3">
                        {panel.bookingUrl
                            ? t('The Book buttons open your booking page: :url. Services, prices and doctors on the website follow your calendar by themselves.', { url: panel.bookingUrl.replace(/^https?:\/\//, '') })
                            : t('The Book buttons open your booking page, which is switched on for you when you deploy.')}
                    </p>
                    {website?.isPublic && website.status !== 'offline' && (
                        <Button type="button" variant="ghost" size="sm" onClick={takeOffline} icon={<PowerOff className="size-4" />} className="self-start text-fg-2">
                            {t('Take offline')}
                        </Button>
                    )}
                </form>
            ) : (
                <p className="text-footnote text-fg-3">{t('Only the owner can change the website.')}</p>
            )}
        </section>
    );
}
