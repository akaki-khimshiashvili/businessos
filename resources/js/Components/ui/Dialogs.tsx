import * as Dialog from '@radix-ui/react-dialog';
import { Check, Copy, Info, TriangleAlert } from 'lucide-react';
import { AnimatePresence, motion, useReducedMotion } from 'motion/react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/Components/ui/Button';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import { spring } from '@/lib/motion';

/**
 * The app's own dialogs, in place of the browser's confirm() and prompt(). They are asked from anywhere, also outside React:
 *
 *     if (await confirmDialog({ message: t('Delete “:name”?', { name }), confirmLabel: t('Delete') })) { ... }
 *     await copyDialog({ title: t('Copy the link'), text: url });
 *     await infoDialog({ title: t('Information'), message: t('...') });
 *
 * <DialogHost /> is mounted once (app.tsx) and shows them one at a time.
 */

export interface ConfirmOptions {
    /** The question, already translated. */
    message: string;
    /** A short heading above it. */
    title?: string;
    /** The button that goes ahead; "Confirm" when not given. Name the action: "Delete", "Disconnect". */
    confirmLabel?: string;
    cancelLabel?: string;
    /** Something that cannot be undone, or loses data: a red button and a warning mark. Default true; pass false for neutral questions. */
    destructive?: boolean;
}

export interface CopyOptions {
    title: string;
    text: string;
}

export interface InfoOptions {
    title: string;
    /** The explanation, already translated. */
    message: string;
}

type Request =
    | { id: number; kind: 'confirm'; options: ConfirmOptions; resolve: (accepted: boolean) => void }
    | { id: number; kind: 'copy'; options: CopyOptions; resolve: () => void }
    | { id: number; kind: 'info'; options: InfoOptions; resolve: () => void };

const EVENT = 'bos:dialog';
let counter = 0;

/** Asks the person to confirm. Resolves true on the confirm button, false on cancel, Esc or a click outside. */
export function confirmDialog(options: ConfirmOptions | string): Promise<boolean> {
    return new Promise((resolve) => {
        const normalized = typeof options === 'string' ? { message: options } : options;

        window.dispatchEvent(new CustomEvent<Request>(EVENT, { detail: { id: ++counter, kind: 'confirm', options: normalized, resolve } }));
    });
}

/** Shows a text, selected and ready to copy: the fallback when the clipboard cannot be written to. */
export function copyDialog(options: CopyOptions): Promise<void> {
    return new Promise((resolve) => {
        window.dispatchEvent(new CustomEvent<Request>(EVENT, { detail: { id: ++counter, kind: 'copy', options, resolve } }));
    });
}

/** Explains something in a short popup with one Close button: the content behind a small (i) icon. */
export function infoDialog(options: InfoOptions): Promise<void> {
    return new Promise((resolve) => {
        window.dispatchEvent(new CustomEvent<Request>(EVENT, { detail: { id: ++counter, kind: 'info', options, resolve } }));
    });
}

export function DialogHost() {
    const [queue, setQueue] = useState<Request[]>([]);
    const [open, setOpen] = useState(true);
    const current = queue[0];

    useEffect(() => {
        const listener = (event: Event) => {
            setQueue((all) => [...all, (event as CustomEvent<Request>).detail]);
        };

        window.addEventListener(EVENT, listener);

        return () => window.removeEventListener(EVENT, listener);
    }, []);

    // Closes with the exit animation, then the next one in line opens.
    const finish = (accepted: boolean) => {
        if (!current) {
            return;
        }

        if (current.kind === 'confirm') {
            current.resolve(accepted);
        } else {
            current.resolve();
        }

        setOpen(false);
        window.setTimeout(() => {
            setQueue((all) => all.slice(1));
            setOpen(true);
        }, 160);
    };

    return (
        <Dialog.Root open={current !== undefined && open} onOpenChange={(next) => !next && finish(false)}>
            <AnimatePresence>
                {current !== undefined && open && (
                    <Dialog.Portal forceMount>
                        <Dialog.Overlay asChild forceMount>
                            <motion.div className="fixed inset-0 z-[70] bg-[var(--scrim)]" initial={{ opacity: 0 }} animate={{ opacity: 1 }} exit={{ opacity: 0 }} transition={{ duration: 0.18 }} />
                        </Dialog.Overlay>
                        {current.kind === 'confirm' ? (
                            <ConfirmPanel key={current.id} options={current.options} onAnswer={finish} />
                        ) : current.kind === 'info' ? (
                            <InfoPanel key={current.id} options={current.options} onDone={() => finish(true)} />
                        ) : (
                            <CopyPanel key={current.id} options={current.options} onDone={() => finish(true)} />
                        )}
                    </Dialog.Portal>
                )}
            </AnimatePresence>
        </Dialog.Root>
    );
}

function usePanelMotion() {
    const reduce = useReducedMotion();

    return reduce
        ? { initial: { opacity: 0 }, animate: { opacity: 1 }, exit: { opacity: 0 }, transition: { duration: 0.12 } }
        : { initial: { opacity: 0, scale: 0.95, y: 8 }, animate: { opacity: 1, scale: 1, y: 0 }, exit: { opacity: 0, scale: 0.97 }, transition: spring.sheet };
}

