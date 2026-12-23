import * as DropdownMenu from '@radix-ui/react-dropdown-menu';
import { CalendarOff, Check, ChevronDown, ChevronLeft, ChevronRight, Coffee, Ellipsis, Plus, UserRound, Users } from 'lucide-react';
import { type ReactNode } from 'react';
import { DoctorAvatar } from '@/Components/clinic/shared';
import { Button } from '@/Components/ui/Button';
import { DatePicker } from '@/Components/ui/DatePicker';
import { SegmentedControl } from '@/Components/ui/SegmentedControl';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

export type CalendarView = 'day' | 'week' | 'list';

export interface SpecialistOption {
    id: number;
    name: string;
    color: string;
    isMe: boolean;
}

const menuClasses = cn(
    'z-50 max-h-(--radix-dropdown-menu-content-available-height) w-max max-w-[calc(100vw-24px)] scroll-area overflow-y-auto overscroll-contain rounded-xl bg-surface p-1.5 outline-none',
    'shadow-[0_0_0_1px_var(--line),0_12px_32px_-8px_rgb(0_0_0/0.28),0_4px_10px_-4px_rgb(0_0_0/0.12)]',
    'origin-(--radix-dropdown-menu-content-transform-origin) transition-[opacity,transform] duration-150 ease-out',
    'starting:scale-[0.97] starting:opacity-0 motion-reduce:starting:scale-100',
);
const itemClasses = 'flex min-h-11 cursor-pointer items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-callout text-fg outline-none select-none transition-colors duration-100 data-highlighted:bg-fg/6';
const triggerClasses =
    'pressable flex h-11 items-center gap-2 rounded-lg bg-surface px-3 text-footnote font-semibold text-fg shadow-[inset_0_0_0_1px_var(--line)] outline-none hover:bg-surface-2 focus-visible:ring-2 focus-visible:ring-accent data-[state=open]:bg-surface-2 lg:h-9';

function ArrowButton({ label, onClick, children }: { label: string; onClick: () => void; children: ReactNode }) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-label={label}
            className="pressable flex size-11 shrink-0 items-center justify-center rounded-lg text-fg-2 hover:bg-fg/6 hover:text-fg focus-visible:ring-2 focus-visible:ring-accent focus-visible:outline-none lg:size-9"
        >
            {children}
        </button>
    );
}

interface ToolbarProps {
    date: string;
    today: string;
    title: string;
    view: CalendarView;
    /** A big screen: the week's seven columns only fit there. */
    desktop: boolean;
    stepLabels: { previous: string; next: string };
    onStep: (direction: -1 | 1) => void;
    onToday: () => void;
    onDate: (date: string) => void;
    onView: (view: CalendarView) => void;
    onBook?: () => void;
    specialists?: { all: SpecialistOption[]; selected: number[] | null; mine: boolean; canPickMine: boolean; onAll: () => void; onMine: () => void; onToggle: (id: number) => void };
    menu: { timeOffLabel: string | null; onTimeOff: () => void; onClosedDays: (() => void) | null };
}

/** The one slim row above the calendar: where you are in time, whose visits, how to look at them. */
export function CalendarToolbar({ date, today, title, view, desktop, stepLabels, onStep, onToday, onDate, onView, onBook, specialists, menu }: ToolbarProps) {
    const t = useT();

    return (
        <div className="flex flex-col gap-2 lg:flex-row lg:flex-wrap lg:items-center lg:justify-between lg:gap-3">
            <div className="flex min-w-0 items-center gap-1">
                <Button size="sm" variant="secondary" onClick={onToday} disabled={date === today} className="mr-1 max-lg:h-11">
                    {t('Today')}
                </Button>
                <ArrowButton label={stepLabels.previous} onClick={() => onStep(-1)}>
                    <ChevronLeft className="size-5" />
                </ArrowButton>
                <ArrowButton label={stepLabels.next} onClick={() => onStep(1)}>
                    <ChevronRight className="size-5" />
                </ArrowButton>
                <DatePicker toolbar className="min-w-0 flex-1 sm:flex-none" label={t('Pick a date')} title={title} today={today} value={date} onChange={onDate} />
            </div>

            <div className="flex items-center gap-2">
                {specialists && <SpecialistFilter {...specialists} />}
                <SegmentedControl<CalendarView>
                    label={t('View')}
                    className="min-w-0 flex-1 lg:flex-none lg:w-60 [&_button]:min-h-10 lg:[&_button]:min-h-8"
                    value={view}
                    onChange={onView}
                    options={[
                        { value: 'day', label: t('Day') },
                        ...(desktop ? [{ value: 'week' as const, label: t('Week') }] : []),
                        { value: 'list', label: t('List') },
                    ]}
                />
                {onBook && (
                    <Button onClick={onBook} icon={<Plus className="size-4.5" />} className="max-lg:hidden">
                        {t('New appointment')}
                    </Button>
                )}
                <OverflowMenu {...menu} />
            </div>
        </div>
    );
}

