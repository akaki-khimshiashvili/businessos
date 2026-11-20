import { Package } from 'lucide-react';
import { PageHeader } from '@/Components/PageHeader';
import { EmptyState } from '@/Components/ui/EmptyState';
import { useT } from '@/lib/i18n';

export default function ProductsIndex() {
    const t = useT();

    return (
        <>
            <PageHeader title={t('Products')} />
            <EmptyState icon={<Package />} title={t('No products yet')} description={t('Add products with sizes, colors and stock, or import them from Excel.')} />
        </>
    );
}
