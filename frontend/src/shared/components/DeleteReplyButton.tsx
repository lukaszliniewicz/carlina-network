import { useMutation, useQueryClient } from '@tanstack/react-query';
import api from '@/api';
import { confirmDialog, toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import Icon from './Icon';

export default function DeleteReplyButton({
    id,
    onDeleted,
}: {
    id: number;
    onDeleted?: () => void;
}) {
    const queries = useQueryClient();
    const mutation = useMutation({
        mutationFn: () => api.delete(`buddypress/v1/activity/${id}`),
        onSuccess: () => {
            void queries.invalidateQueries({
                predicate: (query) => /activity|thread|topic/.test(String(query.queryKey[0])),
            });
            onDeleted?.();
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(error, __('Could not delete this reply.', 'iarf-network')),
            ),
    });
    return (
        <button
            type="button"
            disabled={mutation.isPending}
            className="mt-3 inline-flex items-center gap-2 rounded px-2 py-1 text-xs font-semibold text-red-600 hover:bg-red-50 disabled:opacity-50"
            onClick={async () => {
                if (
                    await confirmDialog({
                        message: __('Delete this reply and its replies?', 'iarf-network'),
                        confirmLabel: __('Delete reply', 'iarf-network'),
                        tone: 'danger',
                    })
                )
                    mutation.mutate();
            }}
        >
            <Icon name="trash" />
            {mutation.isPending
                ? __('Deleting…', 'iarf-network')
                : __('Delete reply', 'iarf-network')}
        </button>
    );
}
