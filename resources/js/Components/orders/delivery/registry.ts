import type { Courier } from '../shared';
import { onwayEntry } from './OnwayFields';
import type { DeliveryFieldsEntry } from './types';

/**
 * How the create-order form follows each delivery service's own way. A service without an entry (own delivery) has no extra
 * fields. Adding a service: write its fields component and add one entry here (see DeliveryService.php for the whole list).
 */
export const deliveryFields: Partial<Record<Courier, DeliveryFieldsEntry>> = {
    onway: onwayEntry,
};
