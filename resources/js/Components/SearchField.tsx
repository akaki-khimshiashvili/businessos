import { Search, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

interface SearchFieldProps {
    value: string;
    onSearch: (value: string) => void;
    placeholder: string;
    className?: string;
    /** Phone-number searches open the numeric keypad. */
    inputMode?: 'search' | 'tel';
    /** How long typing pauses before searching; 0 for searches done in the browser. */
    delayMs?: number;
}

/** How long typing must pause before searching. Enter searches immediately. */
const SEARCH_DELAY_MS = 700;

/**
 * Filters as you type. The input updates instantly; the server request waits for a pause in typing.
 */
export function SearchField({ value, onSearch, placeholder, className, inputMode = 'search', delayMs = SEARCH_DELAY_MS }: SearchFieldProps) {
    const t = useT();
    const [text, setText] = useState(value);
    const timer = useRef<number | undefined>(undefined);
    const latest = useRef(onSearch);
    latest.current = onSearch;

    useEffect(() => () => window.clearTimeout(timer.current), []);

    const change = (next: string, immediate = false) => {
        setText(next);
        window.clearTimeout(timer.current);

        if (immediate) {
            latest.current(next);

            return;
        }

        // A single letter matches almost everything and is usually the start of a word: wait for more.
        if (next.trim().length === 1) {
            return;
        }

        // Clearing the field resets at once; otherwise wait until typing pauses (people type slowly on phones).
        timer.current = window.setTimeout(() => latest.current(next), next.trim() === '' ? 0 : delayMs);
    };

    return (
        <div
            role="search"
            className={cn(
                'flex h-10 items-center gap-2 rounded-lg bg-surface px-3 shadow-[inset_0_0_0_1px_var(--line)] transition-[box-shadow] duration-150 hover:shadow-[inset_0_0_0_1px_var(--scrollbar-thumb)]',
                'focus-within:shadow-[0_0_0_3px_var(--accent-soft),inset_0_0_0_1px_var(--accent)]!',
                className,
            )}
        >
            <Search className="size-[18px] shrink-0 text-fg-3" aria-hidden="true" />
            <input
                type="search"
                inputMode={inputMode}
                enterKeyHint="search"
                value={text}
                onChange={(event) => change(event.target.value)}
                onKeyDown={(event) => {
                    if (event.key === 'Enter') {
                        change(text, true);
                    }
                }}
                placeholder={placeholder}
                aria-label={placeholder}
                className="h-full min-w-0 flex-1 bg-transparent text-body text-fg outline-none placeholder:text-fg-3 [&::-webkit-search-cancel-button]:hidden"
            />
            {text !== '' && (
                <button
                    type="button"
                    onClick={() => change('', true)}
                    className="pressable -mr-1 flex size-8 items-center justify-center rounded-full text-fg-3 hover:text-fg"
                    aria-label={t('Clear search')}
                >
                    <X className="size-4" />
                </button>
            )}
        </div>
    );
}
