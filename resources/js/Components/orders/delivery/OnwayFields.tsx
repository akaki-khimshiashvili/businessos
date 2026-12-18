import { Link } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Toggle } from '@/Components/ui/Toggle';
import { useLocale, useT } from '@/lib/i18n';
import { formatMoney } from '@/lib/money';
import { OnwayRestrictions, OnwayValueWarning } from '../OnwayRestrictions';
import { snapWeight, WeightBrackets } from '../WeightBrackets';
import { CityCombobox } from './CityCombobox';
import { matchCity, type OnwayCity } from './onwayCities';
import type { DeliveryFieldsEntry, DeliveryFieldsProps } from './types';

/**
 * Onway.ge's way of creating an order: the delivery city from Onway's own list, the parcel weight in Onway's brackets (worked
 * out from the products' weights), fragile, and what Onway cannot carry. Saving the order sends it to Onway.
 */
function OnwayFields({ value, onChange, errors, options, lines, total, paymentType, city, setCity }: DeliveryFieldsProps) {
    const t = useT();
    const locale = useLocale();
    const cities = (options.cities ?? []) as OnwayCity[];
    // Once the owner picks a weight, it is no longer worked out from the products.
    const [weightTouched, setWeightTouched] = useState(false);

    // The parcel weight (same rule as OnwayShipper::parcelWeightFor): known only when every line is a catalog product with a
    // weight; then qty x kg per piece, summed and snapped up to Onway's bracket. If any line has no weight (a custom item, or
    // a product without one) it is unknown (empty): never guessed, the owner picks it.
    const unweighted = lines.filter((line) => line.productId === null || Number.isNaN(Number.parseFloat(line.weightKg ?? '')));
    const calculatedWeight = lines.length > 0 && unweighted.length === 0 ? String(snapWeight(lines.reduce((sum, line) => sum + Number.parseFloat(line.weightKg ?? '0') * line.qty, 0))) : '';
    const weightFromProducts = !weightTouched;

    useEffect(() => {
        if (weightFromProducts && value.weight !== calculatedWeight) {
            onChange({ ...value, weight: calculatedWeight });
        }
    }, [weightFromProducts, calculatedWeight]); // eslint-disable-line react-hooks/exhaustive-deps

    // The city typed on the order is matched to Onway's list when it clearly means one destination; otherwise the owner picks.
    useEffect(() => {
        if (value.city_id === '' || value.city_id === undefined) {
            const match = matchCity(cities, city);

            if (match) {
                onChange({ ...value, city_id: String(match.id) });
            }
        }
    }, []); // eslint-disable-line react-hooks/exhaustive-deps

    const courierCollects = paymentType === 'cod' ? total : 0;

    return (
        <>
            <p className="text-footnote text-fg-2">{t('Saving the order also sends it to Onway.ge. The buyer’s phone, the city and the address are needed.')}</p>
            <CityCombobox
                label={`${t('Delivery city')} *`}
                cities={cities}
                value={value.city_id ? Number(value.city_id) : null}
                onChange={(picked) => {
                    onChange({ ...value, city_id: String(picked.id) });
                    setCity(picked.name);
                }}
                error={errors.city_id}
                hint={t('Onway delivers to the places on its own list.')}
            />
            {weightFromProducts && calculatedWeight === '' && unweighted.length > 0 && (
                <p role="note" className="rounded-lg bg-warning-soft px-4 py-3 text-footnote text-warning">
                    {t('Add a weight to :names, or pick the parcel weight yourself.', { names: [...new Set(unweighted.map((line) => line.name))].join(', ') })}
                    {unweighted
                        .filter((line) => line.productId !== null)
                        .map((line) => (
                            <Link key={line.key} href={route('products.edit', line.productId as number)} target="_blank" className="ml-2 font-semibold underline">
                                {t('Edit')}
                            </Link>
                        ))}
                </p>
            )}
            <WeightBrackets
                value={value.weight ?? ''}
                onChange={(weight) => {
                    setWeightTouched(true);
                    onChange({ ...value, weight });
                }}
                allowOther
                error={errors.weight}
                hint={weightFromProducts && calculatedWeight !== '' ? t('Calculated from the products’ weights, you can change it.') : undefined}
            />
            <OnwayValueWarning total={total} />
            <p className="text-footnote text-fg-3">{t('Onway’s fee is billed to you, not to the buyer.')}</p>
            <OnwayRestrictions />
            <Toggle checked={Boolean(value.brittle)} onChange={(brittle) => onChange({ ...value, brittle })} label={t('Fragile')} description={t('The courier handles the parcel with care.')} />
            <p className="rounded-lg bg-surface-2 px-4 py-3 text-callout text-fg">
                {courierCollects > 0 ? t('The courier collects :amount from the buyer.', { amount: formatMoney(courierCollects, locale) }) : t('Paid, nothing to collect.')}
            </p>
        </>
    );
}

export const onwayEntry: DeliveryFieldsEntry = {
    Fields: OnwayFields,
    defaults: { city_id: '', weight: '', brittle: false },
    requiresAddress: true,
    title: 'Onway.ge delivery',
};
