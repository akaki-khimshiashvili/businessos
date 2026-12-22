import { toMinutes, type Appointment, type Range, type TimeOffBlock } from '@/lib/clinic';

/** What still counts as a booked time (a cancelled visit frees its slot). */
export const isActive = (appointment: Appointment): boolean => appointment.status !== 'cancelled';

/** The parts of a person's working hours that no visit or time off covers, between `from` and the end of the shift. */
export function freeRanges(shifts: Range[], busy: { start: number; end: number }[], from = 0): { start: number; end: number }[] {
    const free: { start: number; end: number }[] = [];
    const sorted = [...busy].sort((a, b) => a.start - b.start);

    for (const shift of shifts) {
        let cursor = Math.max(toMinutes(shift.start), from);
        const end = toMinutes(shift.end);

        for (const block of sorted) {
            if (block.end <= cursor || block.start >= end) {
                continue;
            }

            if (block.start > cursor) {
                free.push({ start: cursor, end: block.start });
            }

            cursor = Math.max(cursor, block.end);
        }

        if (cursor < end) {
            free.push({ start: cursor, end });
        }
    }

    return free;
}

/** Visits and time off of one person on one day, as minute ranges. */
export function busyOf(appointments: Appointment[], timeOff: TimeOffBlock[]): { start: number; end: number }[] {
    return [
        ...appointments.filter(isActive).map((one) => ({ start: toMinutes(one.time), end: toMinutes(one.time) + one.durationMinutes })),
        ...timeOff.map((block) => ({ start: toMinutes(block.start), end: toMinutes(block.end) })),
    ];
}

/** A short span of minutes as "1 h 30 min" (a translation function gives the words). */
export function spanLabel(minutes: number, t: (key: string, replace?: Record<string, string | number>) => string): string {
    const hours = Math.floor(minutes / 60);
    const rest = minutes % 60;

    if (hours > 0 && rest > 0) {
        return t(':hours h :minutes min', { hours, minutes: rest });
    }

    return hours > 0 ? t(':hours h', { hours }) : t(':minutes min', { minutes: rest });
}
