import { useEffect, useState } from 'react';
import { send } from '@/Components/posts/request';
import type { Locale } from '@/types/global';

export type Status = 'pending' | 'confirmed' | 'arrived' | 'completed' | 'cancelled' | 'no_show';
export type Attention = 'doctor_off' | 'clinic_closed' | 'outside_hours' | 'doctor_inactive' | 'service_not_offered';
export type TimeOffReason = 'sick' | 'vacation' | 'holiday' | 'training' | 'other';
export type Range = { start: string; end: string };
export type WeekRange = { weekday: number; start: string; end: string };
export type Day = { date: string; weekday: string; day: number; label: string };

export interface Appointment {
    id: number;
    doctorId: number;
    serviceId: number | null;
    serviceName: string | null;
    price: number | null;
    patientName: string;
    patientPhone: string | null;
    date: string;
    time: string;
    endTime: string;
    startsAt: string;
    durationMinutes: number;
    status: Status;
    source: 'staff' | 'assistant' | 'online';
    note: string | null;
    attention: Attention | null;
    attentionLabel: string | null;
    originalDoctorName: string | null;
    cancelReason: string | null;
    hasChat: boolean;
}

export type PatientMessage = { text: string; canSend: boolean; tel: string | null };

export interface AppointmentDetail extends Appointment {
    doctorName: string;
    history: { id: number; date: string; label: string; serviceName: string | null; doctorName: string | null; status: Status; note: string | null }[];
    /** What this patient had done at the clinic besides this visit, newest first; null where it is not a clinic. */
    services: { list: { date: string; serviceName: string | null; doctorName: string | null }[]; others: number } | null;
    noShows: number;
    /** What became of the text messages to the patient; null when they do not apply. */
    sms: { state: 'sent' | 'delivered' | 'failed' | 'off' | 'number' | 'limit'; kinds: { kind: string; state: string }[] } | null;
    chatUrl: string | null;
    /** The clinic's page about this patient; null for doctors and for those without chats. */
    patientUrl: string | null;
    message: PatientMessage | null;
    allowedStatuses: Status[];
    /** Reception's: find another doctor for a visit that needs attention. */
    canEdit: boolean;
    /** Change the time or hand it over (a doctor needs the switches for it). */
    canMove: boolean;
    canCancel: boolean;
}

export interface TimeOffBlock {
    id: number;
    doctorId: number | null;
    reason: TimeOffReason;
    reasonLabel: string;
    note: string | null;
    date: string;
    start: string;
    end: string;
    allDay: boolean;
}

export interface BookableDoctor {
    id: number;
    name: string;
    color: string;
}

export interface BookableService {
    id: number;
    name: string;
    category: string | null;
    price: number | null;
    duration: number;
    doctors: { id: number; duration: number }[];
}

/** Status words as translation keys, with the pill tone. */
export const STATUS: Record<Status, { label: string; tone: 'neutral' | 'accent' | 'success' | 'warning' | 'danger' }> = {
    pending: { label: 'Waiting for confirmation', tone: 'warning' },
    confirmed: { label: 'Confirmed', tone: 'accent' },
    arrived: { label: 'Arrived', tone: 'success' },
    completed: { label: 'Completed', tone: 'neutral' },
    cancelled: { label: 'Cancelled', tone: 'neutral' },
    no_show: { label: 'Did not come', tone: 'danger' },
};

export const REASONS: { value: TimeOffReason; label: string }[] = [
    { value: 'sick', label: 'Sick' },
    { value: 'vacation', label: 'Vacation' },
    { value: 'holiday', label: 'Holiday' },
    { value: 'training', label: 'Training' },
    { value: 'other', label: 'Other' },
];

export function toMinutes(time: string): number {
    const [hours, minutes] = time.split(':').map(Number);

    return hours * 60 + minutes;
}

