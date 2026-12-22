import { createContext, useContext, useMemo } from 'react';
import { advise, productSizing, profileSuits, type Advice } from './sizing';
import { fitProfile, useStore } from './store';
import type { Product } from './types';

/** What the shop sells (ShopType): outside a clothing shop, only items that are clearly clothes get size advice. */
export const ShopTypeContext = createContext('clothing');

/** What to take of this product, once the buyer used the size advisor on this device (null before, or when it cannot tell). */
export function useMyAdvice(product: Product): Advice | null {
    const shopType = useContext(ShopTypeContext);
    const profile = useStore(fitProfile);

    return useMemo(() => {
        const sizing = profile ? productSizing(product, shopType) : null;

        return sizing && profileSuits(profile, sizing) ? advise(profile, sizing) : null;
    }, [product, shopType, profile]);
}
