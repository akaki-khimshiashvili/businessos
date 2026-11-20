import { router, usePage } from '@inertiajs/react';
import { Monitor, Moon, Sun } from 'lucide-react';
import { useState } from 'react';
import { SegmentedControl } from '@/Components/ui/SegmentedControl';
import { useT } from '@/lib/i18n';
import { applyTheme, currentPreference } from '@/lib/theme';
import type { Locale, ThemePreference } from '@/types/global';

function save(data: { locale?: Locale; theme?: ThemePreference }) {
    router.patch(route('preferences.update'), data, { preserveScroll: true, preserveState: true });
}

export function LanguageSwitcher({ className }: { className?: string }) {
    const t = useT();
    const { locale } = usePage().props.app;

    return (
        <SegmentedControl<Locale>
            className={className}
            label={t('Language')}
            value={locale}
            onChange={(value) => value !== locale && save({ locale: value })}
            options={[
                { value: 'ka', label: 'ქართ' },
                { value: 'en', label: 'Eng' },
            ]}
        />
    );
}

export function ThemeSwitcher({ className, withLabels = false }: { className?: string; withLabels?: boolean }) {
    const t = useT();
    const { auth } = usePage().props;
    const [preference, setPreference] = useState<ThemePreference>(() => auth.user?.theme ?? currentPreference());

    const change = (value: ThemePreference) => {
        setPreference(value);
        applyTheme(value); // instant; the request only persists it
        save({ theme: value });
    };

    return (
        <SegmentedControl<ThemePreference>
            className={className}
            label={t('Appearance')}
            value={preference}
            onChange={change}
            options={[
                { value: 'light', label: <><Sun />{withLabels && t('Light')}</>, ariaLabel: t('Light') },
                { value: 'dark', label: <><Moon />{withLabels && t('Dark')}</>, ariaLabel: t('Dark') },
                { value: 'system', label: <><Monitor />{withLabels && t('Auto')}</>, ariaLabel: t('Auto') },
            ]}
        />
    );
}
