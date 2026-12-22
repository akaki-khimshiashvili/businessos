import { router } from '@inertiajs/react';
import { Camera, X } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { chipClasses, DoctorAvatar, Notice } from '@/Components/clinic/shared';
import { Button } from '@/Components/ui/Button';
import { TextArea } from '@/Components/ui/TextArea';
import { TextField } from '@/Components/ui/TextField';
import { Toggle } from '@/Components/ui/Toggle';
import { useLocale, useT } from '@/lib/i18n';
import { formatDuration } from '@/lib/duration';
import { formatMoney } from '@/lib/money';

export interface DoctorProfile {
    bio: string | null;
    languages: string[];
    experienceYears: number | null;
    showOnBookingPage: boolean;
    photoUrl: string | null;
}

export interface ProfileDoctor {
    id: number;
    name: string;
    specialty: string | null;
    color: string;
    profile: DoctorProfile;
}

export interface ProfileService {
    id: number;
    name: string;
    duration: number;
    price: number | null;
    priceFrom: boolean;
    note: string | null;
}

/** The codes a doctor can say they speak, with the words patients read. */
const LANGUAGES: Record<string, string> = {
    ka: 'Georgian',
    en: 'English',
    ru: 'Russian',
    tr: 'Turkish',
    uk: 'Ukrainian',
    de: 'German',
    fr: 'French',
    az: 'Azerbaijani',
    hy: 'Armenian',
    ar: 'Arabic',
};

const MAX_LANGUAGES = 6;
const MAX_PHOTO_BYTES = 2 * 1024 * 1024;

