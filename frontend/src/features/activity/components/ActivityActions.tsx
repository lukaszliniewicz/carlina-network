import { __ } from '@/shared/i18n/wordpress';
import React from 'react';
import ActivityActionButton from './ActivityActionButton';
import { Button, joinClasses } from '@/shared/components/ui';
import { confirmDialog } from '@/shared/feedback';
import useReport, { mayReport } from '@/features/reports/useReport';
import type { Activity } from '@/types';
import type { IconName } from '@/shared/components/Icon';
import useMenuButton from '@/shared/components/ui/useMenuButton';

interface PendingAction {
    mutate: () => void;
    isPending: boolean;
}

interface ActivityActionsProps {
    item: Activity;
    isLiked: boolean;
    isSubscribed: boolean;
    isPinned: boolean;
    canEditMeta: boolean;
    canPin: boolean;
    canDelete: boolean;
    canMove: boolean;
    canShare: boolean;
    commentCount: number;
    level: number;
    onLike: () => void;
    subscribeMutation: PendingAction;
    pinMutation: PendingAction;
    notifyAllMutation: PendingAction;
    deleteMutation: Pick<PendingAction, 'mutate'>;
    handleReplyClick: () => void;
    handleCopyLink: () => void;
    handleEditClick: () => void | Promise<void>;
    onShareClick: () => void;
    setIsMoving: React.Dispatch<React.SetStateAction<boolean>>;
    isMoving: boolean;
    /** Hides Reply and Like for a course reader who may not take part. */
    readOnly?: boolean;
}

interface AdminAction {
    icon: IconName;
    label: string;
    onClick: () => void | Promise<void>;
    disabled?: boolean;
    variant: 'default' | 'warning' | 'danger';
    title: string;
    /** Set on an action that switches something on or off, so that its state is announced. */
    checked?: boolean;
}

