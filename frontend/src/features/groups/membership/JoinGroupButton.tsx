import { Button, type IarfButtonProps } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import type { Group } from '@/types';
import { useGroupMembership } from './useGroupMembership';

const states = () =>
    ({
        join: [__('Join Group', 'iarf-network'), __('Joining...', 'iarf-network')],
        request: [__('Request Access', 'iarf-network'), __('Requesting...', 'iarf-network')],
        accept: [__('Accept invitation', 'iarf-network'), __('Joining...', 'iarf-network')],
    }) as const;

interface JoinGroupButtonProps extends Pick<IarfButtonProps, 'size' | 'className'> {
    group: Group;
}

/** The way into a group for somebody who is not in it; nothing for a member. */
export default function JoinGroupButton({ group, size, className }: JoinGroupButtonProps) {
    const membership = useGroupMembership(group);
    const status = group.user_status;
    if (!Number(window.IARF_Settings?.user_id) || status?.is_member || status?.is_banned)
        return null;
    if (status?.is_pending && !status.is_invited)
        return (
            <Button
                disabled
                size={size}
                className={className}
                icon="clock"
                label={__('Awaiting approval', 'iarf-network')}
            />
        );
    const step = status?.is_invited ? 'accept' : group.status === 'public' ? 'join' : 'request';
    const [label, busyLabel] = states()[step];
    return (
        <Button
            variant="primary"
            size={size}
            className={className}
            disabled={membership.isPending}
            onClick={() => membership.mutate(step)}
            label={membership.isPending ? busyLabel : label}
        />
    );
}
