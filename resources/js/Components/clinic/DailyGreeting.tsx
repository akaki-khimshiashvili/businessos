import * as Dialog from '@radix-ui/react-dialog';
import { router, usePage } from '@inertiajs/react';
import { CalendarCheck, Coffee, Moon, Sun, Sunset } from 'lucide-react';
import { useState } from 'react';
import { send } from '@/Components/posts/request';
import { Button } from '@/Components/ui/Button';
import { useT } from '@/lib/i18n';

/**
 * A doctor's good-morning card: on each new day, the first time they open the app after 5 am, a friendly hello and
 * how many visits the day holds. The server stops sending it once it has been read.
 */
export function DailyGreeting() {
    const t = useT();
    const { props, url } = usePage();
    const { greeting, auth } = props;
    const [dismissed, setDismissed] = useState(false);
    // Opened from a link to one visit: that visit first, the hello the next time. The address loses the visit right after.
    const [waits] = useState(() => /[?&]appointment=/.test(url));

    if (!greeting || dismissed || waits) {
        return null;
    }

    const firstName = auth.user?.name?.split(/\s+/)[0];
    const hour = greeting.hour;
    const hello = hour < 12 ? t('Good morning') : hour < 18 ? t('Good afternoon') : t('Good evening');
    const Icon = hour < 12 ? Sun : hour < 18 ? Coffee : hour < 21 ? Sunset : Moon;
    const message =
        greeting.visits === 0
            ? t('No visits are booked for today. A calm day, enjoy it!')
            : greeting.visits === 1
              ? t('You have 1 visit today, at :time.', { time: greeting.nextTime ?? '' })
              : t('You have :count visits today, the first one at :time.', { count: greeting.visits, time: greeting.nextTime ?? '' });

    const close = () => {
        setDismissed(true);
        send('POST', route('greeting.seen')).catch(() => undefined);
    };

    return (
        <Dialog.Root open onOpenChange={(next) => !next && close()}>
            <Dialog.Portal>
                <Dialog.Overlay className="fixed inset-0 z-[70] bg-[var(--scrim)]" />
                <Dialog.Content aria-describedby="greeting-message" className="pointer-events-none fixed inset-0 z-[70] flex items-end justify-center p-4 outline-none sm:items-center">
                    <div className="pointer-events-auto flex w-full max-w-sm flex-col items-center gap-5 rounded-2xl bg-surface p-6 pb-[max(1.5rem,var(--safe-bottom))] text-center shadow-sheet">
                        <span className="flex size-14 items-center justify-center rounded-full icon-tile" aria-hidden="true">
                            <Icon className="size-7" />
                        </span>
                        <div className="flex flex-col gap-1.5">
                            <Dialog.Title className="text-title text-fg">{firstName ? `${hello}, ${firstName}!` : `${hello}!`}</Dialog.Title>
                            <Dialog.Description id="greeting-message" className="text-callout text-pretty text-fg-2">
                                {message}
                            </Dialog.Description>
                            <p className="text-callout text-fg-2">{t('Wishing you a lovely day with your patients.')}</p>
                        </div>
                        <div className="flex w-full flex-col gap-2">
                            {greeting.visits > 0 && (
                                <Button
                                    fullWidth
                                    icon={<CalendarCheck className="size-4" />}
                                    onClick={() => {
                                        close();
                                        router.visit(route('calendar.index'));
                                    }}
                                >
                                    {t('See my calendar')}
                                </Button>
                            )}
                            <Button variant={greeting.visits > 0 ? 'secondary' : 'primary'} fullWidth onClick={close}>
                                {t('Thank you')}
                            </Button>
                        </div>
                    </div>
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}
