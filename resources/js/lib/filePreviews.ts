import { useEffect, useState } from 'react';

/**
 * Preview links for chosen files that stay the same while the files do. Inertia's useForm copies every File each time
 * another field changes, so a preview made from the File object itself is new on every letter typed and the picture flickers.
 */
export function useFilePreviews(files: File[]): string[] {
    const [urls] = useState(() => new Map<string, string>());
    const seen = new Map<string, number>();

    const keys = files.map((file) => {
        const name = `${file.name}|${file.size}|${file.type}`;
        const copy = seen.get(name) ?? 0;
        seen.set(name, copy + 1);

        return `${name}|${copy}`;
    });

    const previews = keys.map((key, index) => {
        const url = urls.get(key) ?? URL.createObjectURL(files[index]);
        urls.set(key, url);

        return url;
    });

    const kept = keys.join('\n');

    // A photo taken out gives its memory back.
    useEffect(() => {
        const current = new Set(kept.split('\n'));

        urls.forEach((url, key) => {
            if (!current.has(key)) {
                URL.revokeObjectURL(url);
                urls.delete(key);
            }
        });
    }, [kept, urls]);

    useEffect(
        () => () => {
            urls.forEach((url) => URL.revokeObjectURL(url));
            urls.clear();
        },
        [urls],
    );

    return previews;
}
