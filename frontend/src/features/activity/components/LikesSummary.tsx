import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import React, { useState, useId } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router';
import { getActivityLikes } from '@/api/activity';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '../../../shared/components/Icon';
import { HeaderRow, IconButton, LoadFailed } from '@/shared/components/ui';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import type { ActivityFavoriterPreview } from '@/types';
import useModalDialog from '@/shared/components/ui/useModalDialog';

interface LikesModalProps {
    activityId: number;
    onClose: () => void;
    root: string;
}

interface LikesSummaryProps {
    count?: number;
    preview?: ActivityFavoriterPreview[];
    activityId: number;
    className?: string;
}

const LikesModal = ({ activityId, onClose, root }: LikesModalProps) => {
    const likes = useQuery({
        queryKey: ['activity-likes', activityId],
        queryFn: () => getActivityLikes(activityId),
        staleTime: NETWORK_QUERY_STALE_TIME.live,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });
    const { data: users, isLoading } = likes;

    const titleId = useId();
    const dialog = useModalDialog(onClose);

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10060] bg-black/40 backdrop-blur-sm flex items-center justify-center p-4 iarf-modal-scope"
            >
                <div
                    {...dialog.frame}
                    aria-labelledby={titleId}
                    className="bg-white rounded-xl shadow-2xl w-full max-w-sm overflow-hidden flex flex-col max-h-[80vh]"
                >
                    <HeaderRow
                        size="sm"
                        className="px-5 py-4 border-b border-gray-100 bg-gray-50 shrink-0"
                        leading={<Icon name="heart" className="text-red-500" />}
                        actions={
                            <IconButton
                                onClick={onClose}
                                className="text-gray-500 hover:text-gray-600"
                                variant="ghost"
                                size="sm"
                                icon="times"
                                iconClassName="text-lg"
                                aria-label={__('Close likes', 'iarf-network')}
                            />
                        }
                    >
                        <h3 id={titleId} className="font-bold text-gray-800">
                            {__('Liked By', 'iarf-network')}
                        </h3>
                    </HeaderRow>
                    <div className="overflow-y-auto custom-scrollbar flex-1 p-2">
                        {likes.isLoadingError ? (
                            <LoadFailed query={likes} />
                        ) : isLoading ? (
                            <div className="p-8 text-center text-gray-500">
                                <Icon name="spinner" className="animate-spin text-2xl" />
                            </div>
                        ) : users?.length === 0 ? (
                            <div className="p-8 text-center text-gray-500">
                                {__('No likes found.', 'iarf-network')}
                            </div>
                        ) : (
                            users?.map((u) => (
                                <Link
                                    key={u.id}
                                    to={`${root}/members/${u.slug}`}
                                    onClick={onClose}
                                    className="flex items-center justify-between p-3 hover:bg-gray-50 rounded-lg group transition-colors no-underline"
                                >
                                    <div className="flex items-center gap-3 min-w-0 pr-2">
                                        {u.avatar ? (
                                            <img
                                                loading="lazy"
                                                decoding="async"
                                                src={u.avatar}
                                                className="w-10 h-10 rounded-full object-cover border border-gray-100 flex-shrink-0"
                                                alt=""
                                            />
                                        ) : (
                                            <div className="w-10 h-10 rounded-full bg-gray-200 flex items-center justify-center text-gray-600 flex-shrink-0">
                                                <Icon name="user" />
                                            </div>
                                        )}
                                        <div className="font-bold text-gray-800 text-sm truncate group-hover:text-primary">
                                            {u.name}
                                        </div>
                                    </div>
                                </Link>
                            ))
                        )}
                    </div>
                </div>
            </div>
        </ScopedPortal>
    );
};

export default function LikesSummary({
    count,
    preview = [],
    activityId,
    className = '',
}: LikesSummaryProps) {
    const [showModal, setShowModal] = useState(false);
    const ROOT = window.IARF_Settings?.app_root || '/network';
    const canViewIdentities =
        Boolean(window.IARF_Settings?.user_id) &&
        window.IARF_Settings?.approval_status === 'approved';
    const visiblePreview = canViewIdentities ? preview : [];

    if (!count || count === 0) return null;

    return (
        <>
            <button
                type="button"
                onClick={() => canViewIdentities && setShowModal(true)}
                disabled={!canViewIdentities}
                className={`flex items-center gap-2 text-xs text-gray-500 w-fit px-2 py-1 -ml-2 rounded-md transition-colors disabled:cursor-default ${canViewIdentities ? 'cursor-pointer hover:bg-gray-50' : ''} ${className}`}
                title={
                    canViewIdentities
                        ? __('View all likes', 'iarf-network')
                        : sprintf(
                              /* translators: %d: number of members who liked the post. */
                              _n('%d like', '%d likes', count, 'iarf-network'),
                              count,
                          )
                }
            >
                <div className="flex -space-x-1.5 overflow-hidden p-0.5">
                    <div className="w-4 h-4 rounded-full bg-red-50 border border-[var(--iarf-appearance-border)] flex items-center justify-center z-10 ring-1 ring-[var(--iarf-appearance-surface)] shadow-sm">
                        <Icon
                            name="heart"
                            fill="currentColor"
                            className="text-[8px] text-red-500"
                        />
                    </div>
                    {visiblePreview.map((u) => (
                        <img
                            loading="lazy"
                            decoding="async"
                            key={u.id}
                            src={u.avatar}
                            alt={u.name}
                            title={u.name}
                            className="w-4 h-4 rounded-full border border-[var(--iarf-appearance-border)] object-cover ring-1 ring-[var(--iarf-appearance-surface)] relative z-0 shadow-sm"
                        />
                    ))}
                </div>
                <div className="leading-none">
                    {(() => {
                        if (visiblePreview.length === 0) {
                            return <span className="font-bold text-gray-800">{count}</span>;
                        }
                        const first = visiblePreview[0];
                        if (count === 1) {
                            return <span className="font-bold text-gray-800">{first.name}</span>;
                        } else {
                            const others = count - 1;
                            return (
                                <>
                                    <span className="font-bold text-gray-800">{first.name}</span> +
                                    {others}
                                </>
                            );
                        }
                    })()}
                </div>
            </button>
            {canViewIdentities && showModal && (
                <LikesModal
                    activityId={activityId}
                    onClose={() => setShowModal(false)}
                    root={ROOT}
                />
            )}
        </>
    );
}
