import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';
import React from 'react';
import { Link, useNavigate } from 'react-router';
import Icon from '../../../shared/components/Icon';
import { handleInternalNetworkLinkClick } from './activityUtils';
import type { Activity, Theme } from '@/types';

interface ActivityHeaderProps {
    item: Activity;
    avatarUrl: string;
    themeObj?: Theme;
    /** The title to show: the translated one when the reader is seeing the translation, else the stored title. */
    topicTitle?: string;
    /** The language of a shown translated title; absent for the stored title, which carries no lang. */
    topicTitleLanguage?: string;
    topicLinkMode: 'group' | 'relative';
    headline: React.ReactNode;
    dateFormatted: string;
    isBumped: boolean;
    showGroupInfo: boolean;
    isPinned: boolean;
    libraryActivityCount?: number;
    ROOT: string;
}

export default function ActivityHeader({
    item,
    avatarUrl,
    themeObj,
    topicTitle,
    topicTitleLanguage,
    topicLinkMode,
    headline,
    dateFormatted,
    isBumped,
    showGroupInfo,
    isPinned,
    libraryActivityCount = 0,
    ROOT,
}: ActivityHeaderProps) {
    const navigate = useNavigate();
    const isLibrarySummary = libraryActivityCount > 1;
    const authorName =
        item.user_name || item.name || item.author_name || __('A member', 'iarf-network');
    const authorPath = item.user_nicename
        ? `${ROOT}/members/${encodeURIComponent(item.user_nicename)}`
        : '';
    // Shown title may be translated; the link target always filters by the stored title.
    const displayTitle = topicTitle ?? item.iarf_topic_title;

    return (
        <div className="flex gap-3 sm:gap-4 mb-2 relative z-10">
            {/* Avatar */}
            <div className="flex-shrink-0">
                {avatarUrl && !avatarUrl.includes('mystery-man') ? (
                    <img
                        loading="lazy"
                        decoding="async"
                        src={avatarUrl}
                        className="w-12 h-12 rounded-full border border-gray-100 shadow-sm object-cover bg-white"
                        alt=""
                    />
                ) : (
                    <div className="w-12 h-12 rounded-full border border-gray-100 shadow-sm bg-gray-100 flex items-center justify-center text-gray-600 text-xl">
                        <Icon name="user" />
                    </div>
                )}
            </div>

            {/* Header Content */}
            <div className="flex-1 min-w-0 pt-0.5">
                {(displayTitle || themeObj) && (
                    <div className="mb-1 flex items-start gap-1.5 text-[11px] font-bold uppercase leading-4 tracking-wider text-gray-500">
                        <Icon name="folder-open" className="mt-0.5 shrink-0 text-gray-400" />
                        <span className="min-w-0 break-words">
                            {themeObj?.label}
                            {themeObj && displayTitle && ' • '}
                            {displayTitle && item.iarf_topic_title && (
                                <Link
                                    lang={topicTitleLanguage}
                                    to={
                                        topicLinkMode === 'relative'
                                            ? `?topic=${encodeURIComponent(item.iarf_topic_title)}`
                                            : item.group_slug
                                              ? `${ROOT}/groups/${item.group_slug}?topic=${encodeURIComponent(item.iarf_topic_title)}`
                                              : `${ROOT}/activity/${item.id}`
                                    }
                                    className="hover:text-primary transition-colors"
                                >
                                    {displayTitle}
                                </Link>
                            )}
                        </span>
                    </div>
                )}
                <div
                    className="flex items-center flex-wrap gap-2 text-gray-900 font-bold text-[15px] leading-snug break-words"
                    onClick={(event) => handleInternalNetworkLinkClick(event, navigate)}
                >
                    {isPinned && (
                        <span className="text-[11px] uppercase tracking-wide bg-yellow-100 text-yellow-800 px-2 py-0.5 rounded-full font-bold flex items-center gap-1">
                            <Icon name="pin" className="text-[9px]" />{' '}
                            {__('Pinned', 'iarf-network')}
                        </span>
                    )}
                    {isLibrarySummary ? (
                        <span>
                            {interpolate(
                                sprintf(
                                    /* translators: %d: number of items added to the library. */
                                    _n(
                                        '<author/> added %d item to the library',
                                        '<author/> added %d items to the library',
                                        libraryActivityCount,
                                        'iarf-network',
                                    ),
                                    libraryActivityCount,
                                ),
                                {
                                    author: authorPath ? (
                                        <Link
                                            to={authorPath}
                                            className="hover:text-primary hover:underline"
                                        >
                                            {authorName}
                                        </Link>
                                    ) : (
                                        <span>{authorName}</span>
                                    ),
                                },
                            )}
                        </span>
                    ) : (
                        <span>{headline}</span>
                    )}
                </div>
                <div className="text-xs text-gray-500 mt-0.5 flex items-center gap-1 flex-wrap">
                    <span>{dateFormatted}</span>
                    {isBumped && item.type !== 'activity_comment' && (
                        <>
                            <span>·</span>
                            <span className="text-primary font-medium flex items-center gap-1">
                                <Icon name="reply" /> {__('Active recently', 'iarf-network')}
                            </span>
                        </>
                    )}
                    {showGroupInfo && item.component === 'groups' && item.item_id && (
                        <>
                            <span>·</span>
                            <span className="text-gray-500">
                                {__('Group Activity', 'iarf-network')}
                            </span>
                        </>
                    )}
                </div>
            </div>
        </div>
    );
}
