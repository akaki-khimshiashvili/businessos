import { Sparkles, X } from 'lucide-react';
import { useState } from 'react';
import { LinkButton } from '@/Components/ui/Button';
import { useT } from '@/lib/i18n';
import { useIsResponder } from '@/lib/shop';

const STORAGE_KEY = 'profile-draft-banner-dismissed';

/** On Services and Knowledge: the AI has drafted the business's details from its accounts and waits for the owner's review. */
export function ProfileDraftBanner({ draft }: { draft: { status: string } | null | undefined }) {
    const t = useT();
    const isResponder = useIsResponder();
    const [hidden, setHidden] = useState(() => typeof window !== 'undefined' && window.sessionStorage.getItem(STORAGE_KEY) === '1');

    if (!draft || draft.status !== 'ready' || hidden) {
        return null;
    }

    return (
        <section className="enter-fade mb-6 flex items-center gap-3 rounded-xl bg-accent-soft p-4 sm:p-5" aria-label={t('Your business details are drafted')}>
            <Sparkles className="size-5 shrink-0 text-accent" aria-hidden="true" />
            <div className="min-w-0 flex-1">
                <p className="text-callout font-semibold text-fg">{t('Your business details are drafted')}</p>
                <p className="text-footnote text-fg-2">{isResponder ? t('We read your accounts and drafted what the AI should know. Check it and save: nothing is saved until you do.') : t('We read your accounts and drafted your services and what the AI should know. Check them and save: nothing is saved until you do.')}</p>
            </div>
            <LinkButton href={route('profile-import.show')} size="sm">
                {t('Review draft')}
            </LinkButton>
            <button
                type="button"
                aria-label={t('Close')}
                onClick={() => {
                    window.sessionStorage.setItem(STORAGE_KEY, '1');
                    setHidden(true);
                }}
                className="pressable inline-flex size-9 shrink-0 items-center justify-center rounded-lg text-fg-3 hover:bg-surface/60 hover:text-fg"
            >
                <X className="size-4.5" aria-hidden="true" />
            </button>
        </section>
    );
}
