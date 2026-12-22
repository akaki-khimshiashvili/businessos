import { copyDialog } from '@/Components/ui/Dialogs';
import { Check, Copy, Send } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/Components/ui/Button';
import { useT } from '@/lib/i18n';
import { useHasBookings, useIsResponder } from '@/lib/shop';

/** The raw invite link, shown once: copy it or send it on. */
export function ShareInvite({ url, onDone }: { url: string; onDone: () => void }) {
    const isClinic = useHasBookings();
    const isResponder = useIsResponder();
    const t = useT();
    const [copied, setCopied] = useState(false);
    const message = isResponder ? t('Join my business on BusinessOS: :url', { url }) : isClinic ? t('Join my clinic on BusinessOS: :url', { url }) : t('Join my shop on BusinessOS: :url', { url });

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(url);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1800);
        } catch {
            void copyDialog({ title: t('Copy the link'), text: url });
        }
    };

    const share = async () => {
        if (navigator.share) {
            try {
                await navigator.share({ text: message });

                return;
            } catch {
                // Cancelled; fall through to WhatsApp.
            }
        }

        window.open(`https://wa.me/?text=${encodeURIComponent(message)}`, '_blank', 'noopener');
    };

    return (
        <div className="flex flex-col gap-4 pt-2">
            <div className="rounded-lg bg-surface-2 p-3 font-mono text-footnote break-all text-fg-2 select-all">{url}</div>
            <div className="grid grid-cols-2 gap-3">
                <Button variant="secondary" onClick={copy} icon={copied ? <Check className="size-4.5 text-success" /> : <Copy className="size-4.5" />}>
                    {copied ? t('Copied') : t('Copy link')}
                </Button>
                <Button onClick={share} icon={<Send className="size-4.5" />}>
                    {t('Share')}
                </Button>
            </div>
            <Button variant="ghost" fullWidth onClick={onDone}>
                {t('Done')}
            </Button>
        </div>
    );
}
