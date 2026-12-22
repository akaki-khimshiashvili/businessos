import { usePage } from '@inertiajs/react';
import { Check, Pipette, RotateCcw, Sparkles } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { Thumbnail } from '@/Components/clinic/DesignPicker';
import type { ClinicLook, ClinicSections, ClinicWords, StudioDesign, StudioProps } from '@/Components/clinic/studio/types';
import { TextArea } from '@/Components/ui/TextArea';
import { TextField } from '@/Components/ui/TextField';
import { Toggle } from '@/Components/ui/Toggle';
import { Choices, StyleRow, Swatch } from '@/Components/website/StudioControls';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

/** "Back to the design's value" for one control, shown only while the value differs. */
export function ResetLink({ show, onClick, label }: { show: boolean; onClick: () => void; label?: string }) {
    const t = useT();

    if (!show) {
        return null;
    }

    return (
        <button type="button" onClick={onClick} className="pressable -ml-2 flex h-10 items-center gap-1.5 self-start rounded-lg px-2 text-footnote font-semibold text-fg-2 hover:text-fg">
            <RotateCcw className="size-4" />
            {label ?? t('Use the design’s default')}
        </button>
    );
}

/** Step 1: the four designs as live miniatures. */
export function DesignControls({ designs, value, onChange }: { designs: StudioDesign[]; value: string; onChange: (value: string) => void }) {
    const t = useT();
    const selected = designs.find((design) => design.value === value) ?? designs[0];

    return (
        <div className="flex flex-col gap-4">
            <div role="radiogroup" aria-label={t('Design')} className="grid grid-cols-2 gap-3">
                {designs.map((design) => {
                    const active = design.value === selected.value;

                    return (
                        <button
                            key={design.value}
                            type="button"
                            role="radio"
                            aria-checked={active}
                            onClick={() => onChange(design.value)}
                            className={cn(
                                'pressable flex min-w-0 flex-col gap-2 rounded-[18px] bg-surface p-2 text-left shadow-[inset_0_0_0_1px_var(--line)] transition-shadow duration-200 ease-[cubic-bezier(0.23,1,0.32,1)]',
                                'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent',
                                active && 'shadow-[inset_0_0_0_2px_var(--accent)]',
                            )}
                        >
                            <span className="relative block">
                                <Thumbnail design={design} />
                                {active && (
                                    <span className="absolute top-1.5 right-1.5 flex size-6 items-center justify-center rounded-full bg-accent text-white shadow-card">
                                        <Check className="size-3.5" strokeWidth={3} />
                                    </span>
                                )}
                            </span>
                            <span className="px-1 pb-1 text-callout font-semibold text-fg">{t(design.label)}</span>
                        </button>
                    );
                })}
            </div>
            <div className="rounded-xl bg-surface-2 px-4 py-3">
                <p className="text-callout font-semibold">{t(selected.label)}</p>
                <p className="mt-0.5 text-footnote text-pretty text-fg-2">{t(selected.description)}</p>
            </div>
            <p className="text-footnote text-pretty text-fg-3">{t('Your colors, fonts and words stay when you switch designs.')}</p>
        </div>
    );
}

const HEX = /^#[0-9a-f]{6}$/i;

type ColorRoleKey = 'accent' | 'background' | 'text';

