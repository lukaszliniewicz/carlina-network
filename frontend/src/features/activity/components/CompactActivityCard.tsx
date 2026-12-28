import { __, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import useActivityTranslationLanguage from '../hooks/useActivityTranslationLanguage';
import useActivityLike from '../hooks/useActivityLike';
import {
    activityOriginalHtml,
    activityTranslatedHtml,
    activityTranslatedTitle,
} from '../utils/activityTranslation';
import React, { useMemo } from 'react';
import { getAutoTopicTitle } from './activityUtils';
import { htmlToPlainText } from '@/shared/utils/plainText';
import { flattenActivityComments, getActivityReplyCount } from '@/shared/utils/flattenThreads';
import Icon from '../../../shared/components/Icon';
import { HeaderRow } from '@/shared/components/ui';
import type { Activity, ActivityAttachment, Theme } from '@/types';

interface CompactActivityCardProps {
    item: Activity;
    globalThemes: Theme[];
    onExpand: () => void;
    showGroupInfo?: boolean;
}

const getExcerptFromHtml = (html: string, maxLength = 120): string => {
    const rawText = htmlToPlainText(html);
    return rawText.length > maxLength ? `${rawText.substring(0, maxLength)}...` : rawText;
};

const getAttachmentFallback = (attachments: ActivityAttachment[] = []): string => {
    if (!Array.isArray(attachments) || attachments.length === 0) return '';
    const firstType = attachments[0]?.type || '';

    if (attachments[0]?.media_kind === 'diagram' || firstType === 'image/svg+xml')
        return __('Shared a diagram', 'iarf-network');
    if (firstType.includes('image')) return __('Shared a photo', 'iarf-network');
    if (firstType.includes('video')) return __('Shared a video', 'iarf-network');
    return __('Shared an attachment', 'iarf-network');
};

const formatTimeSince = (value: string | Date): string => {
    try {
        const date = value instanceof Date ? value : new Date(value);
        const diffSeconds = Math.round((date.getTime() - Date.now()) / 1000);
        const formatter = new Intl.RelativeTimeFormat(displayLocale(), { numeric: 'auto' });
        const ranges: Array<{
            limit: number;
            divisor: number;
            unit: Intl.RelativeTimeFormatUnit;
        }> = [
            { limit: 60, divisor: 1, unit: 'second' },
            { limit: 3600, divisor: 60, unit: 'minute' },
            { limit: 86400, divisor: 3600, unit: 'hour' },
            { limit: 604800, divisor: 86400, unit: 'day' },
            { limit: 2592000, divisor: 604800, unit: 'week' },
            { limit: 31536000, divisor: 2592000, unit: 'month' },
            { limit: Infinity, divisor: 31536000, unit: 'year' },
        ];

        for (const range of ranges) {
            if (Math.abs(diffSeconds) < range.limit) {
                return formatter.format(
                    Math.round(diffSeconds / range.divisor),
                    range.unit as Intl.RelativeTimeFormatUnit,
                );
            }
        }
    } catch {
        return __('recently', 'iarf-network');
    }

    return __('recently', 'iarf-network');
};

export default function CompactActivityCard({
    item,
    globalThemes,
    onExpand,
    showGroupInfo = false,
}: CompactActivityCardProps) {
    const translationLanguage = useActivityTranslationLanguage();

    const isLiked = item.favorited;

    const likeItem = useActivityLike(item, item.id);

    const translatedHtml = activityTranslatedHtml(item, translationLanguage);
    const contentHtml = translatedHtml ?? activityOriginalHtml(item);
    const translatedTitle = activityTranslatedTitle(item, translationLanguage);
    const displayTitle =
        translatedTitle ?? (item.iarf_topic_title || getAutoTopicTitle(contentHtml));
    const themeObj = globalThemes?.find((t) => t.slug === item.iarf_theme);
    const createdDate = item.iarf_created_at ? new Date(item.iarf_created_at) : new Date(item.date);

    const rootExcerpt =
        getExcerptFromHtml(contentHtml, 220) || getAttachmentFallback(item.iarf_attachments);

    const flatComments = useMemo(
        () => flattenActivityComments(item.comments || []),
        [item.comments],
    );
    const replyCount = useMemo(() => getActivityReplyCount(item), [item]);
    const latestReply = useMemo(() => {
        if (flatComments.length > 0) {
            const last = flatComments[flatComments.length - 1];
            const lastContent =
                activityTranslatedHtml(last, translationLanguage) ?? activityOriginalHtml(last);
            const excerpt =
                getExcerptFromHtml(lastContent, 80) || getAttachmentFallback(last.iarf_attachments);

            return {
                name: last.user_name || last.name,
                avatar: last.user_avatar?.thumb,
                excerpt,
                date: new Date(last.date),
            };
        }

        return null;
    }, [flatComments, translationLanguage]);

    const groupName =
        showGroupInfo && item.component === 'groups' && item.group_name
            ? item.group_name
            : __('Group Post', 'iarf-network');

    return (
        <div
            onClick={() => onExpand()}
            onKeyDown={(event) => {
                if (
                    event.target === event.currentTarget &&
                    (event.key === 'Enter' || event.key === ' ')
                ) {
                    event.preventDefault();
                    onExpand();
                }
            }}
            role="button"
            tabIndex={0}
            className="bg-white border border-gray-200 rounded-xl p-4 sm:p-5 hover:shadow-md transition-all group cursor-pointer mb-4 relative isolate"
        >
            <div className="flex flex-col">
                {/* Header Row: Title + Actions */}
                <HeaderRow
                    size="xs"
                    className="mb-2 sm:mb-2.5"
                    titleClassName="min-w-0"
                    actions={
                        <>
                            <button
                                type="button"
                                onClick={(e) => {
                                    e.stopPropagation();
                                    likeItem();
                                }}
                                className={`flex items-center gap-1.5 px-2 py-0.5 rounded-md border transition-colors ${isLiked ? 'bg-red-50 text-red-500 border-red-100 hover:bg-red-100' : 'bg-gray-50 text-gray-500 border-gray-100 hover:border-primary/20 hover:bg-primary-subtle hover:text-primary'}`}
                                aria-pressed={isLiked}
                                title={
                                    isLiked
                                        ? __('Unlike', 'iarf-network')
                                        : __('Like', 'iarf-network')
                                }
                            >
                                <Icon name={isLiked ? 'heart' : 'thumbs-up'} className="text-xs" />
                                <span className="text-xs font-bold">
                                    {item.favorite_count || 0}
                                </span>
                            </button>
                            <div className="flex items-center gap-1.5 text-gray-500 bg-gray-50 px-2 py-0.5 rounded-md border border-gray-100 group-hover:border-primary/20 group-hover:bg-primary-subtle group-hover:text-primary transition-colors">
                                <Icon name="comments" className="text-xs" />
                                <span className="text-xs font-bold">{replyCount}</span>
                            </div>
                        </>
                    }
                >
                    <h3 className="flex-1 min-w-0 text-[15px] sm:text-base font-bold text-gray-900 group-hover:text-primary transition-colors leading-snug line-clamp-2">
                        {translatedTitle !== undefined ? (
                            <span lang={item.content_translation?.language}>{displayTitle}</span>
                        ) : (
                            displayTitle
                        )}
                        {item.is_notify_all && (
                            <span
                                className="ml-2 text-xs bg-yellow-100 text-yellow-800 px-1.5 py-0.5 rounded-full align-middle"
                                title={__('Notify All active', 'iarf-network')}
                            >
                                <Icon name="bell" />
                            </span>
                        )}
                    </h3>
                </HeaderRow>

                {/* Meta Row */}
                <div className="flex flex-wrap items-center gap-x-2 sm:gap-x-3 gap-y-1.5 text-xs  text-gray-500 font-medium mb-3">
                    <span className="flex max-w-full items-center gap-1.5 min-w-0">
                        <img
                            loading="lazy"
                            decoding="async"
                            src={item.user_avatar?.thumb}
                            className="w-5 h-5 rounded-full border border-gray-100 object-cover bg-gray-50 flex-shrink-0"
                            alt=""
                        />
                        <span className="truncate">
                            {sprintf(
                                /* translators: %s: member name. */
                                __('Started by %s', 'iarf-network'),
                                item.user_name,
                            )}
                        </span>
                    </span>
                    <span className="w-1 h-1 rounded-full bg-gray-300 hidden sm:block"></span>
                    <span className="flex items-center gap-1.5">
                        <Icon name="clock" />{' '}
                        {createdDate.toLocaleDateString(displayLocale(), {
                            month: 'short',
                            day: 'numeric',
                        })}
                    </span>

                    {themeObj && (
                        <>
                            <span className="w-1 h-1 rounded-full bg-gray-300 hidden sm:block"></span>
                            <span
                                className="px-2 py-0.5 rounded-md font-bold text-[11px] uppercase tracking-wider"
                                style={{
                                    backgroundColor: `${themeObj.color || '#64748b'}15`,
                                    color: themeObj.color || '#64748b',
                                    border: `1px solid ${themeObj.color || '#64748b'}30`,
                                }}
                            >
                                {themeObj.label}
                            </span>
                        </>
                    )}

                    {showGroupInfo && item.group_slug && (
                        <>
                            <span className="w-1 h-1 rounded-full bg-gray-300 hidden sm:block"></span>
                            <span className="px-2 py-0.5 rounded-md font-bold text-[11px] uppercase tracking-wider bg-gray-100 text-gray-600 border border-gray-200 flex items-center gap-1.5 mt-1 sm:mt-0">
                                <Icon name="users" className="text-gray-400" />{' '}
                                <span>{groupName}</span>
                            </span>
                        </>
                    )}
                </div>

                {/* Preview Row: Full Width */}
                <div className="w-full space-y-3">
                    {rootExcerpt && (
                        <p className="text-sm text-gray-600 line-clamp-2 leading-relaxed">
                            {translatedHtml !== undefined && (
                                <span className="block text-xs mb-1">
                                    {__('Translated from English', 'iarf-network')}
                                </span>
                            )}
                            <span
                                lang={
                                    translatedHtml !== undefined
                                        ? item.content_translation?.language
                                        : undefined
                                }
                            >
                                {rootExcerpt}
                            </span>
                        </p>
                    )}

                    {latestReply && (
                        <div className="topic-latest-strip bg-gray-50/80 rounded-lg p-2.5 sm:px-3 sm:py-2 border border-gray-100 flex items-center gap-2 sm:gap-3 overflow-hidden">
                            <Icon
                                name="reply"
                                className="scale-x-[-1] text-gray-300 text-[10px] flex-shrink-0 mt-0.5"
                            />
                            <img
                                loading="lazy"
                                decoding="async"
                                src={latestReply.avatar || item.user_avatar?.thumb}
                                className="w-5 h-5 rounded-full object-cover flex-shrink-0 border border-white shadow-sm bg-gray-100"
                                alt=""
                            />
                            <div className="flex-1 min-w-0 text-xs text-gray-600 truncate">
                                <span className="topic-latest-name font-bold text-gray-800">
                                    {latestReply.name}
                                </span>
                                <span className="text-gray-500 mx-1">
                                    {sprintf(
                                        /* translators: %s: how long ago the reply was posted, for example "2 hours ago". */
                                        __('replied %s:', 'iarf-network'),
                                        formatTimeSince(latestReply.date),
                                    )}
                                </span>
                                <span className="italic">"{latestReply.excerpt}"</span>
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
