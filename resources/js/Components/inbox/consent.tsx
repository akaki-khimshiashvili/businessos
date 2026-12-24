import { ShieldCheck, ShieldQuestion, ShieldX } from 'lucide-react';
import { Badge } from '@/Components/ui/Badge';

/** Whether a clinic's patient lets the AI assistant read their messages. */
export interface Consent {
    answer: 'granted' | 'declined' | 'withdrawn' | 'underage' | 'none';
    /** Already in the viewer's language. */
    label: string;
    date: string | null;
}

export function ConsentBadge({ consent }: { consent: Consent }) {
    const Icon = consent.answer === 'granted' ? ShieldCheck : consent.answer === 'none' ? ShieldQuestion : ShieldX;

    return (
        <Badge tone={consent.answer === 'granted' ? 'success' : consent.answer === 'none' ? 'neutral' : 'warning'} className="shrink-0">
            <Icon className="size-3.5" aria-hidden="true" />
            {consent.label}
        </Badge>
    );
}
