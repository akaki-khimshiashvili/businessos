import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { currencySymbol, symbolFirst } from '@/lib/money';
import type { SharedProps } from '@/types/global';

/** Whether the current shop sells from Georgia: Georgian-only features (Trackings.ge, the 1% tax, +995 phones) follow this. */
export function useIsGeorgian(): boolean {
    return usePage<SharedProps>().props.shop?.isGeorgian ?? true;
}

/** Whether the current business is a clinic: no products or orders there, so their screens and buttons are hidden. */
export function useIsClinic(): boolean {
    return usePage<SharedProps>().props.shop?.businessType === 'clinic';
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
