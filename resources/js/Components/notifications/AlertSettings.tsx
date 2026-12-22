import { router } from '@inertiajs/react';
import { BellRing, CalendarCheck, ChevronLeft, PackageCheck, MessageCircle, Volume1, Volume2, VolumeX } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/Components/ui/Button';
import { Toggle } from '@/Components/ui/Toggle';
import { showToast } from '@/Components/ui/Toaster';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import { useHasBookings } from '@/lib/shop';
import { desktopNotificationsSupported, playChatSound, setAlertPrefs, useAlertPrefs, type ChatSound } from './useChatSounds';

type Permission = NotificationPermission | 'unsupported';

function currentPermission(): Permission {
    return desktopNotificationsSupported() ? Notification.permission : 'unsupported';
}

/**
 * How this device alerts the team about buyers' messages and ready orders: sound on or off and how loud, desktop
 * notifications while the app is minimised, and test alerts to check it all works.
 */
export function AlertSettings({ onBack }: { onBack: () => void }) {
    const t = useT();
    const isClinic = useHasBookings();
    const prefs = useAlertPrefs();
    const [permission, setPermission] = useState<Permission>(currentPermission);
    const [testing, setTesting] = useState<ChatSound | null>(null);

    // The permission may change in the browser's own settings while this is open.
    useEffect(() => {
        const refresh = () => setPermission(currentPermission());
        window.addEventListener('focus', refresh);

        return () => window.removeEventListener('focus', refresh);
    }, []);

    const turnDesktopOn = async (on: boolean) => {
        setAlertPrefs({ desktop: on });

        if (on && permission === 'default') {
            setPermission(await Notification.requestPermission());
        }
    };

    const sendTest = (sound: ChatSound) => {
        setTesting(sound);
        router.post(
            route('notifications.test-alert'),
            { sound },
            {
                preserveScroll: true,
                preserveState: true,
                only: ['notifications'],
                onSuccess: () => showToast({ message: t('Test alert in 5 seconds'), detail: t('Minimize the browser now to check it arrives.') }),
                onFinish: () => window.setTimeout(() => setTesting(null), 5000),
            },
        );
    };

    const VolumeIcon = !prefs.sound || prefs.volume === 0 ? VolumeX : prefs.volume < 0.5 ? Volume1 : Volume2;
    const percent = Math.round(prefs.volume * 100);

    return (
        <div className="flex flex-col gap-5">
            <button
                type="button"
                onClick={onBack}
                className="pressable -ml-1 inline-flex h-8 w-fit items-center gap-1 rounded-full pr-3 pl-1.5 text-footnote font-semibold text-accent hover:bg-accent-soft"
            >
                <ChevronLeft className="size-4.5" aria-hidden="true" />
                {t('Notifications')}
            </button>

            <section className="flex flex-col gap-1 rounded-xl bg-surface-2 px-4 py-2 shadow-[inset_0_0_0_1px_var(--line)]">
                <Toggle
                    checked={prefs.sound}
                    onChange={(sound) => setAlertPrefs({ sound })}
                    label={t('Play sounds')}
                    description={t('A chime when a chat needs you, a different sound for orders ready to confirm.')}
                />

                <div className={cn('flex flex-col gap-2 border-t border-separator py-3 transition-opacity duration-150', !prefs.sound && 'pointer-events-none opacity-45')}>
                    <div className="flex items-center justify-between gap-3">
                        <label htmlFor="alert-volume" className="text-callout text-fg">
                            {t('Volume')}
                        </label>
                        <span className="text-footnote font-semibold text-fg-2 tabular-nums">{percent}%</span>
                    </div>
                    <div className="flex items-center gap-3">
                        <VolumeIcon className="size-5 shrink-0 text-fg-3" aria-hidden="true" />
                        <input
                            id="alert-volume"
                            type="range"
                            min={0}
                            max={100}
                            step={5}
                            value={percent}
                            disabled={!prefs.sound}
                            onChange={(event) => setAlertPrefs({ volume: Number(event.target.value) / 100 })}
                            // Let go of the slider: hear the new loudness.
                            onPointerUp={() => playChatSound('message')}
                            onKeyUp={() => playChatSound('message')}
                            className="h-6 min-w-0 flex-1 cursor-pointer accent-accent"
                        />
                    </div>
                    <div className="flex flex-wrap gap-2 pt-1">
                        <Button variant="secondary" size="sm" icon={<MessageCircle className="size-4" />} onClick={() => playChatSound('message')}>
                            {t('New message')}
                        </Button>
                        <Button variant="secondary" size="sm" icon={isClinic ? <CalendarCheck className="size-4" /> : <PackageCheck className="size-4" />} onClick={() => playChatSound('order')}>
                            {isClinic ? t('Appointment booked') : t('Order ready')}
                        </Button>
                    </div>
                </div>
            </section>

            <section className="flex flex-col gap-1 rounded-xl bg-surface-2 px-4 py-2 shadow-[inset_0_0_0_1px_var(--line)]">
                {permission === 'unsupported' ? (
                    <p className="py-3 text-footnote text-fg-2">{t('This browser cannot show desktop notifications.')}</p>
                ) : (
                    <>
                        <Toggle
                            checked={prefs.desktop && permission !== 'denied'}
                            onChange={(on) => void turnDesktopOn(on)}
                            label={t('Desktop notifications')}
                            description={t('A pop-up with the buyer’s message while the app is minimized or in another tab. Clicking it opens the chat.')}
                        />
                        {permission === 'denied' && (
                            <p className="border-t border-separator py-3 text-footnote text-danger">
                                {t('Chrome is blocking notifications for this site. Click the icon left of the address, allow Notifications, then reload the page.')}
                            </p>
                        )}
                        {prefs.desktop && permission === 'default' && (
                            <p className="border-t border-separator py-3 text-footnote text-fg-2">
                                {t('Turn this on and choose Allow when the browser asks.')}
                            </p>
                        )}
                    </>
                )}
            </section>

            <section className="flex flex-col gap-3 rounded-xl bg-surface-2 p-4 shadow-[inset_0_0_0_1px_var(--line)]">
                <div className="flex items-start gap-3">
                    <BellRing className="mt-0.5 size-5 shrink-0 text-accent" aria-hidden="true" />
                    <div className="flex flex-col gap-0.5">
                        <p className="text-callout font-semibold text-fg">{t('Check it works')}</p>
                        <p className="text-footnote text-fg-2">
                            {t('Sends a real alert in 5 seconds, the same way a buyer’s message arrives. Minimize the browser to check you hear and see it.')}
                        </p>
                    </div>
                </div>
                <div className="flex flex-wrap gap-2">
                    <Button size="sm" loading={testing === 'message'} disabled={testing !== null} onClick={() => sendTest('message')}>
                        {t('Test a message')}
                    </Button>
                    <Button variant="secondary" size="sm" loading={testing === 'order'} disabled={testing !== null} onClick={() => sendTest('order')}>
                        {t('Test a ready order')}
                    </Button>
                </div>
            </section>
        </div>
    );
}
