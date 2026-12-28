import { useEffect, useRef, useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { transitionCourseLocalization, updateCourseLocalization } from '@/api';
import type { CourseLocalizationEntityType, CourseLocalizationStatus } from '@/types';
import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import {
    courseLanguagesQueryScope,
    courseLocalizationQueryScope,
    courseTranslationWorkspaceQueryScope,
} from '../../../query/courseQueryScopes';

type Input = {
    courseId: number;
    entityType: CourseLocalizationEntityType;
    entityId: number;
    language: string;
    contextKey: string;
    /** The current review note, owned by the text draft hook. */
    reviewNotes: string;
    prepareTransition: () => Promise<{ sourceHash: string; expectedRevision: number } | null>;
    acceptRevision: (value: unknown) => void;
};
type Session = {
    courseId: number;
    contextKey: string;
    courseIdentity: object;
    contextIdentity: object;
};

/** Review commands send the draft's notes; text saves retain the sole revision/save queue. */
export function useTranslationReviewWorkflow(input: Input) {
    const queryClient = useQueryClient();
    const [session, setSession] = useState<Session>(() => ({
        courseId: input.courseId,
        contextKey: input.contextKey,
        courseIdentity: {},
        contextIdentity: {},
    }));
    if (session.courseId !== input.courseId || session.contextKey !== input.contextKey) {
        setSession({
            courseId: input.courseId,
            contextKey: input.contextKey,
            courseIdentity: session.courseId === input.courseId ? session.courseIdentity : {},
            contextIdentity: {},
        });
    }
    const currentRef = useRef<Session | null>(null);
    const commandRef = useRef(false);
    useEffect(() => {
        currentRef.current = session;
        return () => {
            currentRef.current = null;
        };
    }, [session]);

    const mutation = useMutation({
        mutationFn: async (
            operation: Input & {
                session: Session;
                notes: string;
                command:
                    | { kind: 'transition'; status: CourseLocalizationStatus }
                    | { kind: 'still_correct' };
            },
        ) => {
            const prepared = await operation.prepareTransition();
            if (
                !prepared ||
                currentRef.current?.contextIdentity !== operation.session.contextIdentity
            )
                return null;
            if (operation.command.kind === 'still_correct') {
                return updateCourseLocalization(
                    operation.courseId,
                    operation.entityType,
                    operation.entityId,
                    operation.language,
                    {
                        source_hash: prepared.sourceHash,
                        expected_revision: prepared.expectedRevision,
                        still_correct: true,
                    },
                );
            }
            return transitionCourseLocalization(
                operation.courseId,
                operation.entityType,
                operation.entityId,
                operation.language,
                {
                    status: operation.command.status,
                    source_hash: prepared.sourceHash,
                    review_notes: operation.notes,
                    expected_revision: prepared.expectedRevision,
                },
            );
        },
        onSuccess: (response, operation) => {
            if (!response) return;
            if (currentRef.current?.courseIdentity === operation.session.courseIdentity)
                operation.acceptRevision(response.content_revision);
            void queryClient.invalidateQueries(
                courseLocalizationQueryScope(operation.courseId, operation.language),
            );
            void queryClient.invalidateQueries(courseLanguagesQueryScope(operation.courseId));
            void queryClient.invalidateQueries(
                courseTranslationWorkspaceQueryScope(operation.courseId, operation.language),
            );
            if (currentRef.current?.courseIdentity === operation.session.courseIdentity)
                toast.success(__('Translation workflow updated.', 'iarf-network'));
        },
        onError: (error: unknown, operation) => {
            if (currentRef.current?.courseIdentity === operation.session.courseIdentity)
                toast.error(
                    getApiErrorMessage(
                        error,
                        __('Could not update translation workflow.', 'iarf-network'),
                    ),
                );
        },
        onSettled: () => {
            commandRef.current = false;
        },
    });

    const transitionLocalization = (status: CourseLocalizationStatus, notes?: string) => {
        if (commandRef.current) return;
        commandRef.current = true;
        mutation.mutate({
            ...input,
            session,
            notes: notes ?? input.reviewNotes,
            command: { kind: 'transition', status },
        });
    };

    // Confirms a stale translation as still correct: the step stays, only the stale mark goes.
    const confirmStillCorrect = () => {
        if (commandRef.current) return;
        commandRef.current = true;
        mutation.mutate({
            ...input,
            session,
            notes: input.reviewNotes,
            command: { kind: 'still_correct' },
        });
    };

    return {
        transitionLocalization,
        confirmStillCorrect,
        isTransitioning: mutation.isPending,
    };
}
