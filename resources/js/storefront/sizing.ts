import type { Product } from './types';

/**
 * The size advisor's arithmetic (no React here): standard European size charts, a body estimated from height, weight
 * and shape, and which of a product's own sizes suits it.
 *
 * Everything is compared as a "position" on the chart: 3.0 to 4.0 is the fourth row (M), 3.9 is an M close to an L. A
 * product's sizes are stretches of the same line, so letters ("M"), doubles ("S/M") and numbers ("38") work alike.
 */
export type Audience = 'women' | 'men';
export type Measure = 'bust' | 'waist' | 'hips';
export type Garment = 'top' | 'bottom' | 'full';
/** -1 slimmer, 0 average, 1 fuller. */
export type Shape = -1 | 0 | 1;
export type FitChoice = 'close' | 'designed' | 'relaxed';

/** What a buyer told the advisor (kept on their device only). Always metric, whatever units they see. */
export interface FitProfile {
    audience: Audience;
    height: number;
    weight: number;
    bust: Shape;
    stomach: Shape;
    hips: Shape;
    fit: FitChoice;
}

type Range = readonly [number, number];
export type Body = Record<Measure, number>;

export interface ChartRow {
    size: string;
    /** The European numbers the letter covers. */
    eu: readonly number[];
    /** Centimetres on the body. */
    bust: Range;
    waist: Range;
    hips: Range;
}

export const CHARTS: Record<Audience, readonly ChartRow[]> = {
    women: [
        { size: 'XXS', eu: [32], bust: [75, 79], waist: [58, 62], hips: [84, 88] },
        { size: 'XS', eu: [34], bust: [79, 83], waist: [62, 66], hips: [88, 92] },
        { size: 'S', eu: [36], bust: [83, 87], waist: [66, 70], hips: [92, 96] },
        { size: 'M', eu: [38], bust: [87, 91], waist: [70, 74], hips: [96, 100] },
        { size: 'L', eu: [40], bust: [91, 96], waist: [74, 79], hips: [100, 105] },
        { size: 'XL', eu: [42], bust: [97, 102], waist: [80, 85], hips: [106, 111] },
        { size: 'XXL', eu: [44], bust: [102, 108], waist: [85, 91], hips: [111, 117] },
        { size: '3XL', eu: [46], bust: [108, 114], waist: [91, 97], hips: [117, 123] },
        { size: '4XL', eu: [48], bust: [115, 123], waist: [98, 106], hips: [124, 132] },
        { size: '5XL', eu: [50], bust: [123, 131], waist: [106, 114], hips: [132, 140] },
    ],
    // Chest ranges as large retailers publish them (Primark: M 97-102, L 103-108, XL 109-118; ASOS and Nike are alike); the
    // European number is half the chest.
    men: [
        { size: 'XS', eu: [42, 44], bust: [82, 90], waist: [70, 78], hips: [84, 90] },
        { size: 'S', eu: [46], bust: [90, 96], waist: [78, 84], hips: [90, 95] },
        { size: 'M', eu: [48, 50], bust: [96, 102], waist: [84, 90], hips: [95, 100] },
        { size: 'L', eu: [52], bust: [102, 108], waist: [90, 96], hips: [100, 105] },
        { size: 'XL', eu: [54, 56], bust: [108, 116], waist: [96, 104], hips: [105, 112] },
        { size: 'XXL', eu: [58, 60], bust: [116, 124], waist: [104, 113], hips: [112, 119] },
        { size: '3XL', eu: [62, 64], bust: [124, 132], waist: [113, 122], hips: [119, 126] },
        { size: '4XL', eu: [66, 68], bust: [132, 140], waist: [122, 131], hips: [126, 133] },
    ],
};

export const LIMITS = { height: [140, 210], weight: [35, 160] } as const;

export const DEFAULTS: Record<Audience, FitProfile> = {
    women: { audience: 'women', height: 165, weight: 60, bust: 0, stomach: 0, hips: 0, fit: 'designed' },
    men: { audience: 'men', height: 178, weight: 78, bust: 0, stomach: 0, hips: 0, fit: 'designed' },
};