export default function ActivityActions({
    item,
    isLiked,
    isSubscribed,
    isPinned,
    canEditMeta,
    canPin,
    canDelete,
    canMove,
    canShare,
    commentCount,
    level,
    onLike,
    subscribeMutation,
    pinMutation,
    notifyAllMutation,
    deleteMutation,
    handleReplyClick,
    handleCopyLink,
    handleEditClick,
    onShareClick,
    setIsMoving,
    isMoving,
    readOnly = false,
}: ActivityActionsProps) {
    const adminMenu = useMenuButton();
    const { startReport, reportDialog } = useReport({
        type: 'post',
        id: item.id,
        inGroup: item.component === 'groups',
    });

    const candidateAdminActions: Array<AdminAction | false> = [
        canPin && {
            icon: isPinned ? 'pin-off' : 'pin',
            label: isPinned ? __('Unpin', 'iarf-network') : __('Pin', 'iarf-network'),
            onClick: () => pinMutation.mutate(),
            disabled: pinMutation.isPending,
            variant: isPinned ? 'warning' : 'default',
            checked: isPinned,
            title: isPinned ? __('Unpin', 'iarf-network') : __('Pin to Top', 'iarf-network'),
        },
        canPin &&
            level === 0 &&
            item.component === 'groups' && {
                icon: 'bullhorn',
                label: __('Notify All', 'iarf-network'),
                onClick: () => notifyAllMutation.mutate(),
                disabled: notifyAllMutation.isPending,
                variant: item.is_notify_all ? 'warning' : 'default',
                checked: Boolean(item.is_notify_all),
                title: item.is_notify_all
                    ? __('Disable Notify All', 'iarf-network')
                    : __('Notify All Group Members of Replies', 'iarf-network'),
            },
        canDelete && {
            icon: 'trash',
            label: __('Delete', 'iarf-network'),
            onClick: async () => {
                if (
                    await confirmDialog({
                        message: __('Delete this post?', 'iarf-network'),
                        confirmLabel: __('Delete post', 'iarf-network'),
                        tone: 'danger',
                    })
                )
                    deleteMutation.mutate();
            },
            variant: 'danger',
            title: __('Delete post', 'iarf-network'),
        },
        canMove &&
            level === 0 && {
                icon: 'code-merge',
                label: isMoving ? __('Cancel Move', 'iarf-network') : __('Move', 'iarf-network'),
                onClick: () => setIsMoving(!isMoving),
                variant: 'default',
                title: __('Move / Flatten', 'iarf-network'),
            },
        mayReport(Number(item.user_id)) && {
            icon: 'flag',
            label: __('Report', 'iarf-network'),
            onClick: startReport,
            variant: 'default',
            title: __('Report this post', 'iarf-network'),
        },
    ];
    const adminActions = candidateAdminActions.filter((action): action is AdminAction =>
        Boolean(action),
    );

    const favoriteCount = item.favorite_count ?? 0;

    return (
        <div className="activity-action-bar">
            {!readOnly && (
                <>
                    <ActivityActionButton
                        icon="comment"
                        label={
                            commentCount > 0
                                ? __('Replies', 'iarf-network')
                                : __('Reply', 'iarf-network')
                        }
                        count={commentCount > 0 ? commentCount : undefined}
                        onClick={handleReplyClick}
                    />

                    <ActivityActionButton
                        icon={isLiked ? 'heart' : 'thumbs-up'}
                        label={isLiked ? __('Liked', 'iarf-network') : __('Like', 'iarf-network')}
                        count={favoriteCount > 0 ? favoriteCount : undefined}
                        onClick={onLike}
                        variant={isLiked ? 'liked' : 'default'}
                        aria-pressed={isLiked}
                        title={isLiked ? __('Unlike', 'iarf-network') : __('Like', 'iarf-network')}
                    />
                </>
            )}

            {canShare && (
                <ActivityActionButton
                    icon="retweet"
                    label={__('Share', 'iarf-network')}
                    onClick={onShareClick}
                    title={__('Share this post', 'iarf-network')}
                />
            )}

            <ActivityActionButton
                icon={isSubscribed ? 'bell' : 'bell-slash'}
                label={
                    isSubscribed ? __('Following', 'iarf-network') : __('Follow', 'iarf-network')
                }
                onClick={() => subscribeMutation.mutate()}
                disabled={subscribeMutation.isPending}
                variant={isSubscribed ? 'selected' : 'default'}
                title={
                    isSubscribed
                        ? __('Turn off notifications for this post', 'iarf-network')
                        : __('Get notified about replies', 'iarf-network')
                }
            />

            <ActivityActionButton
                icon="link"
                label={__('Copy', 'iarf-network')}
                onClick={handleCopyLink}
                title={__('Copy link', 'iarf-network')}
            />

            {canEditMeta && (
                <ActivityActionButton
                    icon="pen"
                    label={__('Edit', 'iarf-network')}
                    onClick={handleEditClick}
                />
            )}

            {adminActions.length > 0 && (
                <div className="activity-action-menu-wrapper">
                    <ActivityActionButton
                        {...adminMenu.button}
                        icon="ellipsis-vertical"
                        title={__('More post actions', 'iarf-network')}
                        aria-label={__('More post actions', 'iarf-network')}
                    />
                    {adminMenu.isOpen && (
                        <div
                            {...adminMenu.list}
                            aria-label={__('More post actions', 'iarf-network')}
                            className="iarf-ui-menu activity-action-menu"
                        >
                            {adminActions.map((action) => (
                                <Button
                                    key={`${action.icon}-${action.label}`}
                                    type="button"
                                    role={
                                        action.checked === undefined
                                            ? 'menuitem'
                                            : 'menuitemcheckbox'
                                    }
                                    aria-checked={action.checked}
                                    icon={action.icon}
                                    label={action.label}
                                    size="sm"
                                    variant={
                                        action.variant === 'danger'
                                            ? 'danger'
                                            : action.variant === 'warning'
                                              ? 'warning'
                                              : 'ghost'
                                    }
                                    iconClassName="activity-action-menu-icon"
                                    onClick={adminMenu.choose(() => void action.onClick())}
                                    disabled={action.disabled}
                                    title={action.title}
                                    className={joinClasses(
                                        'iarf-ui-menu-item activity-action-menu-item',
                                        action.variant === 'warning' &&
                                            'activity-action-menu-item--warning',
                                        action.variant === 'danger' &&
                                            'activity-action-menu-item--danger',
                                    )}
                                />
                            ))}
                        </div>
                    )}
                </div>
            )}
            {reportDialog}
        </div>
    );
}
