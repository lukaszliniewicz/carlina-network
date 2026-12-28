import { useMutation, useQueryClient } from '@tanstack/react-query';
import { acceptGroupInvite, createGroupRequest, joinGroup, leaveGroup } from '@/api';
import { toast } from '@/shared/feedback';
import { GROUPS_CHANGED_EVENT } from '@/shared/hooks/useSidebarGroups';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import type { Group } from '@/types';

export type MembershipStep = 'join' | 'request' | 'accept' | 'leave';

const failures = (): Record<MembershipStep, string> => ({
    join: __('Failed to join group', 'iarf-network'),
    request: __('Failed to send request', 'iarf-network'),
    accept: __('Failed to accept invite', 'iarf-network'),
    leave: __('You could not leave the group.', 'iarf-network'),
});

/** Joining and leaving, wherever a group is shown. */
export function useGroupMembership(group: Pick<Group, 'id' | 'slug'>) {
    const queryClient = useQueryClient();
    return useMutation({
        mutationFn: async (step: MembershipStep) => {
            const userId = Number(window.IARF_Settings?.user_id || 0);
            if (step === 'accept') return acceptGroupInvite(group.id);
            if (step === 'request') return createGroupRequest(group.id, userId);
            return step === 'join' ? joinGroup(group.id, userId) : leaveGroup(group.id, userId);
        },
        onSuccess: () => {
            window.dispatchEvent(new Event(GROUPS_CHANGED_EVENT));
            return Promise.all(
                [
                    ['groups'],
                    ['group', group.slug],
                    ['group-invites'],
                    ['group-members', group.id],
                    ['member-groups'],
                ].map((queryKey) => queryClient.invalidateQueries({ queryKey })),
            );
        },
        onError: (error, step) => {
            toast.error(getApiErrorMessage(error, failures()[step]));
        },
    });
}
