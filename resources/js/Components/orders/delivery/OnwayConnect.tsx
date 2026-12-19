import { confirmDialog } from '@/Components/ui/Dialogs';
import { router, useForm } from '@inertiajs/react';
import { Check, ChevronDown, CircleAlert, CircleCheck, Copy, Eye, EyeOff, ExternalLink, Phone, Plug, Unplug } from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { buttonClasses, Button } from '@/Components/ui/Button';
import { TextField } from '@/Components/ui/TextField';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { OnwayRestrictions } from '../OnwayRestrictions';
import { CityCombobox } from './CityCombobox';
import type { OnwayCity } from './onwayCities';

export interface OnwayAccountInfo {
    username: string;
    /** Whether an API key is saved. The key itself never reaches the browser. */
    hasKey: boolean;
    pickupName: string;
    pickupPhone: string;
    pickupCity: string;
    pickupCityId: number | null;
    pickupAddress: string;
    pickupCompany: string | null;
    status: 'active' | 'error';
    lastError: string | null;
    /** Whether Onway bills the account by invoice; null until the connection is tested. */
    invoiceEnabled: boolean | null;
}

/** What a new account starts from: the shop's own details. */
export interface OnwayPrefill {
    name: string;
    company: string;
    phone: string;
    address: string;
    city: string;
    cityId: number | null;
}

const LOGIN_URL = 'https://onway.ge/login';
const REGISTER_URL = 'https://onway.ge/register';
const CONTACT_URL = 'https://onway.ge/contact';
const PHONE = '0322 00 48 48';

/** The message the owner sends to Onway to get the API username and key (and invoice and cash on delivery switched on). */
function accessMessage(locale: string, shop: string, owner: string): string {
    if (locale === 'ka') {
        return `გამარჯობა, მინდა API ინტეგრაციის გააქტიურება ჩემს ონვეის ანგარიშზე (შეკვეთის დამატება). გთხოვთ გამომიგზავნოთ API Username და Key. ასევე გთხოვთ ჩართოთ ინვოისით გადახდა (invoice) და ნაღდი ფულის აღება (COD) ჩემს ანგარიშზე.${shop ? `\nმაღაზია: ${shop}` : ''}${owner ? `\nსახელი: ${owner}` : ''}`;
    }

    return `Hello, I would like API integration (adding orders) activated on my Onway account. Please send me the API Username and Key. Please also enable invoice payment and cash on delivery (COD) on my account.${shop ? `\nShop: ${shop}` : ''}${owner ? `\nName: ${owner}` : ''}`;
}

function ExternalLinkButton({ href, children, icon }: { href: string; children: ReactNode; icon?: ReactNode }) {
    return (
        <a href={href} target="_blank" rel="noopener noreferrer" className={buttonClasses('secondary', 'sm')}>
            {icon}
            {children}
            {!icon && <ExternalLink className="size-3.5" aria-hidden="true" />}
        </a>
    );
}

/** One numbered step; a finished step shows a check instead of its number. */
function Step({ number, title, done, children }: { number: number; title: string; done: boolean; children: ReactNode }) {
    return (
        <li className="flex gap-3">
            <span className={cn('mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-full text-caption font-semibold', done ? 'bg-success text-white dark:text-[#06210f]' : 'bg-surface-3 text-fg-2')} aria-hidden="true">
                {done ? <Check className="size-3.5" /> : number}
            </span>
            <div className="flex min-w-0 flex-1 flex-col gap-3 pb-1">
                <h4 className="text-callout font-semibold text-fg">
                    {title}
                    {done && <span className="sr-only"> ({'✓'})</span>}
                </h4>
                {children}
            </div>
        </li>
    );
}

/**
 * Connecting Onway.ge as a short guided path: get an Onway account, ask Onway for the API login, paste it, check the pickup
 * address, and save and test in one press. Once connected, the first two steps fold away.
 */
