import * as Dialog from "@radix-ui/react-dialog";
import { X } from "lucide-react";
import {
    AnimatePresence,
    motion,
    useDragControls,
    useReducedMotion,
    type PanInfo,
} from "motion/react";
import { useEffect, useState, type ReactNode } from "react";
import { useT } from "@/lib/i18n";
import { project, spring } from "@/lib/motion";
import { cn } from "@/lib/cn";

interface SheetProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description?: string;
    children: ReactNode;
    /** A broader dialog on larger screens, for plans and two-column forms. */
    wide?: boolean;
}

function useIsDesktop() {
    const [desktop, setDesktop] = useState(
        () =>
            typeof window !== "undefined" &&
            window.matchMedia("(min-width: 640px)").matches,
    );

    useEffect(() => {
        const query = window.matchMedia("(min-width: 640px)");
        const onChange = () => setDesktop(query.matches);
        query.addEventListener("change", onChange);

        return () => query.removeEventListener("change", onChange);
    }, []);

    return desktop;
}

/**
 * Bottom sheet on phones (drag the grabber down or flick to dismiss), centered dialog on larger screens.
 * It enters and leaves along the same path; the scrim dims the page because a sheet is a modal task.
 */
export function Sheet({
    open,
    onOpenChange,
    title,
    description,
    children,
    wide = false,
}: SheetProps) {
    const t = useT();
    const desktop = useIsDesktop();
    const reduceMotion = useReducedMotion();
    const dragControls = useDragControls();

    const handleDragEnd = (_: unknown, info: PanInfo) => {
        // Decide from where the gesture is heading, not only where it was released.
        const projected = info.offset.y + project(info.velocity.y);

        if (projected > 160 || info.velocity.y > 800) {
            onOpenChange(false);
        }
    };

    const hidden = reduceMotion
        ? { opacity: 0 }
        : desktop
          ? { opacity: 0, scale: 0.96 }
          : { y: "100%" };
    const shown = reduceMotion
        ? { opacity: 1 }
        : desktop
          ? { opacity: 1, scale: 1 }
          : { y: 0 };
    const startDrag = (event: React.PointerEvent) => {
        if (!desktop && !reduceMotion) {
            dragControls.start(event);
        }
    };

    return (
        <Dialog.Root open={open} onOpenChange={onOpenChange}>
            <AnimatePresence>
                {open && (
                    <Dialog.Portal forceMount>
                        <Dialog.Overlay asChild forceMount>
                            <motion.div
                                className="fixed inset-0 z-50 bg-[var(--scrim)]"
                                initial={{ opacity: 0 }}
                                animate={{ opacity: 1 }}
                                exit={{ opacity: 0 }}
                                transition={{ duration: 0.2 }}
                            />
                        </Dialog.Overlay>
                        <Dialog.Content
                            forceMount
                            {...(description
                                ? {}
                                : { "aria-describedby": undefined })}
                            onClick={(event) => {
                                // The full-screen positioning layer sits above the scrim, so a click on the empty area around the panel lands here.
                                if (event.target === event.currentTarget) {
                                    onOpenChange(false);
                                }
                            }}
                            className="pointer-events-none fixed inset-0 z-50 flex items-end justify-center outline-none sm:items-center sm:p-4"
                        >
                            <motion.div
                                className={cn("pointer-events-auto flex max-h-[92dvh] w-full flex-col rounded-t-xl bg-surface pb-[max(1rem,var(--safe-bottom))] shadow-sheet sm:rounded-xl sm:pb-6", wide ? "sm:max-w-2xl" : "sm:max-w-md")}
                                initial={hidden}
                                animate={shown}
                                exit={hidden}
                                transition={spring.sheet}
                                drag={desktop || reduceMotion ? false : "y"}
                                dragControls={dragControls}
                                dragListener={false}
                                dragConstraints={{ top: 0, bottom: 0 }}
                                dragElastic={{ top: 0.04, bottom: 0.9 }}
                                onDragEnd={handleDragEnd}
                            >
                                {!desktop && (
                                    <div
                                        className="flex h-6 shrink-0 cursor-grab touch-none items-center justify-center active:cursor-grabbing"
                                        onPointerDown={startDrag}
                                    >
                                        <span className="h-[5px] w-9 rounded-full bg-surface-3" />
                                    </div>
                                )}
                                <div
                                    className="flex touch-none items-start justify-between gap-4 px-5 pt-1 pb-3 sm:touch-auto sm:pt-5"
                                    onPointerDown={startDrag}
                                >
                                    <div className="flex flex-col gap-1">
                                        <Dialog.Title className="text-title text-fg">
                                            {title}
                                        </Dialog.Title>
                                        {description && (
                                            <Dialog.Description className="text-callout text-fg-2">
                                                {description}
                                            </Dialog.Description>
                                        )}
                                    </div>
                                    <Dialog.Close
                                        className="pressable -mt-1 -mr-1 flex size-9 shrink-0 items-center justify-center rounded-full bg-surface-2 text-fg-2 hover:text-fg"
                                        aria-label={t("Close")}
                                        onPointerDown={(e) =>
                                            e.stopPropagation()
                                        }
                                    >
                                        <X className="size-4.5" />
                                    </Dialog.Close>
                                </div>
                                <div className="scroll-area overflow-y-auto px-5 pb-2">
                                    {children}
                                </div>
                            </motion.div>
                        </Dialog.Content>
                    </Dialog.Portal>
                )}
            </AnimatePresence>
        </Dialog.Root>
    );
}
