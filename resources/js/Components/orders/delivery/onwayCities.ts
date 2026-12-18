export interface OnwayCity {
    id: number;
    name: string;
}

/**
 * The destination a typed city means, or null when unknown or ambiguous. Same rule as OnwayCities::matchByName: the first
 * step that finds exactly one wins: the whole name; the part before " > "; the part after it.
 */
export function matchCity(cities: OnwayCity[], typed: string): OnwayCity | null {
    const wanted = typed.trim().toLowerCase();

    if (wanted === '') {
        return null;
    }

    const parts = (city: OnwayCity) => city.name.split(' > ').map((part) => part.trim().toLowerCase());
    const steps: ((city: OnwayCity) => boolean)[] = [
        (city) => city.name.toLowerCase() === wanted,
        (city) => parts(city)[0] === wanted,
        (city) => parts(city).length > 1 && parts(city).at(-1) === wanted,
    ];

    for (const matches of steps) {
        const found = cities.filter(matches);

        if (found.length === 1) {
            return found[0];
        }

        if (found.length > 1) {
            return null;
        }
    }

    return null;
}
