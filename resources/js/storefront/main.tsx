import '../../css/storefront.css';
import { flushSync } from 'react-dom';
import { createRoot } from 'react-dom/client';
import { App } from './App';
import { setFontUrls } from './fonts';
import { setStoreScope } from './store';
import { setViewsEndpoint } from './track';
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
    setViewsEndpoint(data.config);

    // Shown once the fonts it is drawn in have arrived (a second at most), so the text never redraws in another face.
    container.style.visibility = 'hidden';
    flushSync(() => createRoot(container).render(<App snapshot={data.catalog} config={data.config} />));
    void container.offsetHeight;
    Promise.race([document.fonts.ready, new Promise((resolve) => setTimeout(resolve, 1000))]).then(() => {
        container.style.visibility = '';
    });
}
