import { usePage } from '@inertiajs/react';
import { Briefcase, CalendarClock, Car, Dumbbell, Flower2, PawPrint, Scissors, Sparkles, Stethoscope, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { useT } from '@/lib/i18n';
import { currencySymbol, symbolFirst } from '@/lib/money';
import type { AppointmentKind, BusinessType, SharedProps } from '@/types/global';

/** Whether the current shop sells from Georgia: Georgian-only features (Trackings.ge, the 1% tax, +995 phones) follow this. */
export function useIsGeorgian(): boolean {
    return usePage<SharedProps>().props.shop?.isGeorgian ?? true;
}

/** The current business type; a shop until the page says otherwise. */
export function useBusinessType(): BusinessType {
    return usePage<SharedProps>().props.shop?.businessType ?? 'shop';
}

/** Whether the current business is a clinic: no products or orders there, so their screens and buttons are hidden. */
export function useIsClinic(): boolean {
    return usePage<SharedProps>().props.shop?.businessType === 'clinic';
}

/** Whether the current business runs on the booking engine (a clinic or an appointments business): services, specialists, calendars. */
export function useHasBookings(): boolean {
    const type = usePage<SharedProps>().props.shop?.businessType;

    return type === 'clinic' || type === 'appointments';
}

/** Whether the current business is a barbershop, salon, studio or any other appointments business (everyday wording, no medical look). */
export function useIsAppointments(): boolean {
    return usePage<SharedProps>().props.shop?.businessType === 'appointments';
}

/** Whether the signed-in person is a clinic's doctor (with a login of their own, not the owner). */
export function useIsDoctor(): boolean {
    return usePage<SharedProps>().props.shop?.role === 'doctor';
}

/** Whether the current business is an AI responder: it only answers questions in chats, so products, orders and bookings are hidden. */
export function useIsResponder(): boolean {
    return usePage<SharedProps>().props.shop?.businessType === 'responder';
}

/** What the person writing in a chat is called when their name is unknown: a patient, a customer or a buyer. */
export function usePersonLabel(): string {
    const t = useT();
    const type = useBusinessType();

    return type === 'clinic' || type === 'appointments' ? t('Patient') : type === 'responder' ? t('Customer') : t('Buyer');
}

/** Whether the current business is an online shop (the only type with products, orders and stock). */
export function useIsShop(): boolean {
    return usePage<SharedProps>().props.shop?.businessType === 'shop';
}

/**
 * Props for a price TextField: the shop's currency symbol after the number for lari ("25 ₾"),
 * before it for dollars and euros ("$25").
 */
export function useMoneyAdornment(): { prefix?: ReactNode; trailing?: ReactNode } {
    // Reading the shared prop keeps the field in step when the shop's currency changes.
    usePage<SharedProps>().props.shop?.currency;
    const symbol = currencySymbol();

    if (symbolFirst()) {
        return { prefix: symbol };
    }

    return { trailing: <span className="pr-4 text-body text-fg-3 select-none">{symbol}</span> };
}

const KIND_ICONS: Record<AppointmentKind, LucideIcon> = {
    barbershop: Scissors,
    hair_beauty: Scissors,
    nails: Sparkles,
    spa: Flower2,
    tattoo: Sparkles,
    fitness: Dumbbell,
    pets: PawPrint,
    auto: Car,
    pro: Briefcase,
    other: CalendarClock,
};

/**
 * The icon for "services": a stethoscope for a clinic, a plain one for what an appointments business does (scissors for
 * a barbershop, a dumbbell for a trainer...). Never a medical icon outside a clinic.
 */
export function useServiceIcon(): LucideIcon {
    const shop = usePage<SharedProps>().props.shop;

    if (shop?.businessType !== 'appointments') {
        return Stethoscope;
    }

    return KIND_ICONS[shop.appointmentKind ?? 'other'] ?? CalendarClock;
}
