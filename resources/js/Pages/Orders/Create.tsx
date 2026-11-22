import { Link } from '@inertiajs/react';
import { ChevronRight, ImageUp, MessageSquareText, PencilLine, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { PageHeader } from '@/Components/PageHeader';
import { Badge } from '@/Components/ui/Badge';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

interface Method {
    icon: LucideIcon;
    title: string;
    description: string;
    span: string;
    /** Only pasting a chat works so far; screenshots and the manual form come with the orders milestone. */
    href?: string;
}

export default function OrdersCreate() {
    const t = useT();

    const methods: Method[] = [
        {
            icon: MessageSquareText,
            title: t('Paste the chat'),
            description: t('Copy the conversation from Instagram, Facebook or WhatsApp.'),
            span: 'sm:col-span-2 lg:col-span-2',
            href: route('inbox.index', { paste: 1 }),
        },
        { icon: ImageUp, title: t('Upload screenshots'), description: t('One or more screenshots of the chat.'), span: '' },
        { icon: PencilLine, title: t('Fill in manually'), description: t('Type the order details yourself.'), span: '' },
    ];

    return (
        <>
            <PageHeader title={t('New order')} subtitle={t('How did the order come in?')} />
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                {methods.map((method) => (
                    <MethodCard key={method.title} method={method}>
                        <div className="flex items-start justify-between">
                            <span className={cn('flex size-11 items-center justify-center rounded-2xl', method.href ? 'bg-accent text-accent-fg' : 'bg-accent-soft text-accent')}>
                                <method.icon className="size-5.5" />
                            </span>
                            {method.href ? <ChevronRight className="size-5 text-fg-3" aria-hidden="true" /> : <Badge>{t('Coming soon')}</Badge>}
                        </div>
                        <div>
                            <h2 className="text-headline text-fg">{method.title}</h2>
                            <p className="mt-0.5 text-callout text-fg-2">{method.description}</p>
                        </div>
                    </MethodCard>
                ))}
            </div>
        </>
    );
}

function MethodCard({ method, children }: { method: Method; children: ReactNode }) {
    const classes = cn('flex flex-col gap-3 rounded-3xl bg-surface p-5 shadow-card lg:min-h-48 lg:justify-between lg:p-6', method.span);

    if (method.href) {
        return (
            <Link href={method.href} className={cn(classes, 'pressable transition-colors duration-100 hover:bg-surface-2/60')}>
                {children}
            </Link>
        );
    }

    return (
        <div aria-disabled="true" className={classes}>
            {children}
        </div>
    );
}
