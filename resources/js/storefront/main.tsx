import '../../css/storefront.css';
import { createRoot } from 'react-dom/client';
import { App } from './App';
import type { Catalog, StoreConfig } from './types';

/**
 * A shop's website. The page carries the catalog (as of publishing) and where to read the live one.
 */
const data = JSON.parse(document.getElementById('store-data')?.textContent ?? '{}') as { catalog: Catalog; config: StoreConfig };
const container = document.getElementById('store');

if (container && data.catalog) {
    createRoot(container).render(<App snapshot={data.catalog} config={data.config} />);
}