/** Stacked avatars with how many are shown; opens a menu to pick all, only oneself or any mix. */
function SpecialistFilter({ all, selected, mine, canPickMine, onAll, onMine, onToggle }: NonNullable<ToolbarProps['specialists']>) {
    const t = useT();
    const shown = mine ? all.filter((one) => one.isMe) : selected === null ? all : all.filter((one) => selected.includes(one.id));
    const everyone = !mine && selected === null;
    const summary = mine ? t('Only me') : everyone ? t('All doctors') : String(shown.length);

    if (all.length < 2 && !canPickMine) {
        return null;
    }

    return (
        <DropdownMenu.Root modal={false}>
            <DropdownMenu.Trigger aria-label={`${t('Doctors')}: ${summary}`} className={triggerClasses}>
                {shown.length === 0 ? (
                    <Users className="size-4 text-fg-2" aria-hidden="true" />
                ) : (
                    <span className="flex -space-x-2" aria-hidden="true">
                        {shown.slice(0, 3).map((one) => (
                            <DoctorAvatar key={one.id} name={one.name} color={one.color} className="size-6 text-[0.625rem] ring-2 ring-surface" />
                        ))}
                    </span>
                )}
                <span className="max-w-24 truncate max-sm:hidden">{summary}</span>
                {!everyone && !mine && <span className="tabular-nums sm:hidden">{shown.length}</span>}
                <ChevronDown className="size-4 text-fg-3" aria-hidden="true" />
            </DropdownMenu.Trigger>
            <DropdownMenu.Portal>
                <DropdownMenu.Content align="start" sideOffset={6} collisionPadding={12} className={cn(menuClasses, 'min-w-60')}>
                    <DropdownMenu.Label className="px-2.5 pt-1.5 pb-1 text-footnote font-semibold text-fg-2">{t('Doctors')}</DropdownMenu.Label>
                    <DropdownMenu.CheckboxItem checked={everyone} onSelect={onAll} className={itemClasses}>
                        <Users className="size-4.5 text-fg-2" aria-hidden="true" />
                        <span className="min-w-0 flex-1">{t('All doctors')}</span>
                        <Tick />
                    </DropdownMenu.CheckboxItem>
                    {canPickMine && (
                        <DropdownMenu.CheckboxItem checked={mine} onSelect={onMine} className={itemClasses}>
                            <UserRound className="size-4.5 text-fg-2" aria-hidden="true" />
                            <span className="min-w-0 flex-1">{t('Only me')}</span>
                            <Tick />
                        </DropdownMenu.CheckboxItem>
                    )}
                    {!mine && <DropdownMenu.Separator className="my-1 h-px bg-separator" />}
                    {!mine &&
                        all.map((one) => (
                            <DropdownMenu.CheckboxItem
                                key={one.id}
                                checked={selected === null || selected.includes(one.id)}
                                onSelect={(event) => {
                                    // Stays open, so several can be ticked in one go.
                                    event.preventDefault();
                                    onToggle(one.id);
                                }}
                                className={itemClasses}
                            >
                                <DoctorAvatar name={one.name} color={one.color} className="size-6 text-[0.625rem]" />
                                <span className="min-w-0 flex-1 text-pretty">{one.name}</span>
                                <Tick />
                            </DropdownMenu.CheckboxItem>
                        ))}
                </DropdownMenu.Content>
            </DropdownMenu.Portal>
        </DropdownMenu.Root>
    );
}

function Tick() {
    return (
        <span className="flex size-4 shrink-0 items-center justify-center">
            <DropdownMenu.ItemIndicator>
                <Check className="size-4 text-accent" strokeWidth={2.5} aria-hidden="true" />
            </DropdownMenu.ItemIndicator>
        </span>
    );
}

/** Time off and closed days: needed now and then, so out of the way. */
function OverflowMenu({ timeOffLabel, onTimeOff, onClosedDays }: ToolbarProps['menu']) {
    const t = useT();

    if (timeOffLabel === null && onClosedDays === null) {
        return null;
    }

    return (
        <DropdownMenu.Root modal={false}>
            <DropdownMenu.Trigger aria-label={t('More')} className={cn(triggerClasses, 'w-11 justify-center px-0 lg:w-9')}>
                <Ellipsis className="size-5" aria-hidden="true" />
            </DropdownMenu.Trigger>
            <DropdownMenu.Portal>
                <DropdownMenu.Content align="end" sideOffset={6} collisionPadding={12} className={cn(menuClasses, 'min-w-52')}>
                    {timeOffLabel !== null && (
                        <DropdownMenu.Item onSelect={onTimeOff} className={itemClasses}>
                            <Coffee className="size-4.5 text-fg-2" aria-hidden="true" />
                            {timeOffLabel}
                        </DropdownMenu.Item>
                    )}
                    {onClosedDays !== null && (
                        <DropdownMenu.Item onSelect={onClosedDays} className={itemClasses}>
                            <CalendarOff className="size-4.5 text-fg-2" aria-hidden="true" />
                            {t('Closed days')}
                        </DropdownMenu.Item>
                    )}
                </DropdownMenu.Content>
            </DropdownMenu.Portal>
        </DropdownMenu.Root>
    );
}