export function toTime(minutes: number): string {
    return `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
}

/** "Y-m-d" moved by whole days (UTC arithmetic, so no clock change can skip a day). */
export function addDays(date: string, days: number): string {
    const value = new Date(`${date}T00:00:00Z`);
    value.setUTCDate(value.getUTCDate() + days);

    return value.toISOString().slice(0, 10);
}

/** ISO weekday: 1 = Monday. */
export function weekdayOf(date: string): number {
    return new Date(`${date}T00:00:00Z`).getUTCDay() || 7;
}

// Written out: browsers' Intl often lacks Georgian month and day names.
const MONTHS = {
    ka: ['იანვარი', 'თებერვალი', 'მარტი', 'აპრილი', 'მაისი', 'ივნისი', 'ივლისი', 'აგვისტო', 'სექტემბერი', 'ოქტომბერი', 'ნოემბერი', 'დეკემბერი'],
    en: ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
};

export const WEEKDAYS = {
    ka: ['ორშაბათი', 'სამშაბათი', 'ოთხშაბათი', 'ხუთშაბათი', 'პარასკევი', 'შაბათი', 'კვირა'],
    en: ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
};

export function monthName(month: number, locale: Locale): string {
    return MONTHS[locale === 'ka' ? 'ka' : 'en'][month - 1];
}

export function monthDay(date: string, locale: Locale): string {
    const [, month, day] = date.split('-').map(Number);

    return `${day} ${MONTHS[locale === 'ka' ? 'ka' : 'en'][month - 1]}`;
}

/** With the year, for what may be years ago. */
export function fullDate(date: string, locale: Locale): string {
    return `${monthDay(date, locale)} ${date.slice(0, 4)}`;
}

export function longDate(date: string, locale: Locale): string {
    return `${WEEKDAYS[locale === 'ka' ? 'ka' : 'en'][weekdayOf(date) - 1]}, ${monthDay(date, locale)}`;
}

/** The current date and minute of day on the clinic's clock, refreshed twice a minute. */
export function useClinicNow(timezone: string): { date: string; minutes: number } {
    const read = () => {
        const parts = Object.fromEntries(
            new Intl.DateTimeFormat('en-GB', { timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
                .formatToParts(new Date())
                .map((part) => [part.type, part.value]),
        );

        return { date: `${parts.year}-${parts.month}-${parts.day}`, minutes: Number(parts.hour) * 60 + Number(parts.minute) };
    };
    const [now, setNow] = useState(read);

    useEffect(() => {
        const timer = window.setInterval(() => setNow(read()), 30_000);

        return () => window.clearInterval(timer);
    }, [timezone]);

    return now;
}

/** A JSON read for a sheet: nothing while `url` is null; answers for an older address are dropped. */
export function useJson<T>(url: string | null): { data: T | null; loading: boolean; failed: boolean; reload: () => void } {
    const [state, setState] = useState<{ url: string | null; data: T | null; loading: boolean; failed: boolean }>({ url: null, data: null, loading: false, failed: false });
    const [round, setRound] = useState(0);

    useEffect(() => {
        if (url === null) {
            return;
        }

        let current = true;
        setState((previous) => ({ url, data: previous.url === url ? previous.data : null, loading: true, failed: false }));
        send<T>('GET', url)
            .then((data) => current && setState({ url, data, loading: false, failed: false }))
            .catch(() => current && setState({ url, data: null, loading: false, failed: true }));

        return () => {
            current = false;
        };
    }, [url, round]);

    const fresh = url !== null && state.url === url;

    return {
        data: fresh ? state.data : null,
        loading: url !== null && (!fresh || state.loading),
        failed: fresh && state.failed,
        reload: () => setRound((value) => value + 1),
    };
}

export function useMedia(query: string): boolean {
    const [matches, setMatches] = useState(() => typeof window !== 'undefined' && window.matchMedia(query).matches);

    useEffect(() => {
        const media = window.matchMedia(query);
        const change = () => setMatches(media.matches);
        change();
        media.addEventListener('change', change);

        return () => media.removeEventListener('change', change);
    }, [query]);

    return matches;
}
