import { Bot, Check, ChevronLeft, ChevronRight, CircleDashed, LogIn, TriangleAlert, UserX, X } from 'lucide-react';
import { useEffect, useRef, useState, type CSSProperties, type KeyboardEvent, type ReactNode } from 'react';
import { useIsFreshVisit } from '@/lib/liveVisits';
import { STATUS, toMinutes, toTime, type Appointment, type Range, type TimeOffBlock } from '@/lib/clinic';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

/** A column of the grid: one doctor on one day. */
export interface GridColumn {
    key: string;
    header: ReactNode;
    doctorId: number;
    date: string;
    color: string;
    shifts: Range[];
    timeOff: TimeOffBlock[];
    /** Times someone on the team is holding while they talk to a patient. */
    holds: HoldBlock[];
    appointments: Appointment[];
}

export interface HoldBlock {
    id: number;
    doctorId: number;
    date: string;
    start: string;
    end: string;
    by: string;
    mine: boolean;
    ref: string;
    /** Kept for a patient with no form open (for a few minutes), not just while someone is working a time out. */
    reserved: boolean;
    label: string | null;
    /** When a reservation lapses. */
    until: string;
    /** The same moment as `until`, in Unix seconds, so a lapsed reservation can be dropped without a reload. */
    expiresAt: number;
    /** The visit being moved, when the time was reserved while changing one. */
    appointmentId: number | null;
}

interface Props {
    columns: GridColumn[];
    /** Earliest to latest time to draw. */
    range: Range;
    step: number;
    now: { date: string; minutes: number };
    onSlot?: (column: GridColumn, time: string) => void;
    onOpen: (appointment: Appointment) => void;
    onTimeOff: (block: TimeOffBlock) => void;
    /** Open the booking form on a time this person reserved. */
    onReserved?: (hold: HoldBlock) => void;
    onReleaseHold?: (hold: HoldBlock) => void;
    /** Changes when another day is shown, to scroll to its start again. */
    scrollKey: string;
}

const PX_PER_MINUTE = 1.6;
/** Room above the first hour and below the last, so their labels are not cut. */
const PAD = 8;

/** The narrowest a doctor's column gets (14rem): with more doctors than fit, the grid scrolls sideways instead of squeezing them. */
const COLUMN_MIN_PX = 224;

type Placed = { appointment: Appointment; lane: number; lanes: number };

/** Overlapping visits (a forced squeeze-in) share the width side by side. */
function place(appointments: Appointment[]): Placed[] {
    const sorted = [...appointments].sort((a, b) => toMinutes(a.time) - toMinutes(b.time) || a.id - b.id);
    const placed: Placed[] = [];
    let cluster: Placed[] = [];
    let ends: number[] = [];

    const close = () => {
        cluster.forEach((item) => (item.lanes = ends.length));
        placed.push(...cluster);
        cluster = [];
        ends = [];
    };

    for (const appointment of sorted) {
        const start = toMinutes(appointment.time);

        if (ends.length > 0 && start >= Math.max(...ends)) {
            close();
        }

        const free = ends.findIndex((taken) => taken <= start);
        const lane = free === -1 ? ends.length : free;
        ends[lane] = start + appointment.durationMinutes;
        cluster.push({ appointment, lane, lanes: 1 });
    }

    close();

    return placed;
}

/**
 * The day as a time grid. It scrolls inside itself (both ways), so the doctors' names stay on top and the hours at the
 * left however far you go.
 */
