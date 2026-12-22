import { ArrowLeft, ArrowRight, Lock, Minus, Plus } from 'lucide-react';
import { useEffect, useId, useLayoutEffect, useMemo, useRef, useState, type CSSProperties, type ReactNode, type RefObject } from 'react';
import { useT } from './i18n';
import {
    advise,
    CHARTS,
    CM_PER_INCH,
    DEFAULTS,
    estimateBody,
    feetAndInches,
    KG_PER_POUND,
    LIMITS,
    measuresFor,
    profileSuits,
    rowsOf,
    sizeByMeasure,
    type Advice,
    type Audience,
    type FitChoice,
    type FitProfile,
    type Measure,
    type ProductSizing,
    type Shape,
} from './sizing';
import { fitProfile, fitUnits, useStore, type FitUnits } from './store';
import type { Product } from './types';
import { Price, ProductPhoto, Sheet } from './ui';

export type AdvisorTab = 'find' | 'chart';

/** 1 to 3 are the questions, 4 is the answer. */
type Step = 1 | 2 | 3 | 4;

/**
 * "Find my size": three short questions, then the size of this product to take; and the plain size chart beside it. The
 * answers stay on the buyer's device, so every other product can show their size too.
 */
export function SizeAdvisor({
    product,
    sizing,
    open,
    tab,
    onTab,
    onClose,
    isAvailable,
    onChoose,
}: {
    product: Product;
    sizing: ProductSizing;
    open: boolean;
    tab: AdvisorTab;
    onTab: (tab: AdvisorTab) => void;
    onClose: () => void;
    /** Whether the size is in stock (in the color picked, when one is). */
    isAvailable: (size: string) => boolean;
    onChoose: (size: string) => void;
}) {
    const t = useT();
    const saved = useStore(fitProfile);
    const units = useStore(fitUnits);
    const [step, setStep] = useState<Step>(1);
    const [draft, setDraft] = useState<FitProfile>(() => DEFAULTS[sizing.audiences[0]]);
    // Until a slider moves, switching between women and men also switches the starting height and weight.
    const [touched, setTouched] = useState(false);
    /** The chart can be read for someone else without touching the answers. */
    const [chartAudience, setChartAudience] = useState<Audience | null>(null);
    const heading = useRef<HTMLHeadingElement>(null);
    const moved = useRef(false);

    // Each time it opens: straight to the answer when the buyer is known, else from the first question.
    useLayoutEffect(() => {
        if (!open) {
            return;
        }

        const known = profileSuits(saved, sizing);
        moved.current = false;
        setChartAudience(null);
        setDraft(known ? saved : DEFAULTS[sizing.audiences[0]]);
        setTouched(known);
        setStep(known ? 4 : 1);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    // A new step starts at its top, and screen readers hear its title.
    useEffect(() => {
        if (moved.current) {
            heading.current?.closest('[data-sheet-body]')?.scrollTo(0, 0);
            heading.current?.focus({ preventScroll: true });
        }
    }, [step]);

    const change = (patch: Partial<FitProfile>) => setDraft((current) => ({ ...current, ...patch }));
    const measure = (patch: Partial<FitProfile>) => {
        setTouched(true);
        change(patch);
    };
    const go = (next: Step) => {
        moved.current = true;
        setStep(next);

        if (next === 4) {
            fitProfile.set(draft);
        }
    };
    const chooseAudience = (audience: Audience) => change(touched ? { audience } : { audience, height: DEFAULTS[audience].height, weight: DEFAULTS[audience].weight });
    const forget = () => {
        fitProfile.set(null);
        setDraft(DEFAULTS[sizing.audiences[0]]);
        setTouched(false);
        go(1);
    };

    const advice = useMemo(() => advise(draft, sizing), [draft, sizing]);
    const sizeFor = (fit: FitChoice) => {
        const option = advise({ ...draft, fit }, sizing);

        return option?.size ?? option?.chartSize ?? null;
    };
    const primary = 'press focus-ring rounded-button flex h-14 min-w-0 flex-1 items-center justify-center gap-2.5 bg-accent px-5 text-[0.95rem] font-semibold text-accent-ink disabled:opacity-50';

    const footer =
        tab === 'chart' ? undefined : step < 4 ? (
            <div className="flex flex-col gap-4">
                {/* In sight on every question, however short the screen: each answer shows what it changes. */}
                <div className="flex items-center justify-between gap-4">
                    <div className="flex flex-col gap-0.5">
                        <span className="fit-label">{t('Live estimate')}</span>
                        <span className="text-sm text-muted">{step < 3 ? t('Refined in the next steps') : t(FITS.find((fit) => fit.value === draft.fit)!.title)}</span>
                    </div>
                    <output className="shrink-0 text-3xl font-medium" aria-live="polite" data-testid="live-size">
                        {advice?.size ?? advice?.chartSize ?? '—'}
                    </output>
                </div>
                <div className="flex gap-2.5">
                    {step > 1 && (
                        <button type="button" onClick={() => go((step - 1) as Step)} className="press focus-ring flex size-14 shrink-0 items-center justify-center rounded-button border border-line hover:border-ink/40" aria-label={t('Back')}>
                            <ArrowLeft className="size-5" />
                        </button>
                    )}
                    <button type="button" onClick={() => go((step + 1) as Step)} className={primary}>
                        {step === 3 ? t('See my size') : t('Continue')}
                        <ArrowRight className="size-4.5" aria-hidden="true" />
                    </button>
                </div>
            </div>
        ) : (
            <div className="flex gap-2.5">
                <button type="button" onClick={() => go(1)} className="press focus-ring rounded-button h-14 shrink-0 border border-line px-5 text-[0.95rem] font-semibold hover:border-ink/40">
                    {t('Change')}
                </button>
                {advice?.size && isAvailable(advice.size) ? (
                    <button type="button" onClick={() => onChoose(advice.size!)} className={primary}>
                        <span className="truncate">{t('Choose size :size', { size: advice.size })}</span>
                    </button>
                ) : (
                    <button type="button" onClick={onClose} className={primary}>
                        {t('Close')}
                    </button>
                )}
            </div>
        );

    return (
        <Sheet
            open={open}
            onClose={onClose}
            title={t('Size advisor')}
            footer={footer}
            toolbar={
                <Segmented
                    label={t('Size advisor')}
                    value={tab}
                    onChange={onTab}
                    options={[
                        { value: 'find', label: t('Find my size') },
                        { value: 'chart', label: t('Size chart') },
                    ]}
                />
            }
        >
            {tab === 'chart' ? (
                <Chart key="chart" sizing={sizing} audience={chartAudience ?? draft.audience} onAudience={setChartAudience} units={units} mine={step === 4 && (chartAudience ?? draft.audience) === draft.audience ? advice : null} />
            ) : (
                <div className="flex flex-col gap-6 px-5 py-5">
                    <div className="rounded-panel flex items-center gap-4 bg-tint p-3">
                        <span className="rounded-inner relative block h-16 w-13 shrink-0 overflow-hidden bg-surface">
                            <ProductPhoto product={product} sizes="80px" plain />
                        </span>
                        <span className="flex min-w-0 flex-col gap-0.5">
                            <span className="line-clamp-2 text-sm font-medium wrap-any">{product.name}</span>
                            <Price product={product} />
                        </span>
                    </div>

                    {step < 4 && <Progress step={step} />}

                    <div key={step} className="fit-step flex flex-col gap-6">
                        {step === 1 && (
                            <>
                                <Title heading={heading} title={t("Let's find your fit")} text={t('Two measurements are all it takes. Drag to adjust.')} />
                                {sizing.audiences.length > 1 && <AudienceChoice value={draft.audience} onChange={chooseAudience} />}
                                <Measurements draft={draft} units={units} onChange={measure} />
                                <Privacy />
                            </>
                        )}

                        {step === 2 && (
                            <>
                                <Title heading={heading} title={t('Your shape')} text={t('Clothes fit bodies, not numbers. Not sure? Leave it at average.')} />
                                <ShapeQuestions draft={draft} sizing={sizing} onChange={change} />
                            </>
                        )}

                        {step === 3 && (
                            <>
                                <Title heading={heading} title={t('How do you like it to fit?')} text={t('We will size around the way you wear it.')} />
                                <FitChoices draw={sizing.garment === 'top' ? shirtIcon : draft.audience === 'women' ? dressIcon : sizing.garment === 'bottom' ? trousersIcon : shirtIcon} sizeFor={sizeFor} value={draft.fit} onChange={(fit) => change({ fit })} />
                            </>
                        )}

                        {step === 4 && advice && <Result heading={heading} advice={advice} profile={draft} sizing={sizing} units={units} isAvailable={isAvailable} onForget={forget} />}
                    </div>
                </div>
            )}
        </Sheet>
    );
}

/* Pieces ------------------------------------------------------------------------------------------------------- */

function Title({ heading, title, text }: { heading: RefObject<HTMLHeadingElement | null>; title: string; text: string }) {
    return (
        <div className="flex flex-col gap-1.5">
            <h3 ref={heading} tabIndex={-1} className="text-xl font-medium outline-none">
                {title}
            </h3>
            <p className="text-sm text-pretty text-muted">{text}</p>
        </div>
    );
}

function Progress({ step }: { step: number }) {
    const t = useT();

    return (
        <div className="flex flex-col gap-2.5">
            <div className="flex gap-1.5" aria-hidden="true">
                {[1, 2, 3].map((item) => (
                    <span key={item} className="fit-progress h-0.5 flex-1 overflow-hidden bg-ink/12" data-done={item <= step} />
                ))}
            </div>
            <span className="text-xs text-muted tabular-nums" aria-label={t('Step :step of 3', { step })}>
                0{step} / 03
            </span>
        </div>
    );
}

/** One of a few, side by side, with the picked one raised. */
function Segmented<T extends string>({ label, value, options, onChange, small = false }: { label: string; value: T; options: { value: T; label: string }[]; onChange: (value: T) => void; small?: boolean }) {
    return (
        <div role="group" aria-label={label} className={`flex w-fit max-w-full shrink-0 rounded-button bg-tint ${small ? 'p-0.5' : 'p-1'}`}>
            {options.map((option) => (
                <button
                    key={option.value}
                    type="button"
                    aria-pressed={value === option.value}
                    onClick={() => onChange(option.value)}
                    className={`press focus-ring fit-label relative min-w-0 rounded-button ${small ? 'min-h-8 px-3 text-xs! after:absolute after:-inset-y-1.5 after:inset-x-0' : 'min-h-10 px-4'} ${
                        value === option.value ? (small ? 'bg-ink text-bg!' : 'bg-surface shadow-sm') : 'text-muted! hover:text-ink!'
                    }`}
                >
                    {option.label}
                </button>
            ))}
        </div>
    );
}

function AudienceChoice({ value, onChange }: { value: Audience; onChange: (audience: Audience) => void }) {
    const t = useT();

    return (
        <Segmented
            small
            label={t('Whose sizes')}
            value={value}
            onChange={onChange}
            options={[
                { value: 'women', label: t('Women') },
                { value: 'men', label: t('Men') },
            ]}
        />
    );
}

function Privacy() {
    const t = useT();

    return (
        <p className="flex items-start gap-2 text-xs text-muted">
            <Lock className="mt-px size-3.5 shrink-0" aria-hidden="true" />
            {t('Saved privately on this device, so every item shows your size')}
        </p>
    );
}

/* Step 1: height and weight ------------------------------------------------------------------------------------- */

function Measurements({ draft, units, onChange }: { draft: FitProfile; units: FitUnits; onChange: (patch: Partial<FitProfile>) => void }) {
    const t = useT();
    const imperialHeight = units.height === 'ft';
    const imperialWeight = units.weight === 'lb';
    const { feet, inches } = feetAndInches(draft.height);

    return (
        <div className="flex gap-5">
            <Figure profile={draft} />
            <div className="flex min-w-0 flex-1 flex-col justify-between gap-6 py-1">
                <Dial
                    label={t('Height')}
                    value={draft.height}
                    limits={LIMITS.height}
                    unitSize={imperialHeight ? CM_PER_INCH : 1}
                    onChange={(height) => onChange({ height })}
                    spoken={imperialHeight ? `${feet}′ ${inches}″` : `${Math.round(draft.height)} ${t('cm')}`}
                    units={
                        <Segmented
                            small
                            label={t('Height')}
                            value={units.height}
                            onChange={(height) => fitUnits.set((current) => ({ ...current, height }))}
                            options={[
                                { value: 'cm', label: t('cm') },
                                { value: 'ft', label: t('ft/in') },
                            ]}
                        />
                    }
                >
                    {imperialHeight ? (
                        <>
                            {feet}
                            <Unit>{t('ft')}</Unit> {inches}
                            <Unit>{t('in')}</Unit>
                        </>
                    ) : (
                        <>
                            {Math.round(draft.height)}
                            <Unit>{t('cm')}</Unit>
                        </>
                    )}
                </Dial>
                <Dial
                    label={t('Weight')}
                    value={draft.weight}
                    limits={LIMITS.weight}
                    unitSize={imperialWeight ? KG_PER_POUND : 1}
                    onChange={(weight) => onChange({ weight })}
                    spoken={imperialWeight ? `${Math.round(draft.weight / KG_PER_POUND)} ${t('lb')}` : `${Math.round(draft.weight)} ${t('kg')}`}
                    units={
                        <Segmented
                            small
                            label={t('Weight')}
                            value={units.weight}
                            onChange={(weight) => fitUnits.set((current) => ({ ...current, weight }))}
                            options={[
                                { value: 'kg', label: t('kg') },
                                { value: 'lb', label: t('lb') },
                            ]}
                        />
                    }
                >
                    {imperialWeight ? Math.round(draft.weight / KG_PER_POUND) : Math.round(draft.weight)}
                    <Unit>{imperialWeight ? t('lb') : t('kg')}</Unit>
                </Dial>
            </div>
        </div>
    );
}

function Unit({ children }: { children: ReactNode }) {
    return <span className="ml-1 text-sm font-normal text-muted">{children}</span>;
}

/** A number with a slider and one-step buttons. It is kept in metric; one step is one of the unit shown. */
function Dial({
    label,
    value,
    limits: [min, max],
    unitSize,
    onChange,
    spoken,
    units,
    children,
}: {
    label: string;
    value: number;
    limits: readonly [number, number];
    unitSize: number;
    onChange: (value: number) => void;
    spoken: string;
    units: ReactNode;
    children: ReactNode;
}) {
    const t = useT();
    const id = useId();
    const lowest = Math.ceil(min / unitSize);
    const highest = Math.floor(max / unitSize);
    const shown = Math.min(highest, Math.max(lowest, Math.round(value / unitSize)));
    const set = (next: number) => onChange(Math.min(highest, Math.max(lowest, next)) * unitSize);
    const button = 'press focus-ring relative flex size-8 shrink-0 items-center justify-center rounded-full border border-line hover:border-ink/40 disabled:opacity-35 after:absolute after:-inset-1.5';

    return (
        <div className="flex flex-col gap-2">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <label htmlFor={id} className="fit-label">
                    {label}
                </label>
                {units}
            </div>
            <p className="text-4xl font-medium tracking-tight tabular-nums" aria-hidden="true">
                {children}
            </p>
            <div className="flex items-center gap-2.5">
                <button type="button" onClick={() => set(shown - 1)} disabled={shown <= lowest} className={button} aria-label={`${label}: ${t('Fewer')}`}>
                    <Minus className="size-3.5" />
                </button>
                <input
                    id={id}
                    type="range"
                    min={lowest}
                    max={highest}
                    step={1}
                    value={shown}
                    onChange={(event) => set(event.target.valueAsNumber)}
                    aria-valuetext={spoken}
                    className="fit-range min-w-0 flex-1"
                    style={{ '--fill': (shown - lowest) / (highest - lowest) } as CSSProperties}
                />
                <button type="button" onClick={() => set(shown + 1)} disabled={shown >= highest} className={button} aria-label={`${label}: ${t('More')}`}>
                    <Plus className="size-3.5" />
                </button>
            </div>
        </div>
    );
}

/** The buyer's outline against a ruler, drawn in real centimetres: it grows and widens as the sliders move. */
function Figure({ profile }: { profile: FitProfile }) {
    const { height, audience } = profile;
    const body = estimateBody(profile);
    const top = 220 - height;
    const y = (share: number) => top + height * share;
    const men = audience === 'men';
    const middle = 48;
    // Half-widths from the front.
    const chest = body.bust * 0.155;
    const waist = body.waist * (men ? 0.168 : 0.15);
    const hips = body.hips * (men ? 0.147 : 0.17);
    const shoulder = Math.max((men ? 22 : 16.5) + (height - 165) * 0.06, chest + 2.5);
    const thigh = hips * 0.52;
    const x = (side: number, distance: number) => middle + side * distance;

    const side = (s: number) =>
        `M${x(s, 3.6)} ${y(0.13)} L${x(s, 3.8)} ${y(0.16)} C${x(s, 6)} ${y(0.175)} ${x(s, shoulder - 3)} ${y(0.175)} ${x(s, shoulder)} ${y(0.2)}` +
        // The arm: outside down to the hand, inside back up to the armpit.
        ` C${x(s, shoulder + 2)} ${y(0.3)} ${x(s, Math.max(shoulder + 1, waist + 6))} ${y(0.36)} ${x(s, Math.max(shoulder + 2, hips + 5))} ${y(0.49)}` +
        ` L${x(s, Math.max(shoulder - 1, hips + 2.4))} ${y(0.49)} C${x(s, Math.max(shoulder - 2, waist + 3))} ${y(0.38)} ${x(s, chest + 1)} ${y(0.31)} ${x(s, chest)} ${y(0.255)}` +
        // The trunk and the leg.
        ` C${x(s, chest)} ${y(0.31)} ${x(s, waist)} ${y(0.33)} ${x(s, waist)} ${y(0.385)} C${x(s, waist)} ${y(0.43)} ${x(s, hips)} ${y(0.45)} ${x(s, hips)} ${y(0.51)}` +
        ` C${x(s, hips)} ${y(0.6)} ${x(s, 1.5 + thigh * 1.05)} ${y(0.68)} ${x(s, 2 + thigh * 0.85)} ${y(0.74)} C${x(s, 2 + thigh * 0.95)} ${y(0.82)} ${x(s, 6.5)} ${y(0.9)} ${x(s, 6.5)} ${y(0.955)}` +
        ` L${x(s, 8.5)} ${y(0.995)} L${x(s, 2)} ${y(0.995)} L${x(s, 2.6)} ${y(0.95)} C${x(s, 2)} ${y(0.8)} ${x(s, 1.4)} ${y(0.65)} ${x(s, 0)} ${y(0.535)}`;

    return (
        <div className="rounded-panel flex w-24 shrink-0 items-center bg-tint px-1.5 py-2 min-[400px]:w-29" aria-hidden="true">
            <svg viewBox="1 6 84 216" className="h-auto w-full" fill="none" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round">
                <g className="text-ink/35">
                    <path d="M3 10V220" />
                    {Array.from({ length: 22 }, (_, index) => (
                        <path key={index} d={`M3 ${220 - index * 10}H${index % 5 === 0 ? 10 : 6.5}`} />
                    ))}
                </g>
                <path d={`M8 ${top}H82`} strokeDasharray="0.5 3.4" />
                <circle cx="8" cy={top} r="1.8" fill="currentColor" stroke="none" />
                <ellipse cx={middle} cy={y(0.066)} rx={height * 0.043} ry={height * 0.066} />
                <path d={side(-1)} />
                <path d={side(1)} />
            </svg>
        </div>
    );
}

/* Step 2: shape ------------------------------------------------------------------------------------------------- */

const CARD =
    'press rounded-panel cursor-pointer border border-line bg-surface hover:border-ink/40 has-checked:border-ink has-checked:shadow-[inset_0_0_0_1px_var(--ink)] has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-accent';

const SHAPES: Shape[] = [-1, 0, 1];

/** Men and women are asked about different things, and only about what decides this garment's size. */
function ShapeQuestions({ draft, sizing, onChange }: { draft: FitProfile; sizing: ProductSizing; onChange: (patch: Partial<FitProfile>) => void }) {
    const t = useT();
    const men = draft.audience === 'men';
    // Women's bust is asked for trousers and skirts too, as the profile serves every other item; men's chest and hips only where they matter.
    const body = estimateBody(draft);
    const centimetres = (measure: Measure) => `≈ ${Math.round(body[measure])} ${t('cm')}`;
    const asked = men ? measuresFor('men', sizing.garment) : (['bust', 'waist', 'hips'] as const);

    return (
        <>
            {asked.includes('bust') && (
                <ShapeRow
                    label={men ? t('Chest and shoulders') : t('Bust')}
                    names={men ? ['Narrower', 'Average', 'Broader'] : ['Slimmer', 'Average', 'Broader']}
                    icon={men ? shouldersIcon : bustIcon}
                    estimate={centimetres('bust')}
                    value={draft.bust}
                    onChange={(bust) => onChange({ bust })}
                />
            )}
            <ShapeRow label={t('Stomach')} names={['Flatter', 'Average', 'Rounder']} icon={stomachIcon} estimate={`${t('Waist')} ${centimetres('waist')}`} value={draft.stomach} onChange={(stomach) => onChange({ stomach })} />
            {asked.includes('hips') && (
                <ShapeRow
                    label={men ? t('Hips and thighs') : t('Hips')}
                    names={men ? ['Slimmer', 'Average', 'Muscular'] : ['Narrower', 'Average', 'Fuller']}
                    icon={men ? thighsIcon : hipsIcon}
                    estimate={centimetres('hips')}
                    value={draft.hips}
                    onChange={(hips) => onChange({ hips })}
                />
            )}
        </>
    );
}

function ShapeRow({ label, names, icon, estimate, value, onChange }: { label: string; /** What the answer makes of the measurement. */ estimate: string; names: [string, string, string]; icon: (shape: Shape) => ReactNode; value: Shape; onChange: (shape: Shape) => void }) {
    const t = useT();
    const name = useId();

    return (
        <fieldset>
            <legend className="mb-2.5 flex w-full items-baseline justify-between gap-3">
                <span className="fit-label">{label}</span>
                <span className="text-xs text-muted tabular-nums">{estimate}</span>
            </legend>
            <div className="grid grid-cols-3 gap-2">
                {SHAPES.map((shape, index) => (
                    <label key={shape} className={`${CARD} relative flex min-w-0 flex-col items-center justify-end gap-2.5 px-1.5 pt-4 pb-3 text-center`}>
                        <input type="radio" name={name} checked={value === shape} onChange={() => onChange(shape)} className="sr-only" />
                        <svg viewBox="0 0 40 36" className="h-9 w-10" fill="none" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                            {icon(shape)}
                        </svg>
                        <span className="fit-label max-w-full text-xs! wrap-any">{t(names[index])}</span>
                    </label>
                ))}
            </div>
        </fieldset>
    );
}

function bustIcon(shape: Shape): ReactNode {
    const top = 9 + shape * 3;
    const bottom = 6 + shape * 1.5;

    return <path d={`M${20 - top} 4 Q20 6 ${20 + top} 4 L${20 + bottom} 32 H${20 - bottom} Z`} className="fill-tint" />;
}

/** A man's trunk from the front: the shoulders and chest widen, the waist stays. */
function shouldersIcon(shape: Shape): ReactNode {
    const shoulder = 12.5 + shape * 3;
    const chest = 9.5 + shape * 2.2;
    const half = (side: number) => `M${20 + side * 3} 3 V6 C${20 + side * 5} 8.5 ${20 + side * shoulder} 8 ${20 + side * shoulder} 13 V20 M${20 + side * chest} 15 C${20 + side * chest} 22 ${20 + side * 7.5} 25 ${20 + side * 7.5} 33`;

    return (
        <>
            <path d={half(-1)} />
            <path d={half(1)} />
            <path d={`M${20 - chest + 2.5} 18 Q${20 - chest / 2} 21 20 18 Q${20 + chest / 2} 21 ${20 + chest - 2.5} 18`} />
        </>
    );
}

function thighsIcon(shape: Shape): ReactNode {
    const thigh = 10.5 + shape * 2.5;

    return (
        <>
            {[-1, 1].map((side) => (
                <path key={side} d={`M${20 + side * 8} 3 C${20 + side * thigh} 8 ${20 + side * (thigh + 0.5)} 15 ${20 + side * thigh} 20 C${20 + side * (thigh - 1)} 26 ${20 + side * 7.5} 28 ${20 + side * 7.5} 33 M20 13 C${20 + side * 1.2} 20 ${20 + side * 2.5} 26 ${20 + side * 2.5} 33`} />
            ))}
        </>
    );
}

function stomachIcon(shape: Shape): ReactNode {
    return (
        <>
            <path d="M15 4V32" />
            <path d={`M22 4 Q${[23, 29, 38][shape + 1]} 19 22 32`} />
        </>
    );
}

function hipsIcon(shape: Shape): ReactNode {
    const hip = [7, 10, 13.5][shape + 1];

    return (
        <>
            {[-1, 1].map((side) => (
                <path key={side} d={`M${20 + side * 7.5} 4 C${20 + side * 7} 9 ${20 + side * 4} 10 ${20 + side * 4.5} 14 C${20 + side * 5} 19 ${20 + side * hip} 20 ${20 + side * hip} 26 C${20 + side * hip} 29 ${20 + side * (hip - 1)} 31 ${20 + side * (hip - 1.5)} 33`} />
            ))}
        </>
    );
}

/* Step 3: how it should sit -------------------------------------------------------------------------------------- */

const FITS: { value: FitChoice; title: string; text: string; width: number }[] = [
    { value: 'close', title: 'fit_close', text: 'Follows the body. Sharp and tailored.', width: 0 },
    { value: 'designed', title: 'As designed', text: 'The silhouette the designer intended.', width: 3 },
    { value: 'relaxed', title: 'Relaxed', text: 'Room to move and layer underneath.', width: 7 },
];

/** The garment around the body (dotted), roomier with `width`. */
function dressIcon(width: number): ReactNode {
    return (
        <>
            <path d={`M${16 - width / 2} 5 Q24 8 ${32 + width / 2} 5 L${34 + width * 1.7} 39 Q24 42 ${14 - width * 1.7} 39 Z`} className="fill-tint" />
            <path d="M18 9 L17 20 L16.5 36 M30 9 L31 20 L31.5 36" strokeDasharray="1.6 2.2" />
        </>
    );
}

function shirtIcon(width: number): ReactNode {
    const side = 8.5 + width * 0.7;
    const sleeve = side + 6.5 + width * 0.25;

    return (
        <>
            <path
                d={`M19.5 5 Q24 9.5 28.5 5 L${24 + side} 8 L${24 + sleeve} 18 L${24 + side + 1} 21 L${24 + side} 17.5 V39 H${24 - side} V17.5 L${24 - side - 1} 21 L${24 - sleeve} 18 L${24 - side} 8 Z`}
                className="fill-tint"
            />
            <path d="M17.5 13 L18.5 36 M30.5 13 L29.5 36" strokeDasharray="1.6 2.2" />
        </>
    );
}

function trousersIcon(width: number): ReactNode {
    const hem = 8 + width;

    return (
        <>
            <path d={`M16 4 H32 L${24 + hem + 0.5} 40 H${26.5 - width * 0.1} L24 16 L${21.5 + width * 0.1} 40 H${24 - hem - 0.5} Z`} className="fill-tint" />
            <path d="M18.5 8 L18 36 M29.5 8 L30 36" strokeDasharray="1.6 2.2" />
        </>
    );
}

function FitChoices({ draw, sizeFor, value, onChange }: { draw: (width: number) => ReactNode; /** The size each choice leads to. */ sizeFor: (fit: FitChoice) => string | null; value: FitChoice; onChange: (fit: FitChoice) => void }) {
    const t = useT();
    const name = useId();

    return (
        <fieldset className="flex flex-col gap-2.5">
            <legend className="sr-only">{t('How do you like it to fit?')}</legend>
            {FITS.map((fit) => (
                <label key={fit.value} className={`${CARD} group relative flex items-center gap-4 px-4 py-4`}>
                    <input type="radio" name={name} checked={value === fit.value} onChange={() => onChange(fit.value)} className="peer sr-only" />
                    <svg viewBox="0 0 48 44" className="h-11 w-12 shrink-0" fill="none" stroke="currentColor" strokeWidth="1.3" strokeLinejoin="round" aria-hidden="true">
                        {draw(fit.width)}
                    </svg>
                    <span className="flex min-w-0 flex-1 flex-col gap-1">
                        <span className="fit-label">{t(fit.title)}</span>
                        <span className="text-sm text-pretty text-muted">{t(fit.text)}</span>
                    </span>
                    <span className="shrink-0 text-lg font-medium text-muted group-has-checked:text-ink" data-fit-size={fit.value}>
                        {sizeFor(fit.value)}
                    </span>
                    <span className="size-5 shrink-0 rounded-full border border-ink/25 transition-[border-width,border-color] duration-150 peer-checked:border-[6px] peer-checked:border-ink" aria-hidden="true" />
                </label>
            ))}
        </fieldset>
    );
}

/* The answer ----------------------------------------------------------------------------------------------------- */

function Result({
    heading,
    advice,
    profile,
    sizing,
    units,
    isAvailable,
    onForget,
}: {
    heading: RefObject<HTMLHeadingElement | null>;
    advice: Advice;
    profile: FitProfile;
    sizing: ProductSizing;
    units: FitUnits;
    isAvailable: (size: string) => boolean;
    onForget: () => void;
}) {
    const t = useT();
    const { size, chartSize, closest, near } = advice;
    const inches = units.height === 'ft';
    const soldOut = size !== null && !isAvailable(size);
    const names: Record<Measure, string> = { bust: profile.audience === 'men' ? t('Chest') : t('Bust'), waist: t('Waist'), hips: t('Hips') };
    const measures = measuresFor(profile.audience, sizing.garment);

    return (
        <>
            <div className="flex flex-col gap-2">
                <h3 ref={heading} tabIndex={-1} className="outline-none">
                    <span className="fit-label block text-muted!">{t('Your size')}</span>
                    <span className="mt-1 block text-7xl leading-none font-medium tracking-tight" data-testid="result-size">
                        {size ?? chartSize ?? '—'}
                    </span>
                </h3>
                <p className="text-sm text-pretty text-muted" role="status">
                    {size === null
                        ? chartSize === null
                            ? t('Your measurements are outside our size chart. Write to us and we will help.')
                            : t(advice.closestIs === 'smaller' ? 'This item does not come in your size. The closest is :size, and it will sit tighter than you want.' : 'This item does not come in your size. The closest is :size, and it will sit looser than you want.', { size: closest })
                        : soldOut
                          ? t('This size is sold out right now.')
                          : near
                            ? t(near.direction === 'up' ? 'You are close to :size: take it if you want more room.' : 'You are close to :size: take it if you want it closer to the body.', { size: near.size })
                            : t('It should sit the way you like it.')}
                </p>
            </div>

            <dl className="flex flex-col divide-y divide-line border-y border-line text-sm">
                {measures.map((measure) => (
                    <div key={measure} className="flex items-center justify-between gap-4 py-3">
                        <dt className="text-muted">{names[measure]}</dt>
                        <dd className="font-medium tabular-nums">
                            ≈ {length(advice.body[measure], inches)} {inches ? t('in') : t('cm')}
                            <span className="ml-3 inline-block min-w-8 text-right text-muted">{sizeByMeasure(advice.body[measure], profile.audience, measure)}</span>
                        </dd>
                    </div>
                ))}
                <div className="flex items-center justify-between gap-4 py-3">
                    <dt className="text-muted">{t('fit_label')}</dt>
                    <dd className="font-medium">{t(FITS.find((fit) => fit.value === profile.fit)!.title)}</dd>
                </div>
            </dl>

            <p className="text-xs text-pretty text-muted">{t('An estimate from your answers and standard European sizes. This item may run a little larger or smaller.')}</p>
            <div className="flex flex-col items-start gap-1">
                <Privacy />
                <button type="button" onClick={onForget} className="press focus-ring rounded-button -ml-2 min-h-11 px-2 text-xs font-medium underline underline-offset-4">
                    {t('Delete my measurements')}
                </button>
            </div>
        </>
    );
}

/* The chart ------------------------------------------------------------------------------------------------------ */

const length = (cm: number, inches: boolean) => String(Math.round(inches ? cm / CM_PER_INCH : cm));

function Chart({ sizing, audience, onAudience, units, mine }: { sizing: ProductSizing; audience: Audience; onAudience: (audience: Audience) => void; units: FitUnits; mine: Advice | null }) {
    const t = useT();
    const marked = mine ? (mine.size ? rowsOf(mine.size, sizing, audience) : CHARTS[audience].flatMap((row, index) => (row.size === mine.chartSize ? [index] : []))) : [];
    const upper: Measure[] = ['bust', 'waist', 'hips'];

    return (
        <div className="fit-step flex flex-col gap-8 px-5 py-5">
            <div className="flex flex-wrap items-center justify-between gap-3">
                {sizing.audiences.length > 1 ? <AudienceChoice value={audience} onChange={onAudience} /> : <span className="text-sm font-medium">{audience === 'men' ? t('Men') : t('Women')}</span>}
                <Segmented
                    small
                    label={t('Units')}
                    value={units.height}
                    onChange={(height) => fitUnits.set((current) => ({ ...current, height }))}
                    options={[
                        { value: 'cm', label: t('cm') },
                        { value: 'ft', label: t('in') },
                    ]}
                />
            </div>
            {sizing.garment !== 'bottom' && <Table title={t('Upper garment measurements')} audience={audience} measures={upper} inches={units.height === 'ft'} marked={marked} />}
            <Table title={t('Lower garment measurements')} audience={audience} measures={['waist', 'hips']} inches={units.height === 'ft'} marked={marked} />
            {sizing.garment === 'bottom' && <Table title={t('Upper garment measurements')} audience={audience} measures={upper} inches={units.height === 'ft'} marked={marked} />}
            <p className="text-xs text-pretty text-muted">{t('Body measurements by standard European sizes. This item may run a little larger or smaller.')}</p>
        </div>
    );
}

function Table({ title, audience, measures, inches, marked }: { title: string; audience: Audience; measures: Measure[]; inches: boolean; marked: number[] }) {
    const t = useT();
    const names: Record<Measure, string> = { bust: audience === 'men' ? t('Chest') : t('Bust'), waist: t('Waist'), hips: t('Hips') };

    return (
        <table className="w-full table-fixed text-center text-sm tabular-nums">
            <caption className="fit-label pb-3 text-left">{title}</caption>
            <thead>
                <tr className="border-b border-line">
                    <th scope="col" className="fit-label w-[31%] py-3 text-xs! text-muted!">
                        {t('Size')}
                    </th>
                    {measures.map((measure) => (
                        <th key={measure} scope="col" className="fit-label py-3 text-xs! text-muted!">
                            {names[measure]} ({inches ? t('in') : t('cm')})
                        </th>
                    ))}
                </tr>
            </thead>
            <tbody>
                {CHARTS[audience].map((row, index) => (
                    <tr key={row.size} data-mine={marked.includes(index) || undefined} className="border-b border-line data-mine:bg-tint data-mine:font-semibold">
                        <th scope="row" className="py-3 font-medium">
                            {row.size} <span className="font-normal whitespace-nowrap text-muted">(EU {row.eu.join('/')})</span>
                            {marked.includes(index) && <span className="sr-only"> {t('Your size')}</span>}
                        </th>
                        {measures.map((measure) => (
                            <td key={measure} className="py-3 whitespace-nowrap">
                                {length(row[measure][0], inches)} – {length(row[measure][1], inches)}
                            </td>
                        ))}
                    </tr>
                ))}
            </tbody>
        </table>
    );
}
