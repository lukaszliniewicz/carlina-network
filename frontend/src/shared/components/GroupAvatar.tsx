import { useState, type ImgHTMLAttributes } from 'react';
import Icon from './ShellIcon';
import { normalizeAvatarUrl, shouldRenderAvatarImage, withFailedAvatarUrl } from './avatarFallback';

type GroupAvatarProps = {
    url?: string | null;
    alt?: string;
    className?: string;
    fallbackClassName?: string;
    loading?: 'eager' | 'lazy';
    fetchPriority?: ImgHTMLAttributes<HTMLImageElement>['fetchPriority'];
};

export default function GroupAvatar({
    url,
    alt = '',
    className = '',
    fallbackClassName = '',
    loading = 'lazy',
    fetchPriority = 'auto',
}: GroupAvatarProps) {
    const [failedUrls, setFailedUrls] = useState<ReadonlySet<string>>(() => new Set());
    const source = normalizeAvatarUrl(url);

    if (shouldRenderAvatarImage(source, failedUrls)) {
        return (
            <img
                loading={loading}
                fetchPriority={fetchPriority}
                decoding="async"
                src={source}
                alt={alt}
                className={className}
                onError={() => setFailedUrls((current) => withFailedAvatarUrl(current, source))}
            />
        );
    }

    return (
        <span
            className={fallbackClassName || className}
            aria-hidden={alt === '' ? true : undefined}
            role={alt === '' ? undefined : 'img'}
            aria-label={alt === '' ? undefined : alt}
        >
            <Icon name="users" />
        </span>
    );
}
