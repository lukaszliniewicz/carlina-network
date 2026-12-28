import { useMutation, useQueryClient } from '@tanstack/react-query';
import { deleteAvatar, type MemberProfile } from '@/api';
import { IconButton } from '@/shared/components/ui';
import { confirmDialog } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';

export default function RemovePhoto({ member }: { member: MemberProfile }) {
    const queryClient = useQueryClient();
    const remove = useMutation({
        mutationFn: () => deleteAvatar(member.id),
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['member', member.slug] }),
    });
    const confirmRemoval = async () => {
        const confirmed = await confirmDialog({
            message: __(
                'Remove this profile photo? The initials will show instead.',
                'iarf-network',
            ),
            confirmLabel: __('Remove photo', 'iarf-network'),
            tone: 'danger',
        });
        if (confirmed) remove.mutate();
    };
    return (
        <IconButton
            className="profile-photo__remove"
            icon="trash"
            aria-label={__('Remove profile photo', 'iarf-network')}
            title={__('Remove profile photo', 'iarf-network')}
            disabled={remove.isPending}
            onClick={() => void confirmRemoval()}
        />
    );
}
