import type { HeroStyle } from './themes';

/**
 * The photo places of each hero, in the order they are filled, with the shape each is drawn at (width / height). The
 * editor frames the owner's photos to these shapes; the heroes in Home.tsx draw them. Typographic heroes have none.
 */
export const HERO_SLOTS: Partial<Record<HeroStyle, { ratio: number; label: string }[]>> = {
    editorial: [
        { ratio: 3 / 4, label: 'Large photo' },
        { ratio: 4 / 5, label: 'Small photo' },
    ],
    kinetic: [
        { ratio: 3 / 4, label: 'First photo' },
        { ratio: 3 / 4, label: 'Second photo' },
        { ratio: 3 / 4, label: 'Third photo' },
    ],
    spotlight: [
        { ratio: 4 / 5, label: 'Middle photo' },
        { ratio: 3 / 4, label: 'Left photo' },
        { ratio: 3 / 4, label: 'Right photo' },
    ],
    mosaic: [
        { ratio: 3 / 4, label: 'Tall photo' },
        { ratio: 4 / 5, label: 'Top photo' },
        { ratio: 4 / 5, label: 'Bottom photo' },
    ],
    showcase: [
        { ratio: 1, label: 'First photo' },
        { ratio: 1, label: 'Second photo' },
        { ratio: 1, label: 'Third photo' },
        { ratio: 1, label: 'Fourth photo' },
    ],
};
