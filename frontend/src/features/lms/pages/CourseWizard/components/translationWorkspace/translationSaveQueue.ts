import type { RefObject } from 'react';
import type { QueryClient } from '@tanstack/react-query';
import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorCode, getApiErrorMessage } from '@/shared/utils/errors';
import type { CourseLocalizationEntityType } from '@/types';
import {
    courseDetailQueryScope,
    courseLanguagesQueryScope,
    courseLocalizationQueryScope,
    courseTranslationWorkspaceQueryScope,
} from '../../../../query/courseQueryScopes';
import {
    absorb,
    acknowledge,
    isDirty,
    notesAreDirty,
    textIsDirty,
    type Draft,
} from './translationDraft';
import { readItem, writeDraft, type DraftKind } from './translationSave';
import { cacheSavedTarget } from './savedTargetCache';

export type Store = {
    sources: Record<string, Draft>;
    targets: Record<string, Draft>;
    hashes: Record<string, { hash: string; revision: number }>;
};
/** What is on screen, and may therefore be saved. */
export type SaveTarget = {
    courseId: number;
    courseSlug?: string;
    sourceKey: string;
    contextKey: string;
    entity?: { type: CourseLocalizationEntityType; id: number };
    language: string;
    hash: string;
    canEditSource: boolean;
    canEditTarget: boolean;
};
export const hashReady = (hash: string) => /^[a-f0-9]{64}$/i.test(hash);

type Queue = {
    storeRef: RefObject<Store>;
    activeRef: RefObject<SaveTarget>;
    mountedRef: RefObject<boolean>;
    workingRevisionRef: RefObject<number>;
    commit: (change: (current: Store) => Store) => void;
    setBusy: (busy: { contextKey: string; kind: DraftKind }) => void;
    acceptRevision: (revision: unknown) => void;
    queryClient: QueryClient;
};

/**
 * Saves the drafts of one item and language until nothing of theirs is left unsaved. True when
 * that is so; false when something needs the person.
 */
