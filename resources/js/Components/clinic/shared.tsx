import { copyDialog } from '@/Components/ui/Dialogs';
import { router } from '@inertiajs/react';
import { Check, Copy, MessageCircle, Phone, Send, TriangleAlert, UserRound } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { Badge } from '@/Components/ui/Badge';
import { Button, buttonClasses } from '@/Components/ui/Button';
import { TextArea } from '@/Components/ui/TextArea';
import { STATUS, type PatientMessage, type Status } from '@/lib/clinic';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

/** Marks a doctor in a chip or a line of text. Deliberately one neutral colour: doctors are told apart by name, not by colour. */
export function DoctorIcon({ className }: { className?: string }) {
    return <UserRound className={cn('size-4 shrink-0', className)} aria-hidden="true" />;
}

export function DoctorAvatar({ name, color, className }: { name: string; color: string; className?: string }) {
    const initials = name
        .replace(/^(dr\.?|ექ\.?)\s+/i, '')
        .split(/\s+/)
        .map((part) => part[0])
        .slice(0, 2)
        .join('');

    return (
        <span
            data-doc={color}
            aria-hidden="true"
            className={cn(
                'flex size-9 shrink-0 items-center justify-center rounded-full bg-[color-mix(in_oklab,var(--doc)_20%,var(--surface))] text-caption font-bold text-fg shadow-[inset_0_0_0_1.5px_var(--doc)]',
                className,
            )}
        >
            {initials}
        </span>
    );
}

export function StatusBadge({ status }: { status: Status }) {
    const t = useT();

    return <Badge tone={STATUS[status].tone}>{t(STATUS[status].label)}</Badge>;
}

export const chipClasses = (selected: boolean) =>
    cn(
        'pressable inline-flex h-10 min-w-10 items-center justify-center gap-1.5 rounded-full px-3.5 text-footnote font-semibold tabular-nums disabled:opacity-50',
        selected ? 'bg-primary text-primary-fg *:data-doc:ring-2 *:data-doc:ring-primary-fg' : 'bg-surface-2 text-fg-2 hover:bg-surface-3 hover:text-fg',
    );

/** A refusal or warning from the server, with what can be done about it. */
export function Notice({ tone = 'warning', children, action }: { tone?: 'warning' | 'danger'; children: ReactNode; action?: ReactNode }) {
    return (
        <div role="alert" className={cn('flex flex-col gap-2.5 rounded-xl px-4 py-3', tone === 'danger' ? 'bg-danger-soft' : 'bg-warning-soft')}>
            <p className="flex items-start gap-2.5 text-callout text-pretty text-fg">
                <TriangleAlert className={cn('mt-0.5 size-4.5 shrink-0', tone === 'danger' ? 'text-danger' : 'text-warning')} aria-hidden="true" />
                <span className="min-w-0 flex-1">{children}</span>
            </p>
            {action}
        </div>
    );
}

export function FieldTitle({ children }: { children: ReactNode }) {
    return <span className="px-1 text-footnote font-medium text-fg-2">{children}</span>;
}

/**
 * Telling a patient about their visit: a message into their chat when that is still possible (Meta's time window),
 * otherwise a call and the ready text to copy.
 */
/** `stretch` is the visit sheet: equal-width columns, and no "copy the text" button (the phone number has its own copy icon there). */
export function PatientContact({ appointmentId, message, stretch = false }: { appointmentId: number; message: PatientMessage; stretch?: boolean }) {
    const t = useT();
    const [writing, setWriting] = useState(false);
    const [text, setText] = useState(message.text);
    const [sending, setSending] = useState(false);
    const [sent, setSent] = useState(false);
    const [copied, setCopied] = useState(false);
    const [error, setError] = useState<string>();

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(message.text);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1800);
        } catch {
            void copyDialog({ title: t('Copy the text'), text: message.text });
        }
    };

    const send = () => {
        router.post(
            route('appointments.message', appointmentId),
            { text },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setSending(true),
                onFinish: () => setSending(false),
                onSuccess: () => {
                    setSent(true);
                    setWriting(false);
                },
                onError: (errors) => setError(errors.text),
            },
        );
    };

    if (writing) {
        return (
            <div className="flex w-full flex-col gap-2">
                <TextArea label={t('Message to the patient')} value={text} onChange={(event) => setText(event.target.value)} rows={4} maxLength={900} error={error} />
                <div className="flex gap-2">
                    <Button size="sm" onClick={send} loading={sending} disabled={text.trim() === ''} icon={<Send className="size-4" />}>
                        {t('Send')}
                    </Button>
                    <Button size="sm" variant="ghost" onClick={() => setWriting(false)}>
                        {t('Cancel')}
                    </Button>
                </div>
            </div>
        );
    }

    return (
        <div className={stretch ? 'grid grid-cols-[repeat(auto-fit,minmax(9.5rem,1fr))] gap-2' : 'flex flex-wrap gap-2'}>
            {message.canSend && (
                <Button size="sm" variant="secondary" fullWidth={stretch} onClick={() => setWriting(true)} icon={sent ? <Check className="size-4 text-success" /> : <MessageCircle className="size-4" />}>
                    {sent ? t('Message sent') : t('Message patient')}
                </Button>
            )}
            {message.tel && (
                <a href={message.tel} className={buttonClasses('secondary', 'sm', stretch)}>
                    <Phone className="size-4" aria-hidden="true" />
                    {t('Call')}
                </a>
            )}
            {!message.canSend && !stretch && (
                <Button size="sm" variant="ghost" onClick={copy} icon={copied ? <Check className="size-4" /> : <Copy className="size-4" />}>
                    {copied ? t('Copied') : t('Copy the text')}
                </Button>
            )}
        </div>
    );
}