/** One color role: the design's own, a preset, any color or a code, and a way back to the design's. */
function ColorRole({ label, hint, value, designColor, accents, onChange }: { label: string; hint: string; value: string | null; designColor: string; accents: string[]; onChange: (color: string | null) => void }) {
    const t = useT();
    const current = value ?? designColor;
    const [hex, setHex] = useState(current);
    const same = (first: string | null, second: string) => first?.toLowerCase() === second.toLowerCase();
    const custom = !!value && !same(value, designColor) && !accents.some((color) => same(value, color));

    useEffect(() => setHex(current), [current]);

    return (
        <StyleRow label={label} hint={hint}>
            <div className="flex flex-wrap items-center gap-2">
                <Swatch color={designColor} selected={!value || same(value, designColor)} disabled={false} label={t('The design’s color')} onClick={() => onChange(null)}>
                    <Sparkles className="size-3.5" />
                </Swatch>
                {accents
                    .filter((color) => !same(color, designColor))
                    .map((color) => (
                        <Swatch key={color} color={color} selected={same(value, color)} disabled={false} label={color} onClick={() => onChange(color)} />
                    ))}
                <label
                    className={cn('pressable relative flex size-9 cursor-pointer items-center justify-center rounded-full bg-surface-3 text-fg shadow-[inset_0_0_0_1px_var(--line)]', custom && 'shadow-[0_0_0_2px_var(--surface),0_0_0_4px_var(--accent)]')}
                    style={custom ? { background: value! } : undefined}
                    title={t('Custom')}
                >
                    <Pipette className={cn('size-4', custom && 'text-white drop-shadow')} />
                    <span className="sr-only">{t('Custom')}</span>
                    <input type="color" value={HEX.test(current) ? current : designColor} onChange={(event) => onChange(event.target.value.toLowerCase())} className="absolute inset-0 cursor-pointer opacity-0" />
                </label>
            </div>
            <TextField
                label={t('Color code')}
                value={hex}
                onChange={(event) => {
                    const next = event.target.value.trim();
                    setHex(next);

                    if (HEX.test(next)) {
                        onChange(next.toLowerCase());
                    }
                }}
                prefix={<span className="size-5 rounded-full shadow-[inset_0_0_0_1px_rgb(0_0_0/0.15)]" style={{ background: HEX.test(hex) ? hex : current }} />}
                maxLength={7}
                autoCapitalize="none"
                autoCorrect="off"
                spellCheck={false}
                placeholder="#2463eb"
                hint={hex && !HEX.test(hex) ? t('Six letters or digits after #, like #2463eb.') : undefined}
            />
            <ResetLink show={!!value} onClick={() => onChange(null)} label={t('Reset')} />
        </StyleRow>
    );
}

/** Step 2: three colors only (a background, a text color and one accent), each with presets, any color or the design's own. The quieter buttons and the closing band are worked out from them. */
export function ColorStep({ look, defaults, accents, onChange }: { look: ClinicLook; defaults: ClinicLook; accents: string[]; onChange: (patch: Partial<ClinicLook>) => void }) {
    const t = useT();
    const roles: { key: ColorRoleKey; label: string; hint: string }[] = [
        { key: 'background', label: 'Background', hint: 'The page behind everything. Dark mode gets a darker shade of it.' },
        { key: 'text', label: 'Text', hint: 'Titles and descriptions. The quieter buttons use it too.' },
        { key: 'accent', label: 'Accent', hint: 'The main button, links, the closing block and highlights.' },
    ];

    return (
        <div className="flex flex-col gap-5">
            <p className="text-footnote text-pretty text-fg-2">{t('Three colors keep a website calm: a background, a text color and one accent. Everything else is worked out from them.')}</p>
            {roles.map((role) => (
                // The older second-button and closing-band colors are dropped once the owner picks colors this way.
                <ColorRole key={role.key} label={t(role.label)} hint={t(role.hint)} value={look[role.key]} designColor={defaults[role.key] ?? '#2463eb'} accents={accents} onChange={(color) => onChange({ [role.key]: color, secondary: null, band: null })} />
            ))}
            <p className="rounded-xl bg-surface-2 px-4 py-3 text-footnote text-pretty text-fg-2">{t('The page adjusts text colors by itself, so text on your color always stays readable.')}</p>
        </div>
    );
}

/** One font as a card: its name and a live sample in its own stack. */
function FontCard({ selected, label, sample, stack, onSelect, tag }: { selected: boolean; label: string; sample: string; stack?: string; onSelect: () => void; tag?: string }) {
    return (
        <button
            type="button"
            aria-pressed={selected}
            onClick={onSelect}
            className={cn(
                'pressable flex min-h-14 w-full items-center justify-between gap-3 rounded-xl bg-surface-2 px-4 py-2.5 text-left transition-shadow duration-150 ease-[cubic-bezier(0.23,1,0.32,1)]',
                selected && 'bg-surface shadow-[inset_0_0_0_2px_var(--accent)]',
            )}
        >
            <span className="min-w-0">
                <span className="block text-footnote text-fg-3">
                    {label}
                    {tag && <span className="ml-1.5 text-fg-3">· {tag}</span>}
                </span>
                <span className="block truncate text-headline text-fg" style={stack ? { fontFamily: stack } : undefined}>
                    {sample}
                </span>
            </span>
            {selected && <Check className="size-4 shrink-0 text-accent" strokeWidth={3} />}
        </button>
    );
}