export function TimeGrid({ columns, range, step, now, onSlot, onOpen, onTimeOff, onReserved, onReleaseHold, scrollKey }: Props) {
    const t = useT();
    const scroller = useRef<HTMLDivElement>(null);
    // Whether more columns lie out of sight on each side (many doctors side by side), for the arrow buttons.
    const [more, setMore] = useState({ left: false, right: false });
    const from = Math.floor(toMinutes(range.start) / 60) * 60;
    const to = Math.max(from + 60, Math.ceil(toMinutes(range.end) / 60) * 60);
    const height = (to - from) * PX_PER_MINUTE + PAD * 2;
    const hours = Array.from({ length: (to - from) / 60 + 1 }, (_, i) => from + i * 60);
    const y = (minutes: number) => (minutes - from) * PX_PER_MINUTE + PAD;
    const nowVisible = columns.some((column) => column.date === now.date) && now.minutes >= from && now.minutes <= to;

    // Opens a little above now (today) or at the top (other days).
    useEffect(() => {
        const node = scroller.current;

        if (node) {
            node.scrollTop = nowVisible ? Math.max(0, y(now.minutes) - 60 * PX_PER_MINUTE) : 0;
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [scrollKey]);

    useEffect(() => {
        const node = scroller.current;

        if (!node) {
            return;
        }

        const measure = () => setMore({ left: node.scrollLeft > 4, right: node.scrollLeft + node.clientWidth < node.scrollWidth - 4 });

        measure();
        node.addEventListener('scroll', measure, { passive: true });

        const observer = new ResizeObserver(measure);
        observer.observe(node);

        return () => {
            node.removeEventListener('scroll', measure);
            observer.disconnect();
        };
    }, [columns.length]);

    const slide = (direction: -1 | 1) => {
        const node = scroller.current;

        if (node) {
            node.scrollBy({ left: direction * Math.max(COLUMN_MIN_PX, node.clientWidth * 0.6), behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        }
    };

    return (
        <div className="relative rounded-xl border border-line bg-surface">
            {/* Desktop only: a touch screen or a trackpad swipes. They sit level with the doctors' names, clear of the visits. */}
            {([-1, 1] as const).map((direction) =>
                (direction === -1 ? more.left : more.right) ? (
                    <button
                        key={direction}
                        type="button"
                        onClick={() => slide(direction)}
                        aria-label={direction === -1 ? t('Earlier doctors') : t('More doctors')}
                        className={cn(
                            'pressable absolute top-3 z-30 hidden size-9 items-center justify-center rounded-full bg-surface text-fg-2 shadow-[0_0_0_1px_var(--line),0_4px_12px_-2px_rgb(0_0_0/0.3)] hover:text-fg lg:flex',
                            direction === -1 ? 'left-2' : 'right-2',
                        )}
                    >
                        {direction === -1 ? <ChevronLeft className="size-5" aria-hidden="true" /> : <ChevronRight className="size-5" aria-hidden="true" />}
                    </button>
                ) : null,
            )}
            <div ref={scroller} className="scroll-area relative max-h-[max(26rem,calc(100dvh-12rem))] overflow-auto rounded-xl">
                <div className="flex w-max min-w-full">
                <div className="sticky left-0 z-20 w-13 shrink-0 border-r border-separator bg-surface">
                    <div className="sticky top-0 z-10 h-15 border-b border-separator bg-surface" />
                    <div className="relative" style={{ height }} aria-hidden="true">
                        {hours.map((minutes) => (
                            <span key={minutes} className="absolute right-2 -translate-y-1/2 text-caption text-fg-3 tabular-nums" style={{ top: y(minutes) }}>
                                {toTime(minutes)}
                            </span>
                        ))}
                        {nowVisible && (
                            <span className="absolute right-0.5 z-10 -translate-y-1/2 rounded-full bg-danger px-1.5 text-caption font-bold text-white tabular-nums dark:text-canvas" style={{ top: y(now.minutes) }}>
                                {toTime(now.minutes)}
                            </span>
                        )}
                    </div>
                </div>
                {columns.map((column) => (
                    <Column key={column.key} column={column} from={from} to={to} hours={hours} step={step} now={now} onSlot={onSlot} onOpen={onOpen} onTimeOff={onTimeOff} onReserved={onReserved} onReleaseHold={onReleaseHold} />
                ))}
                </div>
            </div>
        </div>
    );
}

function Column({
    column,
    from,
    to,
    hours,
    step,
    now,
    onSlot,
    onOpen,
    onTimeOff,
    onReserved,
    onReleaseHold,
}: { column: GridColumn; from: number; to: number; hours: number[] } & Pick<Props, 'step' | 'now' | 'onSlot' | 'onOpen' | 'onTimeOff' | 'onReserved' | 'onReleaseHold'>) {
    const t = useT();
    const y = (minutes: number) => (minutes - from) * PX_PER_MINUTE + PAD;
    const size = (minutes: number) => minutes * PX_PER_MINUTE;
    const slots = onSlot ? Array.from({ length: Math.floor((to - from) / step) }, (_, index) => from + index * step) : [];

    // Up and down move between the free times, so the keyboard does not tab through all of them.
    const onSlotKey = (event: KeyboardEvent<HTMLButtonElement>) => {
        const delta = event.key === 'ArrowDown' ? 1 : event.key === 'ArrowUp' ? -1 : 0;

        if (delta !== 0) {
            event.preventDefault();
            const all = Array.from(event.currentTarget.closest('[data-column]')?.querySelectorAll<HTMLButtonElement>('[data-slot]') ?? []);
            all[all.indexOf(event.currentTarget) + delta]?.focus();
        }
    };

    return (
        <div className="min-w-[14rem] flex-1 basis-0 border-r border-separator last:border-r-0">
            <div className="sticky top-0 z-10 flex h-15 items-center justify-start border-b border-separator bg-surface px-3">{column.header}</div>
            <div data-column className="relative bg-surface-2" style={{ height: size(to - from) + PAD * 2 }}>
                {/* Outside working hours the day is dimmed and softly hatched. */}
                <div className="hatched pointer-events-none absolute inset-0 opacity-50" aria-hidden="true" />
                {/* Working hours are lit; the rest of the day stays dim. */}
                {column.shifts.map((shift, index) => (
                    <div key={index} className="absolute inset-x-0 bg-surface" style={{ top: y(toMinutes(shift.start)), height: size(toMinutes(shift.end) - toMinutes(shift.start)) }} aria-hidden="true" />
                ))}
                {hours.map((minutes) => (
                    <div key={minutes} className="pointer-events-none absolute inset-x-0 border-t border-separator" style={{ top: y(minutes) }} aria-hidden="true">
                        {minutes < to && <div className="border-t border-separator/45" style={{ marginTop: size(30) - 1 }} />}
                    </div>
                ))}

                {slots.map((minutes) => (
                    <button
                        key={minutes}
                        type="button"
                        data-slot
                        tabIndex={minutes % 60 === 0 ? 0 : -1}
                        aria-label={`${t('New appointment')} ${toTime(minutes)}`}
                        onClick={() => onSlot?.(column, toTime(minutes))}
                        onKeyDown={onSlotKey}
                        className="absolute inset-x-1 flex cursor-pointer items-center rounded-md border border-dashed border-accent bg-accent-soft px-2 text-caption font-semibold text-accent tabular-nums opacity-0 transition-opacity duration-100 outline-none hover:opacity-100 focus-visible:opacity-100 focus-visible:ring-2 focus-visible:ring-accent motion-reduce:transition-none"
                        style={{ top: y(minutes), height: size(step) }}
                    >
                        + {toTime(minutes)}
                    </button>
                ))}

                {column.timeOff.map((block) => {
                    const start = Math.max(from, toMinutes(block.start));
                    const end = Math.min(to, toMinutes(block.end));

                    return end > start ? (
                        <button
                            key={block.id}
                            type="button"
                            onClick={() => onTimeOff(block)}
                            className="hatched absolute inset-x-0 flex items-start justify-center overflow-hidden bg-surface-2 pt-2"
                            style={{ top: y(start), height: size(end - start) }}
                        >
                            <span className="rounded-full bg-surface px-2.5 py-0.5 text-caption font-semibold text-fg-2 shadow-[0_0_0_1px_var(--line)]">
                                {block.doctorId === null ? t('Clinic closed') : block.reasonLabel}
                            </span>
                        </button>
                    ) : null;
                })}

                {column.holds.map((hold) => {
                    const start = Math.max(from, toMinutes(hold.start));
                    const end = Math.min(to, toMinutes(hold.end));

                    // A lapsed hold is gone on the server; the page only learns of it at its next reload or minute tick.
                    if (end <= start || hold.expiresAt * 1000 <= Date.now()) {
                        return null;
                    }

                    const title = hold.reserved
                        ? hold.mine
                            ? t('Reserved for :name until :time', { name: hold.label ?? t('a patient'), time: hold.until })
                            : t('Reserved · :name', { name: hold.by })
                        : hold.mine
                          ? t('Held for you')
                          : t('Held · :name', { name: hold.by });

                    return (
                        <div
                            key={hold.id}
                            className={cn(
                                'hatched absolute inset-x-1 flex items-start justify-center gap-1 overflow-hidden rounded-lg border border-dashed border-line-strong bg-surface-2/80 pt-1',
                                !(hold.reserved && hold.mine) && 'pointer-events-none',
                            )}
                            style={{ top: y(start), height: size(end - start) }}
                            title={hold.reserved ? t('Only kept free for a few minutes so nobody takes it. It is not a booking yet.') : undefined}
                        >
                            {hold.reserved && hold.mine ? (
                                <>
                                    <button type="button" onClick={() => onReserved?.(hold)} className="max-w-full min-w-0 truncate rounded-full bg-accent-soft px-2 py-0.5 text-caption font-semibold text-accent shadow-[0_0_0_1px_var(--line)]">
                                        {title}
                                    </button>
                                    <button type="button" onClick={() => onReleaseHold?.(hold)} aria-label={t('Release this time')} className="flex size-5 shrink-0 items-center justify-center rounded-full bg-surface text-fg-2 shadow-[0_0_0_1px_var(--line)]">
                                        <X className="size-3" aria-hidden="true" />
                                    </button>
                                </>
                            ) : (
                                <span className="max-w-full truncate rounded-full bg-surface px-2 py-0.5 text-caption font-semibold text-fg-2 shadow-[0_0_0_1px_var(--line)]">{title}</span>
                            )}
                        </div>
                    );
                })}

                {place(column.appointments).map(({ appointment, lane, lanes }) => (
                    <Block
                        key={appointment.id}
                        appointment={appointment}
                        color={column.color}
                        onOpen={onOpen}
                        style={{
                            top: y(toMinutes(appointment.time)) + 1,
                            height: Math.max(22, size(appointment.durationMinutes) - 2),
                            left: `calc(${(lane / lanes) * 100}% + 3px)`,
                            width: `calc(${100 / lanes}% - 6px)`,
                        }}
                    />
                ))}

                {column.date === now.date && now.minutes >= from && now.minutes <= to && (
                    <div className="pointer-events-none absolute inset-x-0 border-t-2 border-danger" style={{ top: y(now.minutes) - 1 }} aria-hidden="true" />
                )}
            </div>
        </div>
    );
}

export function statusIcon(appointment: Appointment) {
    if (appointment.attention) {
        return <TriangleAlert className="size-3.5 shrink-0 text-warning" aria-hidden="true" />;
    }

    const Icon = { pending: CircleDashed, arrived: LogIn, completed: Check, no_show: UserX, confirmed: null, cancelled: null }[appointment.status];
    const assistant = appointment.source === 'assistant' ? <Bot className="size-3.5 shrink-0 text-fg-3" aria-hidden="true" /> : null;

    return Icon || assistant ? (
        <>
            {Icon && <Icon className={cn('size-3.5 shrink-0', appointment.status === 'no_show' ? 'text-danger' : 'text-fg-2')} aria-hidden="true" />}
            {assistant}
        </>
    ) : null;
}

/** A visit's look in its doctor's colour (the element needs data-doc): a flat soft tint with a 3px bar at the left. */
export function blockClasses(appointment: Appointment): string {
    const faded = appointment.status === 'completed' || appointment.status === 'no_show' || appointment.status === 'cancelled';

    return cn(
        'shadow-[inset_3px_0_0_var(--doc)] transition-colors duration-100',
        faded
            ? 'bg-[color-mix(in_oklab,var(--doc)_8%,var(--surface))] text-fg-2 hover:bg-[color-mix(in_oklab,var(--doc)_16%,var(--surface))]'
            : 'bg-[color-mix(in_oklab,var(--doc)_18%,var(--surface))] text-fg hover:bg-[color-mix(in_oklab,var(--doc)_28%,var(--surface))]',
        appointment.status === 'pending' && 'outline-1 -outline-offset-1 outline-(--doc) outline-dashed',
        appointment.attention && 'ring-2 ring-warning ring-inset',
    );
}

function Block({ appointment, color, onOpen, style }: { appointment: Appointment; color: string; onOpen: Props['onOpen']; style: CSSProperties }) {
    const t = useT();
    const compact = appointment.durationMinutes <= 30;
    const fresh = useIsFreshVisit(appointment.id);
    const struck = appointment.status === 'no_show' || appointment.status === 'cancelled';
    const detail = [compact ? appointment.time : null, appointment.serviceName].filter(Boolean).join(' · ');

    return (
        <button
            type="button"
            data-doc={color}
            onClick={() => onOpen(appointment)}
            title={[`${appointment.time}–${appointment.endTime}`, appointment.patientName, appointment.serviceName, t(STATUS[appointment.status].label), appointment.attentionLabel, appointment.source === 'assistant' ? t('Booked by assistant') : null].filter(Boolean).join(' · ')}
            className={cn(
                'absolute flex flex-col overflow-hidden rounded-lg pr-1.5 pl-2.5 text-left pointer-coarse:min-h-11',
                compact ? 'justify-center' : 'justify-start pt-1',
                blockClasses(appointment),
                appointment.status === 'cancelled' && 'opacity-60',
                fresh && 'visit-fresh z-10',
            )}
            style={style}
        >
            {compact ? (
                <span className="flex min-w-0 items-center gap-1 text-caption leading-4">
                    {statusIcon(appointment)}
                    <span className={cn('truncate font-semibold', struck && 'line-through')}>{appointment.patientName}</span>
                    <span className="min-w-0 shrink-[2] truncate text-fg-2 tabular-nums">{detail}</span>
                </span>
            ) : (
                <>
                    <span className="flex min-w-0 shrink-0 items-center gap-1 text-caption leading-4 font-semibold">
                        {statusIcon(appointment)}
                        <span className={cn('truncate', struck && 'line-through')}>{appointment.patientName}</span>
                    </span>
                    <span className="shrink-0 truncate text-caption leading-4 text-fg-2 tabular-nums">
                        {appointment.time}
                        {appointment.serviceName && ` · ${appointment.serviceName}`}
                    </span>
                </>
            )}
            <span className="sr-only">
                {appointment.time}, {t(STATUS[appointment.status].label)}
            </span>
        </button>
    );
}
