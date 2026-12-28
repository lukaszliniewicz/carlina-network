import { useRef, useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { createCourseTranslationInvitation, revokeCourseTranslationInvitation } from '@/api';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __ } from '@/shared/i18n/wordpress';

const createInvitationIdempotencyKey = () => {
    if (typeof globalThis.crypto?.getRandomValues !== 'function') {
        throw new Error(
            __('Secure invitation retry-key generation is unavailable.', 'iarf-network'),
        );
    }
    const bytes = new Uint8Array(32);
    globalThis.crypto.getRandomValues(bytes);
    return btoa(String.fromCharCode(...bytes))
        .replaceAll('+', '-')
        .replaceAll('/', '_')
        .replaceAll('=', '');
};

type CopyableInvitation = { link: string; language: string; id: number };
type InvitationSession = {
    courseId: number;
    identity: object;
    copyable: CopyableInvitation | null;
    manual: boolean;
};
const newSession = (courseId: number): InvitationSession => ({
    courseId,
    identity: {},
    copyable: null,
    manual: false,
});

/** Invitation bearers live only in the current mounted course session. */
export function useTranslationInvitations(courseId: number, courseUrl: string) {
    const queryClient = useQueryClient();
    const [session, setSession] = useState(() => newSession(courseId));
    const requestRef = useRef<{
        identity: object;
        signature: string;
        idempotencyKey: string;
    } | null>(null);

    // A new identity also fences late results after leaving and returning to a course.
    if (session.courseId !== courseId) setSession(newSession(courseId));

    const updateInvitation = (
        identity: object,
        copyable: CopyableInvitation | null,
        manual = false,
        previous?: CopyableInvitation | null,
    ) =>
        setSession((current) =>
            current.identity === identity &&
            (previous === undefined || current.copyable === previous)
                ? { ...current, copyable, manual }
                : current,
        );

    const createMutation = useMutation({
        mutationFn: (operation: {
            courseId: number;
            courseUrl: string;
            identity: object;
            language: string;
            expiresInHours: number;
            sourceSubtitles: boolean;
            recipientUserId: number;
            accessUntil: string;
            idempotencyKey: string;
        }) =>
            createCourseTranslationInvitation(
                operation.courseId,
                {
                    language: operation.language,
                    expires_in_hours: operation.expiresInHours,
                    recipient_user_id: operation.recipientUserId,
                    ...(operation.accessUntil ? { access_until: operation.accessUntil } : {}),
                    capabilities: operation.sourceSubtitles ? ['source_subtitles'] : [],
                },
                operation.idempotencyKey,
            ),
        onSuccess: (response, operation) => {
            const link = new URL(operation.courseUrl, window.location.origin);
            link.hash = `translator-invite=${response.token}`;
            updateInvitation(operation.identity, {
                link: link.toString(),
                language: response.invite.language,
                id: response.invite.id,
            });
            if (requestRef.current?.idempotencyKey === operation.idempotencyKey) {
                requestRef.current = null;
            }
            queryClient.invalidateQueries({
                queryKey: ['lms-course-translation-invitations', operation.courseId],
            });
            toast.success(
                response.idempotent
                    ? __(
                          'Invitation link recovered. Copy it now; it will not be shown again.',
                          'iarf-network',
                      )
                    : __(
                          'Invitation created. Copy its link now; it will not be shown again.',
                          'iarf-network',
                      ),
            );
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Could not create the translator invitation.', 'iarf-network'),
                ),
            ),
    });

    const revokeMutation = useMutation({
        mutationFn: (operation: { courseId: number; invitationId: number; identity: object }) =>
            revokeCourseTranslationInvitation(operation.courseId, operation.invitationId),
        onSuccess: (_response, operation) => {
            setSession((current) =>
                current.identity === operation.identity &&
                current.copyable?.id === operation.invitationId
                    ? { ...current, copyable: null, manual: false }
                    : current,
            );
            queryClient.invalidateQueries({
                queryKey: ['lms-course-translation-invitations', operation.courseId],
            });
            queryClient.invalidateQueries({ queryKey: ['lms-course', String(operation.courseId)] });
            toast.success(
                __(
                    'Translator invitation revoked. Any grant from it is inactive immediately.',
                    'iarf-network',
                ),
            );
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Could not revoke the translator invitation.', 'iarf-network'),
                ),
            ),
    });

    const createInvitation = (
        language: string,
        expiresInHours: number,
        sourceSubtitles: boolean,
        recipientUserId: number,
        accessUntil = '',
    ) => {
        try {
            const signature = [
                language,
                expiresInHours,
                sourceSubtitles,
                recipientUserId,
                accessUntil,
            ].join('|');
            const retry = requestRef.current;
            const idempotencyKey =
                retry?.identity === session.identity && retry.signature === signature
                    ? retry.idempotencyKey
                    : createInvitationIdempotencyKey();
            requestRef.current = { identity: session.identity, signature, idempotencyKey };
            createMutation.mutate({
                courseId,
                courseUrl,
                identity: session.identity,
                language,
                expiresInHours,
                sourceSubtitles,
                recipientUserId,
                accessUntil,
                idempotencyKey,
            });
        } catch (error) {
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Could not create a secure invitation retry key.', 'iarf-network'),
                ),
            );
        }
    };

    const copyInvitationLink = async () => {
        const invitation = session.copyable;
        const identity = session.identity;
        const showManualCopy = () => updateInvitation(identity, invitation, true, invitation);
        if (!invitation || !navigator.clipboard?.writeText) {
            showManualCopy();
            toast.warning(
                __(
                    'Clipboard access is unavailable. Select and copy the invitation link below.',
                    'iarf-network',
                ),
            );
            return;
        }
        try {
            await navigator.clipboard.writeText(invitation.link);
            updateInvitation(identity, null, false, invitation);
            toast.success(__('Translator invitation link copied.', 'iarf-network'));
        } catch (error) {
            showManualCopy();
            toast.warning(
                getApiErrorMessage(
                    error,
                    __('Copy the invitation link manually below.', 'iarf-network'),
                ),
            );
        }
    };

    return {
        copyableInvitation: session.copyable,
        manualInvitationCopy: session.manual,
        isCreatingInvitation: createMutation.isPending,
        isRevokingInvitation: revokeMutation.isPending,
        createInvitation,
        revokeInvitation: (invitationId: number) =>
            revokeMutation.mutate({ courseId, invitationId, identity: session.identity }),
        copyInvitationLink,
        discardInvitation: () => updateInvitation(session.identity, null),
    };
}