/** What patients are told about a doctor, and the card showing how it will read. */
export function DoctorProfileSection({ doctor, services = [] }: { doctor: ProfileDoctor; services?: ProfileService[] }) {
    const t = useT();
    const locale = useLocale();
    const [bio, setBio] = useState(doctor.profile.bio ?? '');
    const [languages, setLanguages] = useState<string[]>(doctor.profile.languages);
    const [years, setYears] = useState(doctor.profile.experienceYears === null ? '' : String(doctor.profile.experienceYears));
    const [visible, setVisible] = useState(doctor.profile.showOnBookingPage);
    const [photo, setPhoto] = useState<File | null>(null);
    const [removePhoto, setRemovePhoto] = useState(false);
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [tooBig, setTooBig] = useState(false);
    const input = useRef<HTMLInputElement>(null);

    const preview = useMemo(() => (photo ? URL.createObjectURL(photo) : null), [photo]);
    useEffect(() => () => (preview ? URL.revokeObjectURL(preview) : undefined), [preview]);
    const shownPhoto = removePhoto ? null : (preview ?? doctor.profile.photoUrl);

    const toggleLanguage = (code: string) => setLanguages((current) => (current.includes(code) ? current.filter((one) => one !== code) : current.length < MAX_LANGUAGES ? [...current, code] : current));

    const pick = (file: File | undefined) => {
        setTooBig(false);

        if (file && file.size > MAX_PHOTO_BYTES) {
            setTooBig(true);

            return;
        }

        setPhoto(file ?? null);
        setRemovePhoto(false);
    };

    const save = () => {
        router.post(
            route('doctors.profile', doctor.id),
            { bio, languages, experience_years: years, show_on_booking_page: visible, photo, remove_photo: removePhoto },
            {
                forceFormData: true,
                preserveScroll: true,
                preserveState: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onSuccess: () => {
                    setErrors({});
                    setPhoto(null);
                    setRemovePhoto(false);
                },
                onError: setErrors,
            },
        );
    };

    return (
        <div className="flex flex-col gap-5">
            <div className="flex flex-col gap-4">
                <div className="flex items-center gap-4">
                    <PhotoCircle doctor={doctor} src={shownPhoto} className="size-20" />
                    <div className="flex flex-col items-start gap-2">
                        <input ref={input} type="file" accept="image/jpeg,image/png,image/webp" className="sr-only" onChange={(event) => pick(event.target.files?.[0])} aria-label={t('Photo')} />
                        <Button variant="secondary" size="sm" onClick={() => input.current?.click()} icon={<Camera className="size-4" />}>
                            {shownPhoto ? t('Change photo') : t('Add a photo')}
                        </Button>
                        {shownPhoto && (
                            <button type="button" className="hit-area inline-flex items-center gap-1 text-footnote font-semibold text-fg-2 hover:text-danger" onClick={() => (setPhoto(null), setRemovePhoto(true))}>
                                <X className="size-3.5" aria-hidden="true" />
                                {t('Remove photo')}
                            </button>
                        )}
                        <p className="text-footnote text-fg-3">{t('JPG, PNG or WebP, up to 2 MB.')}</p>
                    </div>
                </div>
                {(tooBig || errors.photo) && <Notice tone="danger">{tooBig ? t('The photo can be at most 2 MB.') : errors.photo}</Notice>}

                <TextArea
                    label={t('About the doctor')}
                    rows={5}
                    maxLength={1500}
                    value={bio}
                    onChange={(event) => setBio(event.target.value)}
                    hint={t('Education, approach, what patients can expect. Up to 1500 characters; the assistant tells patients the start of it.')}
                    error={errors.bio}
                />

                <fieldset className="flex flex-col gap-2">
                    <legend className="px-1 text-footnote font-medium text-fg-2">{t('Languages spoken')}</legend>
                    <div className="flex flex-wrap gap-2">
                        {Object.entries(LANGUAGES).map(([code, name]) => (
                            <button key={code} type="button" aria-pressed={languages.includes(code)} onClick={() => toggleLanguage(code)} className={chipClasses(languages.includes(code))}>
                                {t(name)}
                            </button>
                        ))}
                    </div>
                    {errors.languages && <p className="px-1 text-footnote text-danger">{errors.languages}</p>}
                </fieldset>

                <TextField
                    label={t('Years of experience')}
                    inputMode="numeric"
                    value={years}
                    onChange={(event) => setYears(event.target.value.replace(/\D/g, '').slice(0, 2))}
                    error={errors.experience_years}
                    className="sm:max-w-48"
                />

                <Toggle checked={visible} onChange={setVisible} label={t('Show on the booking page')} description={t('Patients can see this doctor and pick them when booking online.')} />
            </div>

            <div className="flex flex-col gap-2">
                <p className="px-1 text-footnote font-medium text-fg-2">{t('How patients see it')}</p>
                <article className="flex flex-col gap-3 rounded-xl bg-surface-2/60 p-4 shadow-[inset_0_0_0_1px_var(--line)]">
                    <div className="flex items-center gap-3">
                        <PhotoCircle doctor={doctor} src={shownPhoto} className="size-14" />
                        <div className="min-w-0">
                            <h3 className="text-headline break-words text-fg">{doctor.name}</h3>
                            <p className="text-footnote text-fg-2">{[doctor.specialty, years !== '' ? t(':count years of experience', { count: Number(years) }) : null].filter(Boolean).join(' · ')}</p>
                        </div>
                    </div>
                    {languages.length > 0 && <p className="text-footnote text-fg-2">{languages.map((code) => t(LANGUAGES[code] ?? code)).join(' · ')}</p>}
                    {bio.trim() !== '' && <p className="text-callout text-pretty whitespace-pre-line text-fg">{bio.trim()}</p>}
                    {services.length > 0 && (
                        <ul className="flex flex-col gap-1 border-t border-separator pt-3 text-footnote text-fg-2">
                            {services.map((service) => (
                                <li key={service.id} className="flex flex-wrap justify-between gap-x-3">
                                    <span className="text-fg">
                                        {service.name}
                                        {service.note ? <span className="text-fg-3"> · {service.note}</span> : null}
                                    </span>
                                    <span className="tabular-nums">{[service.price === null ? t('Price on request') : service.price === 0 ? t('Free') : `${service.priceFrom ? `${t('from')} ` : ''}${formatMoney(service.price, locale)}`, formatDuration(t, service.duration)].join(' · ')}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                    {!visible && <p className="text-footnote text-fg-3">{t('Hidden from the booking page.')}</p>}
                </article>
            </div>

            <Button size="lg" fullWidth loading={saving} onClick={save}>
                {t('Save profile')}
            </Button>
        </div>
    );
}

function PhotoCircle({ doctor, src, className }: { doctor: ProfileDoctor; src: string | null; className: string }) {
    if (src === null) {
        return <DoctorAvatar name={doctor.name} color={doctor.color} className={`${className} text-headline`} />;
    }

    return <img src={src} alt="" className={`${className} shrink-0 rounded-full object-cover shadow-[inset_0_0_0_1px_var(--line)]`} />;
}
