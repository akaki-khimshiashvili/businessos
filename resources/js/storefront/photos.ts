import type { Catalog } from './types';

/**
 * A published site carries copies of its photos (StorefrontBundle), so they show whether or not the app can be reached.
 * This points the catalog at them. A photo added or changed since publishing is not among them and is still asked from
 * the app, at its own address.
 */
export function withBundledPhotos(catalog: Catalog, bundled: Record<string, string> | undefined): Catalog {
    if (!bundled || Object.keys(bundled).length === 0) {
        return catalog;
    }

    const local = (url: string): string => {
        const { pathname, searchParams } = new URL(url, window.location.origin);
        const version = searchParams.get('v');
        const name = bundled[version ? `${pathname}?v=${version}` : pathname];

        return name ? `/photos/${name}-${searchParams.get('w') ?? 1200}.webp` : url;
    };

    const own = <T extends { image?: string | null; srcset?: string | null }>(item: T): T => ({
        ...item,
        image: item.image ? local(item.image) : item.image,
        // "address 400w, address 800w, …"
        srcset: item.srcset
            ? item.srcset
                  .split(', ')
                  .map((entry) => {
                      const [url, size] = entry.split(' ');

                      return `${local(url)} ${size}`;
                  })
                  .join(', ')
            : item.srcset,
    });

    return {
        ...catalog,
        shop: { ...catalog.shop, logo: catalog.shop.logo ? { ...catalog.shop.logo, image: local(catalog.shop.logo.image) } : catalog.shop.logo },
        categories: catalog.categories.map(own),
        heroPhotos: catalog.heroPhotos?.map(own),
        products: catalog.products.map((product) => ({ ...own(product), gallery: product.gallery?.map(own) })),
    };
}