export function isFitProfile(value: unknown): value is FitProfile {
    if (typeof value !== 'object' || value === null) {
        return false;
    }

    const profile = value as Record<string, unknown>;
    const within = (number: unknown, [min, max]: readonly [number, number]) => typeof number === 'number' && number >= min && number <= max;
    const isShape = (shape: unknown) => shape === -1 || shape === 0 || shape === 1;

    return (
        (profile.audience === 'women' || profile.audience === 'men') &&
        within(profile.height, LIMITS.height) &&
        within(profile.weight, LIMITS.weight) &&
        isShape(profile.bust) &&
        isShape(profile.stomach) &&
        isShape(profile.hips) &&
        (profile.fit === 'close' || profile.fit === 'designed' || profile.fit === 'relaxed')
    );
}

/* The body ----------------------------------------------------------------------------------------------------- */

/**
 * How measurements follow from height and BMI: regressions over measured people, not guesses. Chest: ANSUR II (US Army,
 * 4,082 men and 1,986 women). Waist and hips: ANSUR II with NHANES 2017-2020 (US adults of 18-59). Women's waist starts
 * lower than in both, as they measure at the navel and size charts at the narrowest point.
 */
const AVERAGE: Record<Audience, { height: number; bmi: number } & Record<Measure, { at: number; perBmi: number; perCm: number }>> = {
    women: {
        height: 165,
        bmi: 22,
        bust: { at: 88.5, perBmi: 1.94, perCm: 0.28 },
        waist: { at: 72, perBmi: 2.36, perCm: 0.3 },
        hips: { at: 96.3, perBmi: 1.85, perCm: 0.41 },
    },
    men: {
        height: 178,
        bmi: 24.6,
        bust: { at: 100.6, perBmi: 1.94, perCm: 0.31 },
        waist: { at: 87.3, perBmi: 2.52, perCm: 0.31 },
        hips: { at: 98, perBmi: 1.67, perCm: 0.38 },
    },
};

/** Centimetres a "slimmer" or "fuller" answer moves each measurement: about one standard deviation among people of the same height and weight. */
const SHAPE_CM: Body = { bust: 4, waist: 5, hips: 4 };

export function estimateBody(profile: FitProfile): Body {
    const average = AVERAGE[profile.audience];
    const bmi = profile.weight / (profile.height / 100) ** 2;
    const measure = (name: Measure, shape: Shape) =>
        average[name].at + average[name].perBmi * (bmi - average.bmi) + average[name].perCm * (profile.height - average.height) + shape * SHAPE_CM[name];

    return { bust: measure('bust', profile.bust), waist: measure('waist', profile.stomach), hips: measure('hips', profile.hips) };
}

/* The product -------------------------------------------------------------------------------------------------- */

