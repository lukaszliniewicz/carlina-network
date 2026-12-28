import React, { useState } from 'react';
import { Link } from 'react-router';
import Icon from '@/shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import { interpolate } from '@/shared/i18n/interpolate';
import { displayLocale } from '@/shared/i18n/locale';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { momentLabel } from '@/shared/utils/momentLabel';
import type { Group } from '@/types';
import JoinGroupButton from '../membership/JoinGroupButton';

const ROOT = window.IARF_Settings?.app_root || '/network';

export type GroupsViewMode = 'grid' | 'list';

export interface DirectoryGroup extends Group {
    date_created?: string;
}

interface GroupCardProps {
    group: DirectoryGroup;
    viewMode?: GroupsViewMode;
}

/**
 * "3 days ago" for the server's last activity. The server sends GMT wall-clock time without a zone,
 * so the time is read as UTC; nothing is shown for a group with no activity.
 */
const activitySince = (gmt?: string | null): string => {
    if (!gmt) return '';
    const iso = /(?:Z|[+-]\d{2}:?\d{2})$/.test(gmt) ? gmt : `${gmt}Z`;
    const time = new Date(iso);
    return Number.isNaN(time.getTime()) ? '' : momentLabel(time);
};

const groupStatusLabel = (value: string): string => {
    switch (value) {
        case 'public':
            return _x('public', 'group visibility', 'iarf-network');
        case 'private':
            return _x('private', 'group visibility', 'iarf-network');
        case 'hidden':
            return _x('hidden', 'group visibility', 'iarf-network');
        default:
            return value;
    }
};

