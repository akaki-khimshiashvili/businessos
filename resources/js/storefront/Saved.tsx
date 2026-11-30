import { useMemo } from 'react';
import { useT } from './i18n';
import { Link, type Router } from './router';
import { saved, useStore } from './store';
import type { Catalog, Product } from './types';
import { Breadcrumbs, EmptyState, ProductGrid } from './ui';

/** Items the buyer saved for later (kept on this device), newest first. */
export function Saved({ catalog, router }: { catalog: Catalog; router: Router }) {
    const t = useT();
    const ids = useStore(saved);
    const products = useMemo(() => ids.map((id) => catalog.products.find((product) => product.id === id)).filter((product): product is Product => product !== undefined), [ids, catalog.products]);

    return (
        <section className="mx-auto max-w-7xl px-4 pt-6 sm:px-6 lg:px-8">
            <Breadcrumbs nav={router.nav} items={[{ label: t('Home'), to: '' }, { label: t('Saved') }]} />
            <h1 className="display mt-4 mb-8 text-[clamp(2rem,5vw,3.25rem)]">{t('Saved')}</h1>
            {products.length === 0 ? (
                <EmptyState
                    title={t('Nothing saved yet')}
                    text={t('Tap the heart on an item to keep it here for later.')}
                    action={
                        <Link nav={router.nav} to="shop" className="press focus-ring rounded-button flex h-12 items-center bg-accent px-6 font-semibold text-accent-ink">
                            {t('Start shopping')}
                        </Link>
                    }
                />
            ) : (
                <ProductGrid products={products} nav={router.nav} historyKey={router.key} list="saved" />
            )}
        </section>
    );
}
