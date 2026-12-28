import { useNavigate } from 'react-router';
import { Button } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import type { Group } from '@/types';
import { useGroupMembership } from './useGroupMembership';

const ROOT = window.IARF_Settings?.app_root || '/network';

/** Leaving a group, or why that is done somewhere else. */
export default function LeaveGroup({ group }: { group: Group }) {
    const navigate = useNavigate();
    const membership = useGroupMembership(group);
    if (!group.user_status?.is_member) return null;

    if (group.user_status.is_inherited_member)
        return (
            <p className="text-xs text-gray-500">
                {__(
                    'You are a member through the parent group. To leave this one, leave the parent group.',
                    'iarf-network',
                )}
            </p>
        );

    const leave = async () => {
        const confirmed = await confirmDialog({
            title: sprintf(
                /* translators: %s: group name. */
                __('Leave %s?', 'iarf-network'),
                group.name,
            ),
            message:
                group.status === 'public'
                    ? __(
                          'You will stop getting its updates, and your invitations to its meetings will end. You can join again at any time.',
                          'iarf-network',
                      )
                    : __(
                          'You will no longer see its content, and your invitations to its meetings will end. To come back, you will need to be let in again.',
                          'iarf-network',
                      ),
            confirmLabel: __('Leave group', 'iarf-network'),
            tone: 'danger',
        });
        if (!confirmed) return;
        await membership.mutateAsync('leave').then(
            () => {
                toast.success(
                    sprintf(
                        /* translators: %s: group name. */
                        __('You have left %s.', 'iarf-network'),
                        group.name,
                    ),
                );
                void navigate(`${ROOT}/groups`);
            },
            () => undefined,
        );
    };

    return (
        <Button
            variant="ghost"
            size="sm"
            icon="sign-out-alt"
            disabled={membership.isPending}
            onClick={() => void leave()}
            label={__('Leave group', 'iarf-network')}
        />
    );
}
