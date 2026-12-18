import { Check, Eye } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/Components/ui/Button';
import { SegmentedControl } from '@/Components/ui/SegmentedControl';
import { Sheet } from '@/Components/ui/Sheet';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

export interface ClinicDesign {
    value: string;
    label: string;
    description: string;
    previewUrl: string;
}

const PAGE_WIDTH = 1280;
const PAGE_HEIGHT = 800;

/** A live miniature of the design: the real page in an iframe at desktop size, scaled to the card's width. */
export function Thumbnail({ design }: { design: ClinicDesign }) {
    const t = useT();
    const box = useRef<HTMLDivElement>(null);
    const [scale, setScale] = useState(0.2);
    const [loaded, setLoaded] = useState(false);

    useEffect(() => {
        const element = box.current;

        if (!element) {
            return;
        }

        const measure = () => setScale(element.clientWidth / PAGE_WIDTH);
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(element);

        return () => observer.disconnect();
    }, []);

    return (
        <div ref={box} className="relative w-full overflow-hidden rounded-[14px] bg-surface-2 shadow-[inset_0_0_0_1px_var(--line)]" style={{ aspectRatio: `${PAGE_WIDTH} / ${PAGE_HEIGHT}` }}>
            {!loaded && <div className="absolute inset-0 animate-pulse bg-surface-3" aria-hidden="true" />}
            <iframe
                src={design.previewUrl}
                loading="lazy"
                tabIndex={-1}
                aria-hidden="true"
                title={t('Preview of the :name design', { name: design.label })}
                onLoad={() => setLoaded(true)}
                className={cn('pointer-events-none absolute top-0 left-0 origin-top-left border-0 bg-white transition-opacity duration-300', loaded ? 'opacity-100' : 'opacity-0')}
                style={{ width: PAGE_WIDTH, height: PAGE_HEIGHT, transform: `scale(${scale})` }}
            />
        </div>
    );
}

/**
 * The four designs a clinic's website comes in, each as a live miniature. Picking one saves it right away on a site that
 * exists; before the first deploy it is only kept here and goes along with the Deploy press.
 */
export function DesignPicker({ designs, value, onSelect, disabled }: { designs: ClinicDesign[]; value: string; onSelect: (value: string) => void; disabled?: boolean }) {
    const t = useT();
    const [previewing, setPreviewing] = useState(false);
    const [width, setWidth] = useState<'desktop' | 'mobile'>('desktop');
    const selected = designs.find((design) => design.value === value) ?? designs[0];

    return (
        <div className="flex flex-col gap-3">
            <div className="px-1">
                <h3 className="text-subheadline font-semibold text-fg">{t('Design')}</h3>
                <p className="text-footnote text-fg-3">{t('Pick how your website looks. You can change it any time.')}</p>
            </div>
            <div role="radiogroup" aria-label={t('Design')} className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {designs.map((design) => {
                    const active = design.value === selected.value;

                    return (
                        <button
                            key={design.value}
                            type="button"
                            role="radio"
                            aria-checked={active}
                            disabled={disabled}
                            onClick={() => onSelect(design.value)}
                            className={cn(
                                'group pressable flex min-w-0 flex-col gap-2 rounded-[18px] bg-surface p-2 text-left shadow-[inset_0_0_0_1px_var(--line)] transition-[box-shadow,transform] duration-200 ease-out disabled:opacity-60',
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
                            <span className="px-1 pb-1">
                                <span className="block text-callout font-semibold text-fg">{t(design.label)}</span>
                                <span className="block text-footnote text-pretty text-fg-3">{t(design.description)}</span>
                            </span>
                        </button>
                    );
                })}
            </div>
            <Button type="button" variant="secondary" size="sm" onClick={() => setPreviewing(true)} icon={<Eye className="size-4" />} className="self-start">
                {t('Preview')}
            </Button>

            <Sheet open={previewing} onOpenChange={setPreviewing} title={t('Preview of the :name design', { name: selected.label })} wide>
                <div className="flex flex-col gap-3">
                    <SegmentedControl
                        label={t('Screen size')}
                        value={width}
                        onChange={setWidth}
                        options={[
                            { value: 'desktop', label: t('Desktop') },
                            { value: 'mobile', label: t('Mobile') },
                        ]}
                    />
                    <div className="flex justify-center rounded-xl bg-surface-2 p-2">
                        <iframe
                            key={selected.value}
                            src={selected.previewUrl}
                            title={t('Preview of the :name design', { name: selected.label })}
                            className={cn('h-[70dvh] max-w-full rounded-lg border-0 bg-white shadow-[inset_0_0_0_1px_var(--line)] transition-[width] duration-200', width === 'mobile' ? 'w-[390px]' : 'w-full')}
                        />
                    </div>
                </div>
            </Sheet>
        </div>
    );
}