function ConfirmPanel({ options, onAnswer }: { options: ConfirmOptions; onAnswer: (accepted: boolean) => void }) {
    const t = useT();
    const motionProps = usePanelMotion();
    const destructive = options.destructive ?? true;
    const cancel = useRef<HTMLButtonElement>(null);

    return (
        <Dialog.Content
            forceMount
            role="alertdialog"
            // Focus starts on the safe choice, so a stray Enter never deletes anything.
            onOpenAutoFocus={(event) => {
                event.preventDefault();
                cancel.current?.focus();
            }}
            aria-describedby="dialog-message"
            className="pointer-events-none fixed inset-0 z-[70] flex items-end justify-center p-4 outline-none sm:items-center"
        >
            <motion.div {...motionProps} className="pointer-events-auto flex w-full max-w-sm flex-col items-center gap-5 rounded-2xl bg-surface p-6 pb-[max(1.5rem,var(--safe-bottom))] text-center shadow-sheet">
                <span className={cn('flex size-14 items-center justify-center rounded-full', destructive ? 'bg-danger-soft text-danger' : 'bg-accent-soft text-accent')} aria-hidden="true">
                    <TriangleAlert className="size-7" />
                </span>
                <div className="flex flex-col gap-1.5">
                    <Dialog.Title className="text-title text-fg">{options.title ?? (destructive ? t('Are you sure?') : t('Please confirm'))}</Dialog.Title>
                    <Dialog.Description id="dialog-message" className="text-callout text-pretty break-words text-fg-2">
                        {options.message}
                    </Dialog.Description>
                </div>
                <div className="flex w-full flex-col-reverse gap-2 sm:flex-row">
                    <Button ref={cancel} variant="secondary" fullWidth className="sm:w-auto sm:flex-1" onClick={() => onAnswer(false)}>
                        {options.cancelLabel ?? t('Cancel')}
                    </Button>
                    <Button variant={destructive ? 'danger' : 'primary'} fullWidth className="sm:w-auto sm:flex-1" onClick={() => onAnswer(true)}>
                        {options.confirmLabel ?? t('Confirm')}
                    </Button>
                </div>
            </motion.div>
        </Dialog.Content>
    );
}

function InfoPanel({ options, onDone }: { options: InfoOptions; onDone: () => void }) {
    const t = useT();
    const motionProps = usePanelMotion();

    return (
        <Dialog.Content forceMount aria-describedby="dialog-info" className="pointer-events-none fixed inset-0 z-[70] flex items-end justify-center p-4 outline-none sm:items-center">
            <motion.div {...motionProps} className="pointer-events-auto flex w-full max-w-sm flex-col items-center gap-5 rounded-2xl bg-surface p-6 pb-[max(1.5rem,var(--safe-bottom))] text-center shadow-sheet">
                <span className="flex size-14 items-center justify-center rounded-full bg-surface-2 text-fg-2" aria-hidden="true">
                    <Info className="size-7" />
                </span>
                <div className="flex flex-col gap-1.5">
                    <Dialog.Title className="text-title text-fg">{options.title}</Dialog.Title>
                    <Dialog.Description id="dialog-info" className="text-callout text-pretty break-words text-fg-2">
                        {options.message}
                    </Dialog.Description>
                </div>
                <Button variant="secondary" fullWidth onClick={onDone}>
                    {t('Close')}
                </Button>
            </motion.div>
        </Dialog.Content>
    );
}

function CopyPanel({ options, onDone }: { options: CopyOptions; onDone: () => void }) {
    const t = useT();
    const motionProps = usePanelMotion();
    const field = useRef<HTMLTextAreaElement>(null);
    const [copied, setCopied] = useState(false);

    const copy = async () => {
        field.current?.select();

        try {
            await navigator.clipboard.writeText(options.text);
            setCopied(true);
        } catch {
            // Still selected: Ctrl+C / long-press does the rest.
            document.execCommand?.('copy');
        }
    };

    return (
        <Dialog.Content
            forceMount
            aria-describedby={undefined}
            onOpenAutoFocus={(event) => {
                event.preventDefault();
                field.current?.focus();
                field.current?.select();
            }}
            className="pointer-events-none fixed inset-0 z-[70] flex items-end justify-center p-4 outline-none sm:items-center"
        >
            <motion.div {...motionProps} className="pointer-events-auto flex w-full max-w-md flex-col gap-4 rounded-2xl bg-surface p-6 pb-[max(1.5rem,var(--safe-bottom))] shadow-sheet">
                <Dialog.Title className="text-title text-fg">{options.title}</Dialog.Title>
                <textarea
                    ref={field}
                    readOnly
                    rows={4}
                    value={options.text}
                    onFocus={(event) => event.currentTarget.select()}
                    className="w-full resize-none rounded-lg bg-surface-2 p-3 text-callout text-fg shadow-[inset_0_0_0_1px_var(--line)] outline-none focus:shadow-[inset_0_0_0_2px_var(--accent)]"
                />
                <div className="flex flex-col-reverse gap-2 sm:flex-row">
                    <Button variant="secondary" fullWidth onClick={onDone}>
                        {t('Close')}
                    </Button>
                    <Button fullWidth onClick={copy} icon={copied ? <Check className="size-4.5" /> : <Copy className="size-4.5" />}>
                        {copied ? t('Copied') : t('Copy')}
                    </Button>
                </div>
            </motion.div>
        </Dialog.Content>
    );
}