function FontChooser({ label, hint, value, defaultId, fonts, onChange }: { label: string; hint?: string; value: string | null; defaultId: string | null; fonts: StudioProps['options']['fonts']; onChange: (id: string | null) => void }) {
    const t = useT();
    const designFont = fonts.find((font) => font.id === defaultId);

    return (
        <StyleRow label={label} hint={hint}>
            <div className="flex flex-col gap-2">
                <FontCard selected={value === null} label={t('The design’s font')} tag={designFont?.label} sample={designFont?.sample ?? ''} stack={designFont?.stack} onSelect={() => onChange(null)} />
                {fonts
                    .filter((font) => font.id !== designFont?.id)
                    .map((font) => (
                        <FontCard key={font.id} selected={value === font.id} label={font.label} sample={font.sample} stack={font.stack} onSelect={() => onChange(font.id)} />
                    ))}
            </div>
            <ResetLink show={value !== null} onClick={() => onChange(null)} />
        </StyleRow>
    );
}

const RADIUS: Record<string, string> = { sharp: '1px', soft: '5px', round: '999px' };

/** Step 3: fonts, text size, corners and the default theme. */
export function TypeShapeStep({ look, defaults, options, onChange }: { look: ClinicLook; defaults: ClinicLook; options: StudioProps['options']; onChange: (patch: Partial<ClinicLook>) => void }) {
    const t = useT();
    const label = (list: { id: string; label: string }[], id: string | null) => list.find((item) => item.id === id)?.label;

    // The cards show each font as itself: one stylesheet covers every web font on offer (the same one the preview page uses).
    useEffect(() => {
        if (!options.fontsHref || document.getElementById('studio-fonts')) {
            return;
        }

        const link = document.createElement('link');
        link.id = 'studio-fonts';
        link.rel = 'stylesheet';
        link.href = options.fontsHref;
        document.head.appendChild(link);
    }, [options.fontsHref]);

    return (
        <div className="flex flex-col gap-5">
            <p className="rounded-xl bg-surface-2 px-4 py-3 text-footnote text-pretty text-fg-2">{t('The page uses only two fonts: one for titles and one for text.')}</p>
            <FontChooser label={t('Titles')} hint={t('Doctor names, section titles and the headline.')} value={look.headingFont} defaultId={defaults.headingFont} fonts={options.fonts} onChange={(headingFont) => onChange({ headingFont })} />
            <FontChooser label={t('Text font')} hint={t('Descriptions and everything else on the page.')} value={look.bodyFont} defaultId={defaults.bodyFont} fonts={options.fonts} onChange={(bodyFont) => onChange({ bodyFont })} />

            <StyleRow label={t('Text size')}>
                <Choices
                    value={look.textSize ?? 'default'}
                    disabled={false}
                    onChange={(value) => onChange({ textSize: value === 'default' ? null : value })}
                    options={[
                        { value: 'default', label: `${t('Design’s size')} · ${label(options.textSizes, defaults.textSize) ?? ''}` },
                        ...options.textSizes.filter((size) => size.id !== defaults.textSize).map((size) => ({ value: size.id, label: t(size.label) })),
                    ]}
                />
            </StyleRow>

            <StyleRow label={t('Corners')}>
                <Choices
                    value={look.corners ?? 'default'}
                    disabled={false}
                    onChange={(value) => onChange({ corners: value === 'default' ? null : value })}
                    options={[
                        { value: 'default', label: `${t('Design’s corners')} · ${label(options.corners, defaults.corners) ?? ''}` },
                        ...options.corners
                            .filter((corner) => corner.id !== defaults.corners)
                            .map((corner) => ({
                                value: corner.id,
                                label: (
                                    <span className="flex items-center gap-2">
                                        <span className="block size-4 border-[1.5px] border-current opacity-80" style={{ borderRadius: RADIUS[corner.id] ?? '4px' }} aria-hidden="true" />
                                        {t(corner.label)}
                                    </span>
                                ),
                            })),
                    ]}
                />
            </StyleRow>

            <StyleRow label={t('Light or dark')} hint={t('How the page opens. Visitors can still switch it.')}>
                <Choices
                    value={look.theme ?? 'default'}
                    disabled={false}
                    onChange={(value) => onChange({ theme: value === 'default' ? null : value })}
                    options={[
                        { value: 'default', label: `${t('Design’s choice')} · ${label(options.themes, defaults.theme) ?? ''}` },
                        ...options.themes.filter((theme) => theme.id !== defaults.theme).map((theme) => ({ value: theme.id, label: t(theme.label) })),
                    ]}
                />
            </StyleRow>
        </div>
    );
}

