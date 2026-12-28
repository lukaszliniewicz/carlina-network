import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useNavigate } from 'react-router';
import api, { acceptFriend, addFriend, dropFriendRequest, removeFriend } from '@/api';
import type { MemberProfile } from '@/api';
import Button from '@/shared/components/ui/Button';
import { refreshFriendships } from '../friends/friendships';
import useReport, { mayReport } from '@/features/reports/useReport';
import { confirmDialog, toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';

const ROOT = window.IARF_Settings?.app_root || '/network';

/** Every step of a friendship, and the buttons that take the next. */
function FriendButton({ member }: { member: MemberProfile }) {
    const queryClient = useQueryClient();
    const change = useMutation({
        mutationFn: (request: (id: number) => Promise<unknown>) => request(member.id),
        onSuccess: () => refreshFriendships(queryClient),
        onError: (error: unknown, request) => {
            // Perhaps the other person has answered or withdrawn in the meantime.
            void refreshFriendships(queryClient);
            toast.error(
                getApiErrorMessage(
                    error,
                    request === addFriend
                        ? __('Could not send request.', 'iarf-network')
                        : __(
                              'This friendship could not be changed. Please try again.',
                              'iarf-network',
                          ),
                ),
            );
        },
    });

    const removeAfterAsking = async () => {
        const confirmed = await confirmDialog({
            message: __('Remove this friend?', 'iarf-network'),
            confirmLabel: __('Remove', 'iarf-network'),
            tone: 'danger',
        });
        if (confirmed) change.mutate(removeFriend);
    };

    switch (member.friendship_status) {
        case 'not_friends':
            return (
                <Button
                    icon="user-plus"
                    label={
                        change.isPending
                            ? __('Adding...', 'iarf-network')
                            : __('Add Friend', 'iarf-network')
                    }
                    disabled={change.isPending}
                    onClick={() => change.mutate(addFriend)}
                />
            );
        case 'pending':
            return (
                <Button
                    icon="clock"
                    label={__('Cancel request', 'iarf-network')}
                    disabled={change.isPending}
                    onClick={() => change.mutate(dropFriendRequest)}
                />
            );
        case 'awaiting_response':
            return (
                <>
                    <Button
                        variant="primary"
                        icon="check"
                        label={
                            change.isPending && change.variables === acceptFriend
                                ? __('Accepting...', 'iarf-network')
                                : __('Accept friend request', 'iarf-network')
                        }
                        disabled={change.isPending}
                        onClick={() => change.mutate(acceptFriend)}
                    />
                    <Button
                        label={__('Decline', 'iarf-network')}
                        aria-label={__('Decline friend request', 'iarf-network')}
                        disabled={change.isPending}
                        onClick={() => change.mutate(dropFriendRequest)}
                    />
                </>
            );
        case 'is_friend':
            return (
                <Button
                    icon="user-check"
                    label={__('Friends', 'iarf-network')}
                    aria-haspopup="dialog"
                    title={__('Unfriend', 'iarf-network')}
                    disabled={change.isPending}
                    onClick={removeAfterAsking}
                />
            );
        default:
            return null;
    }
}

interface ProfileActionsProps {
    member: MemberProfile;
    isOwnProfile: boolean;
    canEditProfile: boolean;
    onPreview?: () => void;
}

export default function ProfileActions({
    member,
    isOwnProfile,
    canEditProfile,
    onPreview,
}: ProfileActionsProps) {
    const navigate = useNavigate();
    const { startReport, reportDialog } = useReport({ type: 'member', id: Number(member.id) });

    const openMessages = async () => {
        try {
            const { data } = await api.get<{ thread_id?: number }>(
                `iarf/v1/messages/thread-with/${member.id}`,
            );
            navigate(
                data.thread_id
                    ? `${ROOT}/messages?thread_id=${data.thread_id}`
                    : `${ROOT}/messages?new_to=${member.id}`,
            );
        } catch (error) {
            console.error('Error checking threads', error);
            navigate(`${ROOT}/messages`);
        }
    };

    return (
        <div className="profile-actions">
            {!isOwnProfile && (
                <>
                    <Button
                        variant={
                            member.friendship_status === 'awaiting_response' ? 'default' : 'primary'
                        }
                        icon="envelope"
                        label={__('Message', 'iarf-network')}
                        onClick={openMessages}
                    />
                    <FriendButton member={member} />
                </>
            )}
            {canEditProfile && (
                <Button
                    variant={isOwnProfile ? 'primary' : 'default'}
                    label={__('Edit Profile', 'iarf-network')}
                    onClick={() => navigate(`${ROOT}/members/${member.slug}?edit=1`)}
                />
            )}
            {onPreview && (
                <Button
                    icon="eye"
                    label={__('See what others see', 'iarf-network')}
                    onClick={onPreview}
                />
            )}
            {!isOwnProfile && mayReport(Number(member.id)) && (
                <Button
                    variant="ghost"
                    icon="flag"
                    label={__('Report', 'iarf-network')}
                    title={__('Report this member', 'iarf-network')}
                    onClick={startReport}
                />
            )}
            {reportDialog}
        </div>
    );
}
