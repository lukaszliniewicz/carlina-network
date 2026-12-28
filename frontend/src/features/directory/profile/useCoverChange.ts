import { useMutation, useQueryClient } from '@tanstack/react-query';
import type { MemberCover, MemberProfile } from '@/api';
import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';

/**
 * Runs a request that answers with the member's new cover, and shows that cover at once. A failure
 * goes to `showError`: a toast, unless the caller is a window that shows it inside itself.
 */
export function useCoverChange<Input = void>(
    member: MemberProfile,
    change: (input: Input) => Promise<MemberCover | null>,
    onDone?: () => void,
    showError: (message: string) => void = (message) => toast.error(message),
) {
    const queryClient = useQueryClient();
    return useMutation({
        mutationFn: (input: Input) => change(input),
        onSuccess: (cover) => {
            queryClient.setQueryData<MemberProfile>(
                ['member', member.slug],
                (current) => current && { ...current, cover },
            );
            onDone?.();
        },
        onError: (error: unknown) =>
            showError(
                getApiErrorMessage(error, __('Your cover could not be saved.', 'iarf-network')),
            ),
    });
}