type WordKey = keyof ClinicWords;

/** Step 4: the headline, tagline, about text and button label, each with a counter and a way back to the default. */
export function WordsStep({ words, limits, onChange, clinicName, defaultTagline = null, errors }: { words: ClinicWords; limits: StudioProps['limits']; onChange: (key: WordKey, value: string) => void; clinicName: string; defaultTagline?: string | null; errors?: Partial<Record<WordKey, string>> }) {
    const t = useT();

    const counter = (key: WordKey) => `${(words[key]).length} / ${limits[key]}`;

    const reset = (key: WordKey) => <ResetLink show={!!words[key]} onClick={() => onChange(key, '')} label={t('Use the default words')} />;

    return (
        <div className="flex flex-col gap-5">
            <div className="flex flex-col gap-1">
                <TextField label={t('Headline')} value={words.headline} onChange={(event) => onChange('headline', event.target.value)} maxLength={limits.headline} placeholder={clinicName} hint={counter('headline')} error={errors?.headline} />
                {reset('headline')}
            </div>
            <div className="flex flex-col gap-1">
                <TextField label={t('Short line under the headline')} value={words.tagline} onChange={(event) => onChange('tagline', event.target.value)} maxLength={limits.tagline} placeholder={defaultTagline ?? t('Leave empty for the default line')} hint={counter('tagline')} error={errors?.tagline} />
                {reset('tagline')}
            </div>
            <div className="flex flex-col gap-1">
                <TextArea label={t('About the clinic')} value={words.about} onChange={(event) => onChange('about', event.target.value)} rows={5} maxLength={limits.about} placeholder={t('Leave empty for the default text')} hint={counter('about')} error={errors?.about} />
                {reset('about')}
            </div>
            <div className="flex flex-col gap-1">
                <TextField label={t('Button label')} value={words.ctaLabel} onChange={(event) => onChange('ctaLabel', event.target.value)} maxLength={limits.ctaLabel} placeholder={t('Book an appointment')} hint={counter('ctaLabel')} error={errors?.ctaLabel} />
                {reset('ctaLabel')}
            </div>
        </div>
    );
}

/** Step 5: which parts of the page are shown. */
export function SectionsStep({ sections, onChange }: { sections: ClinicSections; onChange: (key: keyof ClinicSections, value: boolean) => void }) {
    const t = useT();
    const everyday = usePage().props.shop?.businessType === 'appointments';
    const rows: { key: keyof ClinicSections; label: string; description: string }[] = [
        { key: 'search', label: 'Search bar', description: everyday ? 'Visitors search services and the team, in English or Georgian letters.' : 'Visitors search services and doctors, in English or Georgian letters.' },
        { key: 'services', label: 'Services', description: 'The list of services with prices.' },
        { key: 'doctors', label: everyday ? 'Our team' : 'Doctors', description: everyday ? 'Photos, roles and a Book button for each.' : 'Photos, specialties and a Book button for each.' },
        { key: 'hours', label: 'Opening hours', description: 'When the clinic is open.' },
    ];

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-col divide-y divide-separator rounded-xl bg-surface-2 px-4">
                {rows.map((row) => (
                    <Toggle key={row.key} checked={sections[row.key]} onChange={(checked) => onChange(row.key, checked)} label={t(row.label)} description={t(row.description)} className="py-2" />
                ))}
            </div>
            <p className="text-footnote text-pretty text-fg-3">{t('Booking stays available whichever parts you hide: the Book button is always there.')}</p>
        </div>
    );
}

export function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex items-baseline justify-between gap-4 px-4 py-3">
            <dt className="shrink-0 text-footnote text-fg-3">{label}</dt>
            <dd className="min-w-0 text-right text-callout font-semibold">{children}</dd>
        </div>
    );
}
