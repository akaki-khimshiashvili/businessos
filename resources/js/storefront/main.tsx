import '../../css/storefront.css';
import { createRoot } from 'react-dom/client';
import { App } from './App';
import { setFontUrls } from './fonts';
import { setStoreScope } from './store';
import type { Catalog, StoreConfig } from './types';

/**
 * A shop's website. The page carries the catalog (as of publishing, or as of now when this app draws it) and where to
 * read the live one, so it draws at once and freshens up after.
 */
const data = JSON.parse(document.getElementById('store-data')?.textContent ?? '{}') as { catalog: Catalog; config: StoreConfig };
const container = document.getElementById('store');

if (container && data.catalog) {
    // The website restores the scroll itself (per page, after drawing it), so the browser must not jump first.
    window.history.scrollRestoration = 'manual';
    // The bag and saved items belong to this shop (several shops can share one address: /s/{name}).
    setStoreScope(data.config.api);
    setFontUrls(data.config.fonts);

    createRoot(container).render(<App snapshot={data.catalog} config={data.config} />);
}
