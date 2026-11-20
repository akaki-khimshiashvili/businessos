import { ImageUp, MessageSquareText, PencilLine, type LucideIcon } from 'lucide-react';
import { PageHeader } from '@/Components/PageHeader';
import { Badge } from '@/Components/ui/Badge';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

interface Method {
    icon: LucideIcon;
    title: string;
    description: string;
    span: string;
}

/** The three ways to add an order. They become active with the AI order milestone. */
export default function OrdersCreate() {
    const t = useT();

    const methods: Method[] = [
        { icon: MessageSquareText, title: t('Paste the chat'), description: t('Copy the conversation from Instagram, Facebook or WhatsApp.'), span: 'sm:col-span-2' },
        { icon: ImageUp, title: t('Upload screenshots'), description: t('One or more screenshots of the chat.'), span: '' },
        { icon: PencilLine, title: t('Fill in manually'), description: t('Type the order details yourself.'), span: '' },
    ];

    return (
        <>
            <PageHeader title={t('New order')} subtitle={t('How did the order come in?')} />
            <div className="grid gap-3 sm:grid-cols-2">
                {methods.map((method) => (
                    <div key={method.title} aria-disabled="true" className={cn('flex flex-col gap-3 rounded-3xl bg-surface p-5 shadow-card', method.span)}>
                        <div className="flex items-start justify-between">
                            <span className="flex size-11 items-center justify-center rounded-2xl bg-accent-soft text-accent">
                                <method.icon className="size-5.5" />
                            </span>
                            <Badge>{t('Coming soon')}</Badge>
                        </div>
                        <div>
                            <h2 className="text-headline text-fg">{method.title}</h2>
                            <p className="mt-0.5 text-callout text-fg-2">{method.description}</p>
                        </div>
                    </div>
                ))}
            </div>
        </>
    );
}
