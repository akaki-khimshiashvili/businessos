import type { ComponentType } from 'react';

/** One line of the order being made, as a delivery service needs to see it. */
export interface DeliveryLine {
    key: string;
    name: string;
    /** The catalog product, or null for a typed-in item. */
    productId: number | null;
    qty: number;
    /** Kilograms per piece ("0.3"); null when unknown. */
    weightKg: string | null;
}

/** What a delivery service's fields get from the order form. */
export interface DeliveryFieldsProps {
    /** This service's own values (form.data.delivery[courier]). */
    value: Record<string, any>; // eslint-disable-line @typescript-eslint/no-explicit-any
    onChange: (value: Record<string, any>) => void; // eslint-disable-line @typescript-eslint/no-explicit-any
    /** The service's server errors, by field ("weight", "city_id"). */
    errors: Record<string, string | undefined>;
    /** What the service asked the server to load (its formOptions). */
    options: Record<string, any>; // eslint-disable-line @typescript-eslint/no-explicit-any
    lines: DeliveryLine[];
    /** The order total in minor units, and how the buyer pays (the courier collects it for cash on delivery). */
    total: number;
    paymentType: string;
    /** The city typed on the order, and a way to replace it (a service may set it to the name from its own list). */
    city: string;
    setCity: (city: string) => void;
}

/** What the generic form needs to know about a service's way of creating an order. */
export interface DeliveryFieldsEntry {
    Fields: ComponentType<DeliveryFieldsProps>;
    /** The values a new order starts with. */
    defaults: Record<string, any>; // eslint-disable-line @typescript-eslint/no-explicit-any
    /** The buyer's phone, the city and the address must be filled in (they are marked as required). */
    requiresAddress: boolean;
    /** Shown as the heading of the service's panel. */
    title: string;
}
