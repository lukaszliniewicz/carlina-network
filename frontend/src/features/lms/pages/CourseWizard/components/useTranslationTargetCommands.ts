import { useEffect, useRef, useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { updateCourseLanguages, type CourseLanguageTargetInput } from '@/api';
import type { CourseLanguageAvailability } from '@/types';
import { confirmDialog, toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { normalizeLanguage } from './translationLanguages';
import type { TargetLanguageEdit } from './useTranslationTargetDraft';
import { __, sprintf } from '@/shared/i18n/wordpress';

type Input = {
    courseId: number;
    targets: CourseLanguageAvailability[];
    edits: Record<string, TargetLanguageEdit>;
    newTarget: Required<CourseLanguageTargetInput>;
    flushDrafts: () => Promise<boolean>;
    getRevision: () => number;
    acceptRevision: (value: unknown) => void;
    acknowledgeTargets: (
        courseId: number,
        saved: CourseLanguageTargetInput[],
        added?: CourseLanguageTargetInput,
    ) => void;
    selectLanguage: (language: string) => void;
    clearLanguage: (language: string) => void;
};
type Operation = {
    courseId: number;
    identity: object;
    configuration: string;
    languages: CourseLanguageTargetInput[];
    addedTarget?: CourseLanguageTargetInput;
    selectLanguage?: string;
    removedLanguage?: string;
    message: string;
    flushDrafts: Input['flushDrafts'];
    getRevision: Input['getRevision'];
};

const serializeTarget = (
    entry: CourseLanguageAvailability,
    edit?: TargetLanguageEdit,
): CourseLanguageTargetInput => ({
    language: normalizeLanguage(entry),
    delivery_level: edit?.delivery_level || entry.delivery_level || 'text',
    translator_user_id: Number(edit?.translator_user_id ?? entry.translator_user_id ?? 0),
    reviewer_user_id: Number(edit?.reviewer_user_id ?? entry.reviewer_user_id ?? 0),
});

/** Capture language commands before waiting; text saves keep the sole revision/flush owner. */
export function useTranslationTargetCommands(input: Input) {
    const queryClient = useQueryClient();
    const configuration = JSON.stringify(
        input.targets
            .map((entry) => serializeTarget(entry))
            .sort((a, b) => a.language.localeCompare(b.language)),
    );
    const [session, setSession] = useState(() => ({ courseId: input.courseId, identity: {} }));
    if (session.courseId !== input.courseId) setSession({ courseId: input.courseId, identity: {} });
    const currentRef = useRef<{ identity: object; configuration: string } | null>(null);
    const commandRef = useRef(false);
    useEffect(() => {
        currentRef.current = { identity: session.identity, configuration };
        return () => {
            currentRef.current = null;
        };
    }, [session, configuration]);

    const canPrepare = (operation: Operation) => {
        const current = currentRef.current;
        if (current?.identity !== operation.identity) return false;
        if (current.configuration === operation.configuration) return true;
        toast.error(__('Language settings changed. Review them and save again.', 'iarf-network'));
        return false;
    };

    const mutation = useMutation({
        mutationFn: async (operation: Operation) => {
            if (operation.removedLanguage) {
                const confirmed = await confirmDialog({
                    title: sprintf(
                        __('Disable %s?', 'iarf-network'),
                        operation.removedLanguage.toUpperCase(),
                    ),
                    message: __(
                        'Existing translation drafts are retained, and the last public version remains live until the next publication.',
                        'iarf-network',
                    ),
                    confirmLabel: __('Disable language', 'iarf-network'),
                    tone: 'danger',
                });
                if (!confirmed) return null;
            }
            if (
                !canPrepare(operation) ||
                !(await operation.flushDrafts()) ||
                !canPrepare(operation)
            )
                return null;
            return updateCourseLanguages(operation.courseId, {
                languages: operation.languages,
                expected_revision: operation.getRevision(),
            });
        },
        onSuccess: (response, operation) => {
            if (!response) return;
            if (
                currentRef.current?.identity === operation.identity &&
                Number(response.content_revision) >= operation.getRevision()
            ) {
                input.acknowledgeTargets(
                    operation.courseId,
                    operation.languages,
                    operation.addedTarget,
                );
                input.acceptRevision(response.content_revision);
                if (operation.selectLanguage) input.selectLanguage(operation.selectLanguage);
                if (operation.removedLanguage) input.clearLanguage(operation.removedLanguage);
                toast.success(operation.message);
            }
            void queryClient.invalidateQueries({
                queryKey: ['lms-course-languages', operation.courseId],
            });
        },
        onError: (error: unknown, operation) => {
            if (currentRef.current?.identity === operation.identity)
                toast.error(
                    getApiErrorMessage(
                        error,
                        __('Could not update the language targets.', 'iarf-network'),
                    ),
                );
        },
        onSettled: () => {
            commandRef.current = false;
        },
    });

    // A command changes its own language: the other cards go as they are stored, and keep
    // whatever is being tried out on them.
    const serializeTargets = (edited?: string): CourseLanguageTargetInput[] =>
        input.targets.map((entry) => {
            const language = normalizeLanguage(entry);
            return serializeTarget(entry, language === edited ? input.edits[language] : undefined);
        });

    const command = (
        operation: Pick<
            Operation,
            'languages' | 'addedTarget' | 'selectLanguage' | 'removedLanguage' | 'message'
        >,
    ) => {
        if (commandRef.current) return;
        commandRef.current = true;
        mutation.mutate({
            ...operation,
            courseId: input.courseId,
            identity: session.identity,
            configuration,
            flushDrafts: input.flushDrafts,
            getRevision: input.getRevision,
        });
    };
    const addTarget = () => {
        if (!input.newTarget.language) return;
        const addedTarget = { ...input.newTarget };
        command({
            languages: [
                ...serializeTargets().filter((entry) => entry.language !== addedTarget.language),
                addedTarget,
            ],
            addedTarget,
            selectLanguage: addedTarget.language,
            message: __('Translation target added.', 'iarf-network'),
        });
    };
    const saveTarget = (language: string) =>
        command({
            languages: serializeTargets(language),
            selectLanguage: language,
            message: sprintf(
                /* translators: %s: the language code, such as EN. */
                __('%s language settings saved.', 'iarf-network'),
                language.toUpperCase(),
            ),
        });
    const removeTarget = (language: string) =>
        command({
            languages: serializeTargets().filter((entry) => entry.language !== language),
            removedLanguage: language,
            message: sprintf(
                /* translators: %s: the language code, such as EN. */
                __('%s disabled for this course.', 'iarf-network'),
                language.toUpperCase(),
            ),
        });

    return { addTarget, saveTarget, removeTarget, isPending: mutation.isPending };
}
