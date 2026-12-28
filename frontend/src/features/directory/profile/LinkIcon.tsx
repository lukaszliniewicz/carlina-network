import BrandMark from '@/shared/components/BrandMark';
import Icon from '@/shared/components/Icon';
import { serviceMark } from './linkServices';

export default function LinkIcon({ role }: { role: string }) {
    const mark = serviceMark(role);
    if (mark) return <BrandMark icon={mark} />;
    return <Icon name={role === 'link.website' ? 'globe' : 'link'} className="size-4 shrink-0" />;
}
