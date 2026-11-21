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
}

/**
 * Filters as you type. The input updates instantly; the server request waits for a short pause in typing.
 */
export function SearchField({ value, onSearch, placeholder, className, inputMode = 'search' }: SearchFieldProps) {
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

        timer.current = window.setTimeout(() => latest.current(next), 250);
    };

    return (
        <div
            role="search"
            className={cn(
                'flex h-11 items-center gap-2 rounded-xl bg-surface-2 px-3 transition-[box-shadow,background-color] duration-150',
                'focus-within:bg-surface focus-within:shadow-[0_0_0_4px_var(--accent-soft),0_0_0_1px_var(--accent)]',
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