export function OnwayConnect({ account, cities, prefill, shopName, ownerName }: { account: OnwayAccountInfo | null; cities: OnwayCity[]; prefill: OnwayPrefill; shopName: string; ownerName: string }) {
    const t = useT();
    const locale = useLocale();
    const [testing, setTesting] = useState(false);
    const [showKey, setShowKey] = useState(false);
    const [copied, setCopied] = useState(false);
    const form = useForm({
        username: account?.username ?? '',
        api_key: '',
        pickup_name: account?.pickupName ?? prefill.name,
        pickup_phone: account?.pickupPhone ?? prefill.phone,
        pickup_city_id: (account?.pickupCityId ?? prefill.cityId ?? '') as number | '',
        pickup_address: account?.pickupAddress ?? prefill.address,
        pickup_company: account?.pickupCompany ?? '',
        test: true,
    });

    const connected = account?.status === 'active' && account.pickupCityId !== null;
    const message = accessMessage(locale, shopName, ownerName);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(route('settings.delivery.update'), { preserveScroll: true, onSuccess: () => form.setData('api_key', '') });
    };

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(message);
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
        } catch {
            // The message stays on screen to be selected by hand.
        }
    };

    const disconnect = async () => {
        if (await confirmDialog({ message: t('Disconnect Onway.ge? Orders already sent keep their tracking numbers.'), confirmLabel: t('Disconnect') })) {
            router.delete(route('settings.delivery.destroy'), { preserveScroll: true });
        }
    };

    const getAccess = (
        <ol className="flex flex-col gap-4">
            <Step number={1} title={t('Get your Onway account')} done={account !== null}>
                <p className="text-footnote text-fg-2">{t('Already have an Onway account? Just log in. No account yet? Register: it is free.')}</p>
                <div className="flex flex-wrap gap-2">
                    <ExternalLinkButton href={LOGIN_URL}>{t('Log in to Onway')}</ExternalLinkButton>
                    <ExternalLinkButton href={REGISTER_URL}>{t('Register')}</ExternalLinkButton>
                </div>
            </Step>
            <Step number={2} title={t('Ask Onway for API access')} done={account?.hasKey === true}>
                <p className="text-footnote text-fg-2">{t('Onway gives you the API username and key itself, by phone or through your account manager. Send them this message.')}</p>
                <pre className="rounded-lg bg-surface-2 p-3 font-sans text-footnote whitespace-pre-wrap text-fg">{message}</pre>
                <div className="flex flex-wrap gap-2">
                    <Button type="button" size="sm" variant="secondary" onClick={copy} icon={copied ? <Check className="size-4" /> : <Copy className="size-4" />}>
                        {copied ? t('Copied') : t('Copy message')}
                    </Button>
                    <a href="tel:+995322004848" className={buttonClasses('secondary', 'sm')}>
                        <Phone className="size-4" aria-hidden="true" />
                        {t('Call :phone', { phone: PHONE })}
                    </a>
                    <ExternalLinkButton href={CONTACT_URL}>{t('Contact form')}</ExternalLinkButton>
                </div>
                <p className="text-footnote text-fg-3">{t('Onway answers Monday to Friday 10:00–19:00 and Saturday 10:00–14:00.')}</p>
            </Step>
        </ol>
    );

    const result = account && (
        <div role="status" className={cn('flex flex-col gap-1 rounded-xl px-4 py-3 text-footnote', account.status === 'active' ? 'bg-success-soft text-success' : 'bg-danger-soft text-danger')}>
            {account.status === 'active' ? (
                <>
                    <p className="flex items-center gap-2 font-semibold">
                        <CircleCheck className="size-4 shrink-0" aria-hidden="true" />
                        {t('Connected')}: {account.invoiceEnabled === null ? t('Invoice billing: not checked yet') : account.invoiceEnabled ? t('Invoice billing: enabled') : t('Invoice billing: not enabled')}
                    </p>
                    {account.invoiceEnabled === false && <p className="text-pretty">{t('Cash on delivery orders need it. Ask Onway to enable invoice payment, then test the connection again.')}</p>}
                    {account.pickupCityId === null && <p className="text-pretty">{t('Pick the pickup city from Onway’s list and save.')}</p>}
                </>
            ) : (
                <>
                    <p className="flex items-center gap-2 font-semibold">
                        <CircleAlert className="size-4 shrink-0" aria-hidden="true" />
                        {t('Onway did not accept the login')}
                    </p>
                    {account.lastError && <p className="text-pretty">{account.lastError}</p>}
                    <p className="text-pretty">{t('Check the username and key with Onway.')}</p>
                </>
            )}
        </div>
    );

    const settingsForm = (
        <form onSubmit={submit} className="flex flex-col gap-4">
            <ol className="flex flex-col gap-4">
                <Step number={3} title={t('Paste your keys')} done={account?.hasKey === true}>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <TextField label={t('Username')} value={form.data.username} onChange={(event) => form.setData('username', event.target.value)} error={form.errors.username} autoCapitalize="none" autoCorrect="off" spellCheck={false} />
                        <TextField
                            label={t('API key')}
                            type={showKey ? 'text' : 'password'}
                            value={form.data.api_key}
                            onChange={(event) => form.setData('api_key', event.target.value)}
                            error={form.errors.api_key}
                            hint={account?.hasKey ? t('A key is saved. Leave this empty to keep it.') : undefined}
                            autoComplete="off"
                            autoCapitalize="none"
                            autoCorrect="off"
                            spellCheck={false}
                            trailing={
                                <button type="button" onClick={() => setShowKey((shown) => !shown)} aria-label={showKey ? t('Hide key') : t('Show key')} className="mr-1 flex size-10 items-center justify-center rounded-lg text-fg-3 hover:text-fg">
                                    {showKey ? <EyeOff className="size-4.5" /> : <Eye className="size-4.5" />}
                                </button>
                            }
                        />
                    </div>
                </Step>
                <Step number={4} title={t('Pickup address')} done={account !== null && account.pickupCityId !== null}>
                    <p className="text-footnote text-fg-2">{t('Where Onway collects parcels. This is the sender on every parcel.')}</p>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <TextField label={t('Contact name')} value={form.data.pickup_name} onChange={(event) => form.setData('pickup_name', event.target.value)} error={form.errors.pickup_name} />
                        <TextField label={t('Phone')} type="tel" inputMode="tel" value={form.data.pickup_phone} onChange={(event) => form.setData('pickup_phone', event.target.value)} error={form.errors.pickup_phone} hint={t('A 9-digit mobile number, like 599 12 34 56.')} />
                        <CityCombobox
                            label={t('City')}
                            cities={cities}
                            value={form.data.pickup_city_id === '' ? null : form.data.pickup_city_id}
                            onChange={(city) => form.setData('pickup_city_id', city.id)}
                            error={form.errors.pickup_city_id}
                        />
                        <TextField label={t('Address')} value={form.data.pickup_address} onChange={(event) => form.setData('pickup_address', event.target.value)} error={form.errors.pickup_address} />
                        <TextField label={t('Company (optional)')} value={form.data.pickup_company} onChange={(event) => form.setData('pickup_company', event.target.value)} error={form.errors.pickup_company} hint={t('Only for legal entities.')} className="sm:col-span-2" />
                    </div>
                </Step>
            </ol>
            <div>
                <Button type="submit" loading={form.processing} icon={<Plug className="size-4.5" />}>
                    {t('Save and test connection')}
                </Button>
            </div>
        </form>
    );

    return (
        <div className="flex flex-col gap-4">
            {account && (
                <div className="flex flex-col gap-3">
                    <div className="flex flex-col gap-1 rounded-xl bg-surface-2 px-4 py-3 text-footnote text-fg-2">
                        <p className="text-pretty">{t('Delivery fees: billed to you by Onway (invoice). Buyers never pay Onway.')}</p>
                    </div>
                    {result}
                    <div className="flex flex-wrap gap-2">
                        <Button type="button" size="sm" variant="secondary" loading={testing} icon={<CircleCheck className="size-4" />} onClick={() => router.post(route('settings.delivery.test'), {}, { preserveScroll: true, onStart: () => setTesting(true), onFinish: () => setTesting(false) })}>
                            {t('Test connection')}
                        </Button>
                        <Button type="button" size="sm" variant="danger-soft" icon={<Unplug className="size-4" />} onClick={disconnect}>
                            {t('Disconnect')}
                        </Button>
                    </div>
                </div>
            )}

            {connected ? (
                <>
                    <Folded title={t('Don’t have your keys yet?')}>{getAccess}</Folded>
                    <Folded title={t('Connection settings')}>{settingsForm}</Folded>
                </>
            ) : (
                <>
                    {getAccess}
                    {settingsForm}
                </>
            )}

            <OnwayRestrictions />
        </div>
    );
}

/** A closed-by-default disclosure for what a connected shop rarely needs. */
function Folded({ title, children }: { title: string; children: ReactNode }) {
    return (
        <details className="group rounded-xl bg-surface-2">
            <summary className="flex min-h-12 cursor-pointer list-none items-center justify-between gap-3 rounded-xl px-4 py-3 text-callout font-medium text-fg marker:content-none focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent [&::-webkit-details-marker]:hidden">
                <span>{title}</span>
                <ChevronDown className="size-4.5 shrink-0 text-fg-3 transition-transform duration-200 group-open:rotate-180 motion-reduce:transition-none" aria-hidden="true" />
            </summary>
            <div className="px-4 pb-4">{children}</div>
        </details>
    );
}