const FULL = /კაბ|სარაფან|კომბინეზონ|ხალათ|პიჟამ|პენუარ|dress|gown|\brobe|jumpsuit|romper|overalls|pyjama|pajama|\bsuits?\b|плать|сарафан|комбинезон|халат|пижам/iu;
const BOTTOM = /შარვ|ჯინს|ქვედაბოლ|ქვედატან|შორტ|ლეგინს|\bpants|trouser|\bjeans|skirt|\bshorts|legging|joggers|брюк|джинс|юбк|шорт|леггинс/iu;
const TOP = /მაისურ|პერანგ|სვიტ[ეშ]რ|ჰუდ|ჟაკეტ|ქურთუკ|პალტო|ბლუზ|პიჯაკ|ჟილეტ|კარდიგან|პულოვერ|(?<!\p{L})ტოპ|shirt|\btops?\b|sweater|hoodie|jacket|\bcoat|blouse|blazer|\bvest|cardigan|pullover|jumper|футболк|рубашк|свит|куртк|пальто|блуз|пиджак|худи/iu;
const JEANS = /ჯინს|\bjeans|denim|джинс/iu;
/** Worn, but not sized by bust, waist and hips. */
const OTHER_SIZING = /ფეხსაცმ|ბოტას|(?<!\p{L})კედ|ჩექმ|სანდალ|ქამ[აერ]|ქუდ|ხელთათმ|წინდ|ბეჭ[ე]?დ|ჩანთ|სამკაულ|აქსესუარ|ბიუსტჰალტერ|shoe|sneaker|\bboots?\b|sandal|\bheels|\bbelt|\bhats?\b|\bcaps?\b|glove|\bsocks?\b|\brings?\b|\bbags?\b|jewel|accessor|\bbras?\b|обув|кроссов|ботин|сапог|ремень|шапк|перчат|носк|кольц|сумк/iu;
const CHILDREN = /ბავშვ|ჩვილ|\bkids?\b|child|\bbaby|toddler|\bboys?\b|\bgirls\b|детск|малыш/iu;
const MEN = /კაც|ვაჟ|\bmen\b|\bmen['’]?s\b|\bman\b|\bmale\b|муж/iu;
const WOMEN = /ქალ(?!აქ)|women|woman|\blad(?:y|ies)|\bfemale|жен/iu;

/** What kind of clothing it is by its words; "none": something these charts do not cover; null: the words do not say. */
function garmentOf(text: string): Garment | 'none' | null {
    return FULL.test(text) ? 'full' : BOTTOM.test(text) ? 'bottom' : TOP.test(text) ? 'top' : OTHER_SIZING.test(text) ? 'none' : null;
}

const LETTER_ALIASES: Record<string, string> = { '2XS': 'XXS', '2XL': 'XXL', XXXL: '3XL', XXXXL: '4XL', XXXXXL: '5XL' };
const LETTER = /^(?:X{0,2}S|2XS|M|X{0,5}L|[2-5]XL)$/;

/** Where one of the product's sizes lies on the chart; null when it is not a size of this chart ("One size", "Tall"). */
function placeOf(label: string, audience: Audience): Range | null {
    const tokens = label
        .toUpperCase()
        .split(/[\s/\-–—(),]+/)
        .filter((token) => token !== '' && token !== 'EU');
    // "M (38)" says the same twice: the letter is enough.
    const letters = tokens.filter((token) => LETTER.test(token));

    if (tokens.length === 0 || tokens.some((token) => !LETTER.test(token) && !/^\d{2}$/.test(token))) {
        return null;
    }

    const chart = CHARTS[audience];
    const places = (letters.length > 0 ? letters : tokens).map((token): Range | null => {
        if (letters.length > 0) {
            const row = chart.findIndex((item) => item.size === (LETTER_ALIASES[token] ?? token));

            return row < 0 ? null : [row, row + 1];
        }

        const row = chart.findIndex((item) => item.eu.includes(Number(token)));

        if (row < 0) {
            return null;
        }

        const share = 1 / chart[row].eu.length;
        const start = row + chart[row].eu.indexOf(Number(token)) * share;

        return [start, start + share];
    });

    if (places.some((place) => place === null)) {
        return null;
    }

    return [Math.min(...places.map((place) => place![0])), Math.max(...places.map((place) => place![1]))];
}

export interface PlacedSize {
    /** As the shop wrote it. */
    label: string;
    from: number;
    to: number;
}

/** How a product can be sized: whose charts fit it, and where its sizes lie on each. */
export interface ProductSizing {
    garment: Garment;
    sizes: Partial<Record<Audience, PlacedSize[]>>;
    /** The charts that fit, the likelier first. */
    audiences: Audience[];
    /** The product's own words say whose it is ("Men's shirts"). */
    stated: Audience | null;
}

/** Null: the advisor cannot help with this product (shoes, rings, children's clothes, one size). */
export function productSizing(product: Product, shopType: string): ProductSizing | null {
    const names = [product.name, product.nameEn, product.otherName].filter(Boolean).join(' ');
    const categories = [product.category, product.categoryEn].filter(Boolean).join(' ');
    const words = `${categories} ${names}`;
    // The category knows best: "Dress with a belt" in Dresses is a dress.
    const garment = garmentOf(categories) ?? garmentOf(names);

    if (garment === 'none' || CHILDREN.test(words) || (garment === null && shopType !== 'clothing')) {
        return null;
    }

    const isNumber = (label: string) => /^\D*\d{2}\D*$/.test(label) && !/[SML]/i.test(label);

    // Jeans in numbers are waist inches, not European sizes.
    if (JEANS.test(words) && product.sizes.some(isNumber)) {
        return null;
    }

    const stated = WOMEN.test(words) ? 'women' : MEN.test(words) ? 'men' : null;
    const sizes: ProductSizing['sizes'] = {};

    for (const audience of ['women', 'men'] as const) {
        const placed: PlacedSize[] = [];
        let foreign = false;

        for (const label of product.sizes) {
            const place = placeOf(label, audience);

            if (place) {
                placed.push({ label, from: place[0], to: place[1] });
            } else if (isNumber(label)) {
                // One number outside the chart: the numbers mean something else (collars, inches, the other chart).
                foreign = true;
            }
        }

        if (placed.length > 0 && !foreign) {
            sizes[audience] = placed.sort((a, b) => a.from + a.to - (b.from + b.to));
        }
    }

    const audiences = (stated === 'men' ? (['men', 'women'] as const) : (['women', 'men'] as const)).filter((audience) => sizes[audience]);

    return audiences.length > 0 ? { garment: garment ?? 'full', sizes, audiences, stated } : null;
}

/** Whether a saved profile speaks for this product too: a woman's measurements say nothing about a men's shirt. */
export function profileSuits(profile: FitProfile | null, sizing: ProductSizing): profile is FitProfile {
    return profile !== null && sizing.audiences.includes(profile.audience) && (sizing.stated === null || sizing.stated === profile.audience);
}

/* The advice --------------------------------------------------------------------------------------------------- */

/** How much each measurement decides, by what the item covers. */
const WEIGHTS: Record<Audience, Record<Garment, Body>> = {
    women: {
        top: { bust: 0.7, waist: 0.2, hips: 0.1 },
        bottom: { bust: 0, waist: 0.5, hips: 0.5 },
        full: { bust: 0.4, waist: 0.3, hips: 0.3 },
    },
    // A man's shirt hangs from the chest and shoulders and catches on the stomach; the hips never decide it.
    men: {
        top: { bust: 0.65, waist: 0.35, hips: 0 },
        bottom: { bust: 0, waist: 0.65, hips: 0.35 },
        full: { bust: 0.45, waist: 0.35, hips: 0.2 },
    },
};

/** The measurements that decide a garment's size: the only ones worth asking about and showing. */
export function measuresFor(audience: Audience, garment: Garment): Measure[] {
    return (['bust', 'waist', 'hips'] as const).filter((measure) => WEIGHTS[audience][garment][measure] > 0);
}

/** How far along the chart each way of wearing moves the choice, in sizes. */
const FIT_SHIFT: Record<FitChoice, number> = { close: -0.5, designed: 0, relaxed: 1 };

/** This far past either end of the chart still counts as its first or last size. */
const REACH = 0.6;

/** Regular lengths are cut for people up to about here (Nike sells separate "Tall" tops above it). */
const TALL: Record<Audience, number> = { women: 175, men: 185 };

/** Past that, tops and dresses run short in the body and sleeves: up to half a size more. */
function lengthShift(profile: FitProfile, garment: Garment): number {
    return garment === 'bottom' ? 0 : Math.min(0.5, Math.max(0, (profile.height - TALL[profile.audience]) * 0.035));
}

/** This close to the next size: worth telling. */
const NEAR = 0.22;

function positionOf(value: number, audience: Audience, measure: Measure): number {
    const rows = CHARTS[audience];
    // Rows meet halfway between them, so no value falls into a gap ("96" to "97").
    const edges = [rows[0][measure][0], ...rows.slice(1).map((row, index) => (rows[index][measure][1] + row[measure][0]) / 2), rows[rows.length - 1][measure][1]];
    const above = edges.findIndex((edge) => value < edge);
    const row = above < 0 ? rows.length - 1 : Math.max(0, above - 1);

    return row + (value - edges[row]) / (edges[row + 1] - edges[row]);
}

/** The size one measurement alone would be ("XL"). */
export function sizeByMeasure(value: number, audience: Audience, measure: Measure): string {
    const rows = CHARTS[audience];

    return rows[Math.min(rows.length - 1, Math.max(0, Math.floor(positionOf(value, audience, measure))))].size;
}

export interface Advice {
    body: Body;
    /** The product's size to take; null when it has none that would fit. */
    size: string | null;
    /** The size on the chart ("XL"), whether the product has it or not; null: beyond the chart. */
    chartSize: string | null;
    /** The product's size closest to the buyer's (the same as `size` when there is one). */
    closest: string;
    /** When there is none that fits: how the closest one is off. */
    closestIs: 'smaller' | 'larger';
    /** Close to the size next to it. */
    near: { size: string; direction: 'up' | 'down' } | null;
}

export function advise(profile: FitProfile, sizing: ProductSizing): Advice | null {
    const sizes = sizing.sizes[profile.audience];

    if (!sizes) {
        return null;
    }

    const body = estimateBody(profile);
    const weights = WEIGHTS[profile.audience][sizing.garment];
    const measures = measuresFor(profile.audience, sizing.garment);
    const positions = measures.map((measure) => positionOf(body[measure], profile.audience, measure));
    const mean = positions.reduce((sum, position, index) => sum + position * weights[measures[index]], 0);
    // Too small somewhere is worse than loose elsewhere: the fullest measurement pulls the size up a little.
    const wanted = mean + 0.3 * (Math.max(...positions) - mean) + lengthShift(profile, sizing.garment) + FIT_SHIFT[profile.fit];
    const rows = CHARTS[profile.audience];
    const inChart = wanted >= -REACH && wanted <= rows.length + REACH;
    const position = inChart ? Math.min(rows.length - 0.001, Math.max(0, wanted)) : wanted;

    const gap = (size: PlacedSize) => Math.max(size.from - position, position - size.to, 0);
    const centre = (size: PlacedSize) => Math.abs((size.from + size.to) / 2 - position);
    const best = sizes.reduce((current, size) => (gap(size) < gap(current) || (gap(size) === gap(current) && centre(size) < centre(current)) ? size : current));
    // Never rounded into a size it is not: a jacket that ends at L is not an XL's size.
    const fits = gap(best) === 0;
    const index = sizes.indexOf(best);
    const row = inChart ? rows[Math.floor(position)] : null;

    let near: Advice['near'] = null;

    if (fits) {
        const larger = sizes[index + 1];
        const smaller = sizes[index - 1];

        if (larger && best.to - position < NEAR && larger.from - best.to < 0.01) {
            near = { size: larger.label, direction: 'up' };
        } else if (smaller && position - best.from < NEAR && best.from - smaller.to < 0.01) {
            near = { size: smaller.label, direction: 'down' };
        }
    }

    return { body, size: fits ? best.label : null, chartSize: row?.size ?? null, closest: best.label, closestIs: best.to <= position ? 'smaller' : 'larger', near };
}

/** The chart row a product's size starts on, to mark it in the table. */
export function rowsOf(label: string | null, sizing: ProductSizing, audience: Audience): number[] {
    const size = sizing.sizes[audience]?.find((item) => item.label === label);

    return size ? CHARTS[audience].map((_, index) => index).filter((index) => index < size.to && index + 1 > size.from) : [];
}

/* Units -------------------------------------------------------------------------------------------------------- */

export const CM_PER_INCH = 2.54;
export const KG_PER_POUND = 0.45359237;

export function feetAndInches(cm: number): { feet: number; inches: number } {
    const total = Math.round(cm / CM_PER_INCH);

    return { feet: Math.floor(total / 12), inches: total % 12 };
}
