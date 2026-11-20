import { Wallet } from 'lucide-react';
import { PageHeader } from '@/Components/PageHeader';
import { EmptyState } from '@/Components/ui/EmptyState';
import { useT } from '@/lib/i18n';

export default function MoneyIndex() {
    const t = useT();

    return (
        <>
            <PageHeader title={t('Money')} />
            <EmptyState
                icon={<Wallet />}
                title={t('Nothing to count yet')}
                description={t('Cash on delivery, profit and your yearly turnover will show up here once orders come in.')}
            />
        </>
    );
}
