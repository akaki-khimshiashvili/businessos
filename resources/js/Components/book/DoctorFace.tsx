import { cn } from '@/lib/cn';
import type { PublicDoctor } from '@/lib/book';

/** A doctor's photo, or their initials when there is none. */
export function DoctorFace({ doctor, className }: { doctor: Pick<PublicDoctor, 'name' | 'photoUrl'>; className?: string }) {
    const initials = doctor.name
        .replace(/^(dr\.?|ექ\.?)\s+/i, '')
        .split(/\s+/)
        .map((part) => part[0])
        .slice(0, 2)
        .join('');

    return doctor.photoUrl ? (
        <img src={doctor.photoUrl} alt="" loading="lazy" className={cn(!className?.includes('size-') && 'size-12', 'shrink-0 rounded-full object-cover', className)} />
    ) : (
        <span aria-hidden="true" className={cn(!className?.includes('size-') && 'size-12', !className?.includes('text-') && 'text-callout', 'flex shrink-0 items-center justify-center rounded-full bg-accent-soft font-bold text-accent', className)}>
            {initials}
        </span>
    );
}
