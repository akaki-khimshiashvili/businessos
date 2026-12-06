/**
 * Georgian shops type a mobile number after a fixed "+995"; shops elsewhere type the whole international number.
 */
export function phoneFieldProps(isGeorgian: boolean): { prefix?: string; placeholder: string } {
    return isGeorgian ? { prefix: '+995', placeholder: '555 12 34 56' } : { placeholder: '+1 212 555 0123' };
}