export async function runSaves(requestedContext: string, queue: Queue): Promise<boolean> {
    const {
        storeRef,
        activeRef,
        mountedRef,
        workingRevisionRef,
        commit,
        setBusy,
        acceptRevision,
        queryClient,
    } = queue;
    let overtaken = 0;
    const patch = (kind: 'sources' | 'targets', key: string, change: (draft: Draft) => Draft) =>
        commit((latest) => ({
            ...latest,
            [kind]: { ...latest[kind], [key]: change(latest[kind][key]) },
        }));
    // A translation is read again in its own language; a source text concerns every language.
    const refreshTexts = (
        operation: { courseId: number; courseSlug?: string; language: string },
        changed: DraftKind,
    ) => {
        const language = changed === 'targets' ? operation.language : undefined;
        void queryClient.invalidateQueries(
            courseLocalizationQueryScope(operation.courseId, language),
        );
        void queryClient.invalidateQueries(
            courseTranslationWorkspaceQueryScope(operation.courseId, language),
        );
        void queryClient.invalidateQueries(
            courseDetailQueryScope(operation.courseId, operation.courseSlug),
        );
        // The stored completion figure may have moved.
        void queryClient.invalidateQueries(courseLanguagesQueryScope(operation.courseId));
    };
    while (mountedRef.current && activeRef.current.contextKey === requestedContext) {
        const operation = { ...activeRef.current };
        const current = storeRef.current;
        // Notes travel with the draft save, but a reader who may
        // not save (a reviewer) keeps notes only for the workflow
        // action: their notes alone never block a transition.
        const targetDraft = current.targets[operation.contextKey];
        const targetDirty =
            targetDraft &&
            (textIsDirty(targetDraft) ||
                (notesAreDirty(targetDraft) && operation.canEditTarget !== false));
        const kind = targetDirty ? 'targets' : 'sources';
        const key = kind === 'targets' ? operation.contextKey : operation.sourceKey;
        let submitted = current[kind][key];
        if (!isDirty(submitted)) return true;
        // Only the person's own choice ends a conflict.
        if (submitted.conflict) return false;
        const { entity } = operation;
        if (!entity || (kind === 'sources' && !operation.canEditSource)) return false;
        // A field this reader may not save is never sent.
        if (kind === 'targets' && operation.canEditTarget === false) return false;
        const problem =
            kind === 'targets' && (!operation.language || !hashReady(operation.hash))
                ? __(
                      'This item cannot be translated just now. Reload the page, or ask the person who invited you.',
                      'iarf-network',
                  )
                : kind === 'sources' && !submitted.title.trim()
                  ? __('A source title is required.', 'iarf-network')
                  : '';
        if (problem) {
            patch(kind, key, (draft) => ({ ...draft, status: 'error' }));
            toast.error(problem);
            return false;
        }
        setBusy({ contextKey: requestedContext, kind });
        patch(kind, key, (draft) => ({ ...draft, status: 'syncing' }));
        const item = {
            courseId: operation.courseId,
            entity,
            language: operation.language,
        };
        const stillHere = () =>
            mountedRef.current && activeRef.current.contextKey === requestedContext;
        try {
            // Read first: the write then goes on the revision of exactly what was
            // merged here. A course without target languages has nothing to read.
            const read = operation.language ? await readItem(item) : null;
            if (read) {
                const held = read[kind];
                patch(kind, key, (draft) =>
                    absorb(draft, {
                        ...held,
                        // Lists show a stand-in for a source without a title.
                        title: kind === 'sources' && !held.title ? draft.base.title : held.title,
                    }),
                );
            }
            submitted = storeRef.current[kind][key];
            if (submitted.conflict) {
                refreshTexts(operation, kind);
                return false;
            }
            if (read && kind === 'targets' && read.sourceHash !== operation.hash) {
                patch(kind, key, (draft) => ({ ...draft, status: 'error' }));
                refreshTexts(operation, 'sources');
                toast.error(
                    __(
                        'The source text has changed. Check it, then save your translation.',
                        'iarf-network',
                    ),
                );
                return false;
            }
            if (!isDirty(submitted)) {
                patch(kind, key, (draft) => ({ ...draft, status: 'saved' }));
                refreshTexts(operation, kind);
                continue;
            }
            const written = await writeDraft(
                kind,
                item,
                submitted,
                read ? read.revision : workingRevisionRef.current,
                operation.hash,
            );
            if (written.sourceHash !== undefined) {
                const hash = written.sourceHash;
                commit((latest) => ({
                    ...latest,
                    hashes: {
                        ...latest.hashes,
                        [operation.sourceKey]: { hash, revision: written.revision },
                    },
                }));
                if (activeRef.current.sourceKey === operation.sourceKey)
                    activeRef.current = { ...activeRef.current, hash };
            }
            if (mountedRef.current && activeRef.current.courseId === operation.courseId)
                acceptRevision(written.revision);
            patch(kind, key, (draft) => acknowledge(draft, submitted, written.held));
            overtaken = 0;
            // A saved translation goes into the lists that show it; the sources still refresh their readers.
            if (kind === 'targets')
                cacheSavedTarget(
                    queryClient,
                    operation.courseId,
                    operation.language,
                    entity,
                    written,
                );
            else refreshTexts(operation, kind);
        } catch (error: unknown) {
            // Somebody saved between the read and the write: read again.
            if (getApiErrorCode(error) === 'course_revision_conflict') {
                overtaken += 1;
                if (overtaken < 4) continue;
            }
            patch(kind, key, (draft) => ({
                ...draft,
                status: draft.conflict ? 'conflict' : 'error',
            }));
            if (getApiErrorCode(error) === 'localization_source_changed')
                refreshTexts(operation, 'sources');
            if (stillHere())
                toast.error(
                    getApiErrorMessage(
                        error,
                        kind === 'targets'
                            ? __('Could not save the translation.', 'iarf-network')
                            : __('Could not save the source text.', 'iarf-network'),
                    ),
                );
            return false;
        }
    }
    return false;
}