/** A group in the directory, as a card or as a row. */
export default function GroupCard({ group, viewMode = 'grid' }: GroupCardProps) {
    const [isOverlayVisible, setIsOverlayVisible] = useState(false);
    const activity = activitySince(group.last_activity_gmt);

    const toggleOverlay = () => setIsOverlayVisible((visible) => !visible);
    const descriptionId = `group-about-${group.id}`;

    const isPrivate = group.status === 'private' || group.status === 'hidden';
    // FIX: Defensive Coding here
    const status = group.user_status || { is_member: false, is_pending: false };
    const parentGroups = group.parent_groups?.length
        ? group.parent_groups
        : group.parent_group
          ? [group.parent_group]
          : [];

    // --- FORMATTING ---
    // FIX: Defensive date check
    const createdDate = group.date_created
        ? new Date(group.date_created).toLocaleDateString(displayLocale(), {
              month: 'short',
              year: 'numeric',
          })
        : __('Unknown', 'iarf-network');

    if (viewMode === 'list') {
        return (
            <div className="p-3 sm:p-4 flex flex-col sm:flex-row sm:items-center gap-3 sm:gap-4 hover:bg-gray-50 transition-colors group/row bg-white border border-gray-100 rounded-lg shadow-sm mb-2">
                <div className="flex items-center gap-3 sm:gap-4 flex-1 min-w-0 w-full">
                    {/* Avatar */}
                    <Link to={`${ROOT}/groups/${group.slug}`} className="flex-shrink-0">
                        {group.avatar_urls?.thumb || group.avatar_urls?.full ? (
                            <img
                                loading="lazy"
                                decoding="async"
                                src={group.avatar_urls.thumb || group.avatar_urls.full}
                                srcSet={
                                    group.avatar_urls.thumb && group.avatar_urls.full
                                        ? `${group.avatar_urls.thumb} 1x, ${group.avatar_urls.full} 2x`
                                        : undefined
                                }
                                alt=""
                                className="w-10 h-10 sm:w-12 sm:h-12 rounded-lg object-cover border border-gray-200"
                            />
                        ) : (
                            <div
                                className={`w-10 h-10 sm:w-12 sm:h-12 rounded-lg flex items-center justify-center text-lg sm:text-xl border border-gray-200 ${isPrivate ? 'bg-gray-100 text-gray-600' : 'bg-blue-50 text-blue-500'}`}
                            >
                                <Icon name={isPrivate ? 'lock' : 'users'} />
                            </div>
                        )}
                    </Link>

                    {/* Content */}
                    <div className="flex-1 min-w-0">
                        <div className="flex items-center gap-2 mb-0.5 sm:mb-1">
                            <Link
                                to={`${ROOT}/groups/${group.slug}`}
                                className="font-bold text-gray-900 hover:text-primary truncate text-sm sm:text-base"
                            >
                                <SafeHtml html={group.name} policy="inline" />
                            </Link>
                            {isPrivate && (
                                <Icon
                                    name="lock"
                                    className="text-[10px] sm:text-xs text-gray-400"
                                    aria-label={__('Private', 'iarf-network')}
                                />
                            )}
                        </div>
                        <div className="flex flex-wrap items-center gap-x-2 sm:gap-x-3 gap-y-1 text-xs  text-gray-500">
                            <span>
                                {sprintf(
                                    _n(
                                        '%d Member',
                                        '%d Members',
                                        group.total_member_count || 0,
                                        'iarf-network',
                                    ),
                                    group.total_member_count || 0,
                                )}
                            </span>
                            {activity && (
                                <>
                                    <span className="hidden sm:inline">•</span>
                                    <span className="hidden sm:inline">
                                        {sprintf(
                                            /* translators: %s: how long ago the group was last active, such as "3 days ago". */
                                            __('Active %s', 'iarf-network'),
                                            activity,
                                        )}
                                    </span>
                                </>
                            )}
                            {group.group_types_display
                                ?.filter((t) => t.toLowerCase() !== 'subgroup')
                                .map((t) => (
                                    <React.Fragment key={t}>
                                        <span>•</span>
                                        <span>{t}</span>
                                    </React.Fragment>
                                ))}
                            {parentGroups.map((parent) => (
                                <React.Fragment key={parent.id}>
                                    <span>•</span>
                                    <Link
                                        to={`${ROOT}/groups/${parent.slug}`}
                                        title={sprintf(
                                            /* translators: %s: parent group name. */
                                            __('Parent group: %s', 'iarf-network'),
                                            parent.name,
                                        )}
                                        className="inline-flex min-w-0 max-w-full items-center gap-1 text-violet-600 hover:text-violet-800"
                                    >
                                        <Icon name="sitemap" className="text-[9px] shrink-0" />
                                        <span className="min-w-0 truncate">
                                            {sprintf(
                                                /* translators: %s: parent group name. */
                                                __('Parent / %s', 'iarf-network'),
                                                parent.name,
                                            )}
                                        </span>
                                    </Link>
                                </React.Fragment>
                            ))}
                        </div>
                    </div>
                </div>

                {!status.is_member && (
                    <div className="flex-shrink-0">
                        <JoinGroupButton group={group} size="sm" />
                    </div>
                )}
            </div>
        );
    }

    return (
        <div className="group/card bg-white border border-border rounded-base hover:shadow-xl transition-all duration-300 relative overflow-hidden flex flex-col h-full">
            <div className="p-6 flex flex-col items-center flex-grow z-10">
                {/* Avatar Area */}
                <div className="mb-5 relative transform group-hover/card:scale-105 transition-transform duration-300">
                    {group.avatar_urls?.full ? (
                        <img
                            loading="lazy"
                            decoding="async"
                            src={group.avatar_urls.full}
                            alt={sprintf(
                                /* translators: %s: group name. */
                                __('%s avatar', 'iarf-network'),
                                group.name,
                            )}
                            className="w-24 h-24 rounded-full mx-auto object-cover border-4 border-white shadow-md bg-white"
                        />
                    ) : (
                        <div
                            className={`w-24 h-24 rounded-full mx-auto flex items-center justify-center text-4xl border-4 border-white shadow-md ${isPrivate ? 'bg-gray-100 text-gray-600' : 'bg-blue-50 text-blue-500'}`}
                        >
                            <Icon name={isPrivate ? 'lock' : 'users'} />
                        </div>
                    )}
                </div>

                {/* Title */}
                <Link to={`${ROOT}/groups/${group.slug}`} className="text-center block mb-3">
                    <SafeHtml
                        as="h3"
                        className="font-heading font-bold text-xl text-primary group-hover/card:text-primary-dark transition-colors leading-tight"
                        html={group.name}
                        policy="inline"
                    />
                </Link>

                {/* Metadata Badges */}
                <div className="flex justify-center gap-2 mb-4 flex-wrap">
                    <span
                        className={`inline-flex items-center gap-1.5 px-3 py-1 text-xs font-bold uppercase tracking-wider rounded-full ${isPrivate ? 'bg-red-50 text-red-600 border border-red-100' : 'bg-emerald-50 text-emerald-600 border border-emerald-100'}`}
                    >
                        <Icon name={isPrivate ? 'lock' : 'globe-americas'} />
                        {groupStatusLabel(group.status)}
                    </span>
                    {group.group_types_display
                        ?.filter((t) => t.toLowerCase() !== 'subgroup')
                        .map((t) => (
                            <span
                                key={t}
                                className="inline-flex items-center gap-1.5 px-3 py-1 text-xs font-bold uppercase tracking-wider rounded-full bg-blue-50 text-blue-600 border border-blue-100"
                            >
                                <Icon name="tag" /> {t}
                            </span>
                        ))}
                    {parentGroups.map((parent) => (
                        <Link
                            key={parent.id}
                            to={`${ROOT}/groups/${parent.slug}`}
                            title={sprintf(
                                /* translators: %s: parent group name. */
                                __('Parent group: %s', 'iarf-network'),
                                parent.name,
                            )}
                            className="inline-flex max-w-full min-w-0 items-center gap-1.5 px-3 py-1 text-xs font-bold uppercase tracking-wider rounded-full bg-blue-50 text-blue-600 border border-blue-100 hover:bg-blue-100 whitespace-nowrap"
                        >
                            <Icon name="sitemap" className="shrink-0" />{' '}
                            {interpolate(
                                sprintf(
                                    /* translators: %s: parent group name. */
                                    __('Parent <name>/ %s</name>', 'iarf-network'),
                                    parent.name,
                                ),
                                {
                                    name: (
                                        <span className="min-w-0 truncate normal-case tracking-normal font-medium" />
                                    ),
                                },
                            )}
                        </Link>
                    ))}
                    <span className="inline-flex items-center gap-1.5 px-3 py-1 text-xs font-bold uppercase tracking-wider rounded-full bg-slate-100 text-slate-600 border border-slate-200">
                        <Icon name="users" />
                        {group.total_member_count}
                    </span>
                </div>

                {/* Short Activity/Date Info */}
                <div className="text-xs text-muted mt-auto pt-2">
                    {activity &&
                        sprintf(
                            /* translators: %s: how long ago the group was last active, such as "3 days ago". */
                            __('Active %s', 'iarf-network'),
                            activity,
                        )}
                </div>
            </div>

            {/* Footer Actions */}
            <div className="p-4 bg-gray-50/80 border-t border-border flex items-center gap-3 z-10">
                <button
                    type="button"
                    onClick={toggleOverlay}
                    className="w-10 h-10 flex items-center justify-center rounded-full text-muted hover:text-primary hover:bg-white hover:shadow-sm border border-transparent hover:border-border transition-all"
                    aria-label={sprintf(
                        /* translators: %s: group name. */
                        __('About %s', 'iarf-network'),
                        group.name,
                    )}
                    aria-expanded={isOverlayVisible}
                    aria-controls={descriptionId}
                    title={__('About Group', 'iarf-network')}
                >
                    <Icon name="info" className="text-lg" />
                </button>

                {status.is_member ? (
                    <Link
                        to={`${ROOT}/groups/${group.slug}`}
                        className="iarf-ui-button iarf-ui-button--default iarf-ui-button--md flex-1"
                    >
                        {__('View Group', 'iarf-network')}
                    </Link>
                ) : (
                    <JoinGroupButton group={group} className="flex-1" />
                )}
            </div>

            {/* Description Overlay */}
            <div
                id={descriptionId}
                inert={!isOverlayVisible}
                className={`absolute inset-0 bg-white/98 backdrop-blur-md z-20 flex flex-col transition-transform duration-300 ease-out ${isOverlayVisible ? 'translate-y-0' : 'translate-y-full'}`}
            >
                <div className="p-6 border-b border-border flex justify-between items-center bg-gray-50/50">
                    <h4 className="font-heading font-bold text-primary text-lg">
                        {__('About Group', 'iarf-network')}
                    </h4>
                    <button
                        type="button"
                        onClick={toggleOverlay}
                        aria-label={__('Close', 'iarf-network')}
                        className="text-muted hover:text-red-500 w-8 h-8 flex items-center justify-center rounded-full hover:bg-red-50 transition-colors"
                    >
                        <Icon name="times" className="text-lg" />
                    </button>
                </div>

                <div className="p-6 flex-grow overflow-y-auto custom-scrollbar">
                    <SafeHtml
                        as="div"
                        className="prose prose-sm prose-slate max-w-none break-words"
                        html={
                            (typeof group.description === 'string'
                                ? group.description
                                : group.description?.rendered) ||
                            `<p class="italic text-muted">${__('No description available.', 'iarf-network')}</p>`
                        }
                    />
                </div>

                <div className="p-4 border-t border-border bg-gray-50 text-xs text-muted flex justify-between items-center">
                    <span>
                        {interpolate(
                            sprintf(
                                /* translators: %s: the date the group was created. */
                                __('Created <date>%s</date>', 'iarf-network'),
                                createdDate,
                            ),
                            { date: <strong /> },
                        )}
                    </span>
                    {status.is_member && (
                        <span className="inline-flex items-center gap-1 text-emerald-600 font-bold bg-emerald-50 px-2 py-1 rounded-md border border-emerald-100">
                            <Icon name="check-circle" /> {__('Member', 'iarf-network')}
                        </span>
                    )}
                </div>
            </div>
        </div>
    );
}
