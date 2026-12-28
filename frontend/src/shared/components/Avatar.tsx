import React, { useState } from 'react';
import { useSocket } from '@/shared/context/socketContextState';
import Icon from './Icon';
import { normalizeAvatarUrl, shouldRenderAvatarImage, withFailedAvatarUrl } from './avatarFallback';
import { nameInitials } from '@/shared/utils/nameInitials';
import { __, _x } from '@/shared/i18n/wordpress';

const sizes = {
    xs: 'w-6 h-6',
    sm: 'w-8 h-8',
    md: 'w-10 h-10',
    lg: 'w-12 h-12',
    xl: 'w-16 h-16',
    '2xl': 'w-24 h-24',
};

const dotSizes = {
    xs: 'w-1.5 h-1.5',
    sm: 'w-2 h-2',
    md: 'w-2.5 h-2.5',
    lg: 'w-3 h-3',
    xl: 'w-3.5 h-3.5',
    '2xl': 'w-5 h-5',
};

const initialsSizes = {
    xs: 'text-[0.625rem]',
    sm: 'text-xs',
    md: 'text-sm',
    lg: 'text-base',
    xl: 'text-xl',
    '2xl': 'text-3xl',
};

type AvatarSize = keyof typeof sizes;

const presenceLabel = (value: string): string => {
    switch (value) {
        case 'online':
            return _x('Online', 'member presence', 'iarf-network');
        case 'away':
            return _x('Away', 'member presence', 'iarf-network');
        default:
            return value.charAt(0).toUpperCase() + value.slice(1);
    }
};

export interface AvatarProps {
    url?: string | null;
    alt?: string;
    userId?: number | string | null;
    size?: AvatarSize;
    className?: string;
    imageClassName?: string;
    asSpan?: boolean;
    loading?: 'eager' | 'lazy';
    fetchPriority?: React.ImgHTMLAttributes<HTMLImageElement>['fetchPriority'];
    srcSet?: string;
}

export default function Avatar({
    url,
    alt,
    userId,
    size = 'md',
    className = '',
    imageClassName = 'border border-gray-200',
    asSpan = false,
    loading = 'lazy',
    fetchPriority = 'auto',
    srcSet,
}: AvatarProps) {
    const { onlineUsers } = useSocket();
    const Wrapper: React.ElementType = asSpan ? 'span' : 'div';
    const [failedUrls, setFailedUrls] = useState<ReadonlySet<string>>(() => new Set());

    const uid = parseInt(String(userId || 0), 10);
    // Get status from Map
    const status = onlineUsers.get(uid);

    const sizeClass = sizes[size] || sizes.md;
    const dotSize = dotSizes[size] || dotSizes.md;
    const source = normalizeAvatarUrl(url);
    const imageAlt = alt || __('User', 'iarf-network');

    // Determine Color
    let bgClass = 'bg-gray-300';
    if (status === 'online') bgClass = 'bg-green-500';
    if (status === 'away') bgClass = 'bg-orange-400';

    return (
        <Wrapper className={`relative inline-block flex-shrink-0 ${sizeClass} ${className}`}>
            {shouldRenderAvatarImage(source, failedUrls) ? (
                <img
                    src={source}
                    srcSet={srcSet}
                    alt={imageAlt}
                    loading={loading}
                    decoding="async"
                    fetchPriority={fetchPriority}
                    className={`w-full h-full rounded-full object-cover bg-gray-100 relative z-0 ${imageClassName}`}
                    onError={() => setFailedUrls((current) => withFailedAvatarUrl(current, source))}
                />
            ) : (
                <span
                    className={`flex h-full w-full items-center justify-center rounded-full bg-[var(--iarf-appearance-selection,#dcecff)] font-medium leading-none text-[var(--iarf-appearance-selection-text,#17395f)] relative z-0 ${initialsSizes[size]} ${imageClassName}`}
                    role="img"
                    aria-label={imageAlt}
                >
                    {nameInitials(alt ?? '') || <Icon name="user" />}
                </span>
            )}

            <span
                className={`avatar-status-dot absolute bottom-0 right-0 block ${dotSize} rounded-full ring-2 ring-[var(--iarf-appearance-elevated)] z-10 shadow-sm transition-colors duration-300 ${bgClass}`}
                title={status ? presenceLabel(status) : __('Offline', 'iarf-network')}
            />
            {status && <span className="sr-only">{presenceLabel(status)}</span>}
        </Wrapper>
    );
}
