import { __, sprintf } from '@/shared/i18n/wordpress';
import { videoEmbedUrl } from '@/shared/utils/activityVideo';
import React from 'react';
import { useQuery } from '@tanstack/react-query';
import { getLibraryItem } from '@/api';
import ClickToPlayVideo from './ClickToPlayVideo';
import Icon from './Icon';

export default function RecommendationCard({ libraryItemId }: { libraryItemId: number }) {
    const { data: item, isLoading } = useQuery({
        queryKey: ['library-item', libraryItemId],
        queryFn: () => getLibraryItem(libraryItemId),
        enabled: !!libraryItemId,
        staleTime: 300000,
    });

    if (isLoading) {
        return (
            <div className="mt-3 flex gap-4 p-4 border border-gray-100 rounded-xl bg-gray-50 animate-pulse">
                <div className="w-20 h-28 bg-gray-200 rounded"></div>
                <div className="flex-1 space-y-2 py-2">
                    <div className="h-4 bg-gray-200 rounded w-3/4"></div>
                    <div className="h-3 bg-gray-200 rounded w-1/2"></div>
                </div>
            </div>
        );
    }

    if (!item) return null;

    const video =
        item.source_url &&
        (item.media_type === 'video' || item.terms?.type?.some((type) => type.slug === 'video'))
            ? videoEmbedUrl(item.source_url)
            : null;

    return (
        <div className="library-recommendation-card mt-3 mb-2 bg-white border border-gray-200 rounded-xl overflow-hidden shadow-sm hover:shadow-md transition-shadow group flex flex-col sm:flex-row">
            <div className="w-full sm:w-32 h-48 sm:h-auto bg-gray-100 flex-shrink-0 relative overflow-hidden flex items-center justify-center">
                {item.thumbnail_url ? (
                    <img
                        loading="lazy"
                        decoding="async"
                        src={item.thumbnail_url}
                        alt={item.title}
                        className="w-full h-full object-cover sm:object-contain p-0 sm:p-2"
                    />
                ) : (
                    <Icon name="book" className="text-4xl text-gray-300" />
                )}
            </div>

            <div className="p-4 flex-1 flex flex-col">
                {video && (
                    <ClickToPlayVideo
                        embedUrl={video}
                        title={item.title}
                        playLabel={sprintf(
                            /* translators: %s: the title of the recommended video. */
                            __('Play video %s', 'iarf-network'),
                            item.title,
                        )}
                        className="mb-3 rounded-lg"
                    />
                )}
                <div className="mb-auto">
                    <span className="text-[11px] font-bold uppercase tracking-wider text-green-600 bg-green-50 px-2 py-0.5 rounded mb-2 inline-block">
                        <Icon name="thumbs-up" className="mr-1" />{' '}
                        {__('Recommended', 'iarf-network')}
                    </span>

                    <a
                        href={item.permalink}
                        className="library-recommendation-title font-heading font-bold text-lg text-gray-900 leading-tight hover:text-primary transition-colors mb-1 block"
                    >
                        {item.title}
                    </a>

                    {item.item_author && (
                        <div className="library-recommendation-excerpt text-sm text-gray-600 mb-2">
                            {item.item_author}
                        </div>
                    )}
                </div>

                <div className="flex items-center justify-between pt-3 border-t border-gray-100 mt-3">
                    <div className="text-xs text-gray-500">
                        {item.terms?.type?.[0]?.name || __('Resource', 'iarf-network')}
                    </div>
                    <a
                        href={item.permalink}
                        className="library-recommendation-cta text-xs font-bold bg-gray-50 hover:bg-primary hover:text-white text-gray-600 border border-gray-200 px-3 py-1.5 rounded-lg transition-all"
                    >
                        {__('View in Library', 'iarf-network')}
                    </a>
                </div>
            </div>
        </div>
    );
}
