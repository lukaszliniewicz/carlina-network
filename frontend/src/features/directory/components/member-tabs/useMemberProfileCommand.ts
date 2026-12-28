import { useLayoutEffect, useRef } from 'react';
import axios from 'axios';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
    updateMemberProfile,
    type MemberProfile,
    type MemberProfileFields,
    type MemberProfileCatalogueTokens,
    type MemberProfileVisibility,
} from '@/api';
import { __ } from '@/shared/i18n/wordpress';
import { toast } from '@/shared/feedback';
import { getCodedErrorMessage } from '@/shared/utils/errors';
import { profileRequestSentences } from '../../fields/profileErrorMessages';
import { profileFieldErrors } from './profileFieldErrors';

type Save = {
    id: number;
    slug: string;
    fields: MemberProfileFields;
    tokens?: MemberProfileCatalogueTokens;
    visibility?: MemberProfileVisibility;
};
type ProfileError = {
    code?: string;
    data?: { errors?: Record<string, unknown>; codes?: Record<string, unknown> };
};

export function useMemberProfileCommand(member: MemberProfile, onSaved: () => void) {
    const client = useQueryClient();
    const liveRef = useRef(false);
    const pendingRef = useRef(false);
    useLayoutEffect(() => {
        liveRef.current = true;
        return () => {
            liveRef.current = false;
        };
    }, []);
    const mutation = useMutation({
        mutationFn: ({ id, fields, tokens, visibility }: Save) =>
            updateMemberProfile(id, fields, tokens, visibility),
        onSuccess: (result, target) => {
            void client.invalidateQueries({ queryKey: ['member', target.slug] });
            if (!liveRef.current) return;
            if (!result.success || result.errors.length > 0) {
                toast.error(
                    __(
                        'Some profile fields could not be saved. Your edits are still here.',
                        'iarf-network',
                    ),
                );
                return;
            }
            onSaved();
        },
        onError: (error: unknown) => {
            if (liveRef.current)
                toast.error(
                    getCodedErrorMessage(
                        error,
                        __('Failed to update profile.', 'iarf-network'),
                        profileRequestSentences(),
                    ),
                );
        },
        onSettled: () => {
            pendingRef.current = false;
        },
    });
    const payload = axios.isAxiosError<ProfileError>(mutation.error)
        ? mutation.error.response?.data
        : undefined;
    const fieldErrors = profileFieldErrors(
        payload?.data?.errors,
        mutation.isPending ? undefined : mutation.data,
        payload?.data?.codes,
    );
    return {
        isPending: mutation.isPending,
        isConflict: payload?.code === 'profile_values_conflict',
        fieldErrors,
        errorMessage: mutation.isPending
            ? null
            : mutation.error
              ? getCodedErrorMessage(
                    mutation.error,
                    __('Failed to update profile.', 'iarf-network'),
                    profileRequestSentences(),
                )
              : mutation.data?.success === false
                ? __(
                      'Some fields could not be saved. Your edits are still here; you can retry.',
                      'iarf-network',
                  )
                : null,
        canClose: () => liveRef.current && !pendingRef.current,
        submit: (
            fields: MemberProfileFields,
            tokens?: MemberProfileCatalogueTokens,
            visibility: MemberProfileVisibility = {},
        ) => {
            if (!liveRef.current || pendingRef.current) return;
            // Numeric RHF paths create sparse arrays. Send only registered field
            // IDs, rather than JSON null placeholders for their array gaps.
            const capturedFields = structuredClone(
                Object.fromEntries(
                    Object.entries(fields ?? {}).filter(([, value]) => value !== undefined),
                ),
            );
            const changesVisibility = Object.keys(visibility).length > 0;
            if (Object.keys(capturedFields).length === 0 && !changesVisibility) return;
            pendingRef.current = true;
            return mutation
                .mutateAsync({
                    id: member.id,
                    slug: member.slug,
                    fields: capturedFields,
                    tokens: tokens && structuredClone(tokens),
                    visibility: changesVisibility ? { ...visibility } : undefined,
                })
                .catch(() => undefined);
        },
    };
}
