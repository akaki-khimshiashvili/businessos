import { useEffect, useRef, useState } from 'react';

/** How long a search box waits after the last keystroke before it filters. */
export const SEARCH_DELAY_MS = 1500;

/**
 * A search box's value in two parts: `typed` follows every keystroke, `applied` is what the list filters by
 * and catches up after the last keystroke. `clear` and `commit` skip the wait (Esc, the clear button, Enter).
 */
export function useDebouncedSearch(delay: number = SEARCH_DELAY_MS) {
    const [typed, setTyped] = useState('');
    const [applied, setApplied] = useState('');
    const timer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);

    useEffect(() => () => clearTimeout(timer.current), []);

    const type = (value: string) => {
        setTyped(value);
        clearTimeout(timer.current);

        if (value.trim() === '') {
            setApplied(value);

            return;
        }

        timer.current = setTimeout(() => setApplied(value), delay);
    };

    const commit = (value: string = typed) => {
        clearTimeout(timer.current);
        setTyped(value);
        setApplied(value);
    };

    return { typed, applied, type, commit, waiting: typed !== applied };
}
