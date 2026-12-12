import { BookOpen, LifeBuoy } from 'lucide-react';
import { Group, Row } from '@/Components/ui/Group';
import { useT } from '@/lib/i18n';

/** Where to go when the answer is not here. */
export function StillStuck() {
    const t = useT();

    return (
        <Group title={t('Did not find your answer?')} className="mt-10">
            <Row icon={<LifeBuoy />} label={t('Help and ideas')} detail={t('Ask for help, report a problem or suggest a feature')} href={route('support.index')} />
            <Row icon={<BookOpen />} label={t('Setup guide')} detail={t('Connect Instagram and Facebook, step by step')} href={route('guide')} />
        </Group>
    );
}
