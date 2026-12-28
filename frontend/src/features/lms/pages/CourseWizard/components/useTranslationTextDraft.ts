import { useCallback, useEffect, useRef, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import type { CourseLocalizationEntityType } from '@/types';
import {
    hashReady,
    runSaves,
    type SaveTarget,
    type Store,
} from './translationWorkspace/translationSaveQueue';
import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import {
    courseDetailQueryScope,
    courseLocalizationQueryScope,
    courseTranslationWorkspaceQueryScope,
} from '../../../query/courseQueryScopes';
import { readItem } from './translationWorkspace/translationSave';
import {
    absorb,
    clashingFields,
    edit,
    resolve,
    sameField,
    failed,
    hydrate,
    isDirty,
    notesAreDirty,
    textIsDirty,
    type Draft,
    type Text,
} from './translationWorkspace/translationDraft';

type Entity = Omit<Text, 'reviewNotes'> & {
    key: string;
    type: CourseLocalizationEntityType;
    id: number;
};
type Input = {
    courseId: number;
    courseSlug?: string;
    courseRevision: number;
    entity?: Entity;
    language: string;
    localization?: Partial<Omit<Text, 'reviewNotes'>> & { review_notes?: string };
    sourceHash: string;
    sourceReadRevision: number;
    isFetching: boolean;
    canEditSource: boolean;
    /** Whether this entity's target text may be saved by this reader. */
    canEditTarget?: boolean;
    onRevision?: (revision: number) => void;
};
/** One draft lifetime and one serialized queue for translated and canonical source text. */
export function useTranslationTextDraft(input: Input) {
    const {
        courseId,
        courseSlug,
        courseRevision,
        entity,
        language,
        localization,
        sourceHash,
        sourceReadRevision,
        isFetching,
        canEditSource,
        canEditTarget = true,
        onRevision,
    } = input;
    const queryClient = useQueryClient();
    const sourceKey = `${courseId}:${entity?.key || 'none'}`;
    const contextKey = `${sourceKey}:${language}`;
    const [store, setStore] = useState<Store>({ sources: {}, targets: {}, hashes: {} });
    const source = hydrate(store.sources[sourceKey], {
        title: entity?.title || '',
        description: entity?.description || '',
        reviewNotes: '',
    });
    const target = hydrate(store.targets[contextKey], {
        title: localization?.title || '',
        description: localization?.description || '',
        reviewNotes: localization?.review_notes || '',
    });
    // Guarded adjustment before displaying a new document; refreshed clean fields rebase independently.
    if (source !== store.sources[sourceKey] || target !== store.targets[contextKey]) {
        setStore({
            ...store,
            sources: { ...store.sources, [sourceKey]: source },
            targets: { ...store.targets, [contextKey]: target },
        });
    }
    const savedHash = store.hashes[sourceKey];
    const currentSourceHash =
        savedHash && !(sourceReadRevision >= savedHash.revision && hashReady(sourceHash))
            ? savedHash.hash
            : sourceHash;
    const [revision, setRevision] = useState({ courseId, value: courseRevision });
    if (revision.courseId !== courseId) setRevision({ courseId, value: courseRevision });
    const workingRevisionRef = useRef(courseRevision);
    const revisionCourseIdRef = useRef(String(courseId));
    const [busy, setBusy] = useState<{ contextKey: string; kind: 'sources' | 'targets' } | null>(
        null,
    );
    const storeRef = useRef(store);
    const activeRef = useRef<SaveTarget>({
        courseId,
        courseSlug,
        sourceKey,
        contextKey,
        entity,
        language,
        hash: currentSourceHash,
        canEditSource,
        canEditTarget,
    });
    const mountedRef = useRef(false);
    const queueRef = useRef<{ contextKey: string; promise: Promise<boolean> } | null>(null);
    const timerRef = useRef<number | null>(null);

    useEffect(() => {
        mountedRef.current = true;
        return () => {
            mountedRef.current = false;
            if (timerRef.current !== null) window.clearTimeout(timerRef.current);
        };
    }, []);
    useEffect(() => {
        storeRef.current = store;
        activeRef.current = {
            courseId,
            courseSlug,
            sourceKey,
            contextKey,
            entity,
            language,
            hash: currentSourceHash,
            canEditSource,
            canEditTarget,
        };
    }, [
        store,
        courseId,
        courseSlug,
        sourceKey,
        contextKey,
        entity,
        language,
        currentSourceHash,
        canEditSource,
        canEditTarget,
    ]);
    const commit = useCallback((change: (current: Store) => Store) => {
        if (!mountedRef.current) return;
        const next = change(storeRef.current);
        storeRef.current = next;
        setStore(next);
    }, []);
    const acceptRevision = useCallback(
        (value: unknown) => {
            const next = Number(value || 0);
            if (
                !Number.isFinite(next) ||
                next <= workingRevisionRef.current ||
                revisionCourseIdRef.current !== String(courseId)
            )
                return;
            workingRevisionRef.current = next;
            setRevision({ courseId, value: next });
            onRevision?.(next);
        },
        [courseId, onRevision],
    );
    useEffect(() => {
        if (revisionCourseIdRef.current !== String(courseId)) {
            revisionCourseIdRef.current = String(courseId);
            workingRevisionRef.current = courseRevision;
            // This is the sole lowering path, when the course identity changes.
            setRevision({ courseId, value: courseRevision });
        } else acceptRevision(courseRevision);
    }, [acceptRevision, courseId, courseRevision]);

    const drain = useCallback(
        (requestedContext: string): Promise<boolean> => {
            if (queueRef.current) return queueRef.current.promise;
            const run = () =>
                runSaves(requestedContext, {
                    storeRef,
                    activeRef,
                    mountedRef,
                    workingRevisionRef,
                    commit,
                    setBusy,
                    acceptRevision,
                    queryClient,
                });
            // Set the lock before starting either API call, including two commands in the same event turn.
            const promise = Promise.resolve()
                .then(run)
                .finally(() => {
                    queueRef.current = null;
                    if (mountedRef.current) setBusy(null);
                });
            queueRef.current = { contextKey: requestedContext, promise };
            return promise;
        },
        [acceptRevision, commit, queryClient],
    );

    const flushWorkspaceDrafts = useCallback(async () => {
        if (timerRef.current !== null) window.clearTimeout(timerRef.current);
        timerRef.current = null;
        const pending = queueRef.current;
        if (pending) {
            const result = await pending.promise;
            if (pending.contextKey === contextKey && !result) return false;
        }
        // An old navigation/save command cannot act on a newly mounted document after awaiting a write.
        if (!mountedRef.current || activeRef.current.contextKey !== contextKey) return false;
        return drain(contextKey);
    }, [contextKey, drain]);

    // A command refused because two versions wait for a choice takes the person to them.
    const [conflictCalled, setConflictCalled] = useState(false);
    const answerConflictCall = useCallback(() => setConflictCalled(false), []);
    const callToConflict = useCallback(() => {
        const { sources, targets } = storeRef.current;
        if (sources[sourceKey]?.conflict || targets[contextKey]?.conflict) setConflictCalled(true);
    }, [contextKey, sourceKey]);
    const flushForCommand = useCallback(async () => {
        const flushed = await flushWorkspaceDrafts();
        if (!flushed) callToConflict();
        return flushed;
    }, [callToConflict, flushWorkspaceDrafts]);

    const prepareReviewTransition = useCallback(async () => {
        // The wording the person had in front of them when they asked.
        const shown = storeRef.current.targets[contextKey];
        if (!(await flushForCommand())) return null;
        const current = activeRef.current;
        if (!mountedRef.current || current.contextKey !== contextKey || !hashReady(current.hash))
            return null;
        if (!current.entity) return null;
        const read = await readItem({ ...current, entity: current.entity });
        if (!mountedRef.current || activeRef.current.contextKey !== contextKey) return null;
        // The server cleans what it stores, so the screen is compared with the screen and
        // the server's text with the server's text.
        const latest = storeRef.current.targets[contextKey];
        const reworded = (['title', 'description'] as const).some(
            (field) =>
                !sameField(field, latest[field], shown[field]) ||
                !sameField(field, read.targets[field], latest.base[field]),
        );
        if (reworded || read.sourceHash !== activeRef.current.hash) {
            commit((latest) => ({
                ...latest,
                targets: {
                    ...latest.targets,
                    [contextKey]: absorb(latest.targets[contextKey], read.targets),
                },
            }));
            void queryClient.invalidateQueries(courseLocalizationQueryScope(current.courseId));
            void queryClient.invalidateQueries(
                courseTranslationWorkspaceQueryScope(current.courseId),
            );
            void queryClient.invalidateQueries(
                courseDetailQueryScope(current.courseId, current.courseSlug),
            );
            toast.error(
                reworded
                    ? __(
                          'The translation changed while you were reading it. Check it, then try again.',
                          'iarf-network',
                      )
                    : __(
                          'The source text has changed. Check it, then save your translation.',
                          'iarf-network',
                      ),
            );
            return null;
        }
        // The source hash can move while this waits for the queue; the revision pins the text.
        return { sourceHash: activeRef.current.hash, expectedRevision: read.revision };
    }, [commit, contextKey, flushForCommand, queryClient]);

    useEffect(() => {
        if (
            (!isDirty(source) && !isDirty(target)) ||
            failed(source) ||
            failed(target) ||
            busy ||
            isFetching ||
            !language ||
            (!canEditTarget && isDirty(target) && !isDirty(source))
        )
            return;
        timerRef.current = window.setTimeout(() => {
            void flushWorkspaceDrafts();
        }, 1000);
        return () => {
            if (timerRef.current !== null) window.clearTimeout(timerRef.current);
            timerRef.current = null;
        };
    }, [source, target, busy, isFetching, language, flushWorkspaceDrafts, canEditTarget]);

    const update = (kind: 'sources' | 'targets', field: keyof Text, value: string) => {
        if (kind === 'sources' && !canEditSource) return;
        if (kind === 'targets' && !canEditTarget) return;
        const key = kind === 'sources' ? sourceKey : contextKey;
        commit((latest) => {
            const draft = latest[kind][key];
            if (draft[field] === value) return latest;
            return { ...latest, [kind]: { ...latest[kind], [key]: edit(draft, field, value) } };
        });
    };
    // Notes are typed even by a reader who may not save text (a reviewer):
    // for them the transition carries the note, never a draft save.
    const updateReviewNotes = (value: string) => {
        commit((latest) => {
            const draft = latest.targets[contextKey];
            if (!draft || draft.reviewNotes === value) return latest;
            return {
                ...latest,
                targets: {
                    ...latest.targets,
                    [contextKey]: edit(draft, 'reviewNotes', value),
                },
            };
        });
    };
    const choose = (kind: 'sources' | 'targets', prefer: 'mine' | 'theirs') => {
        const key = kind === 'sources' ? sourceKey : contextKey;
        commit((latest) => ({
            ...latest,
            [kind]: { ...latest[kind], [key]: resolve(latest[kind][key], prefer) },
        }));
    };
    const conflictOf = (kind: 'sources' | 'targets', draft: Draft) =>
        draft.conflict
            ? {
                  mine: draft,
                  theirs: resolve(draft, 'theirs'),
                  fields: clashingFields(draft),
                  choose: (prefer: 'mine' | 'theirs') => choose(kind, prefer),
              }
            : undefined;
    return {
        targetConflict: conflictOf('targets', target),
        sourceConflict: conflictOf('sources', source),
        translatedTitle: target.title,
        translatedDescription: target.description,
        sourceTitle: source.title,
        sourceDescription: source.description,
        reviewNotes: target.reviewNotes,
        isNotesDirty: notesAreDirty(target),
        isDirty: textIsDirty(target) || (notesAreDirty(target) && canEditTarget),
        isSourceDirty: isDirty(source),
        saveState: target.status,
        sourceSaveState: source.status,
        isSaving: busy?.contextKey === contextKey && busy.kind === 'targets',
        isSourceSaving: busy?.contextKey === contextKey && busy.kind === 'sources',
        currentSourceHash,
        sourceHashReady: hashReady(currentSourceHash),
        workingRevision: revision.courseId === courseId ? revision.value : courseRevision,
        workingRevisionRef,
        revisionCourseIdRef,
        acceptRevision,
        flushWorkspaceDrafts: flushForCommand,
        /** For a caller with its own question to ask first. */
        flushQuietly: flushWorkspaceDrafts,
        callToConflict,
        conflictCalled,
        answerConflictCall,
        prepareReviewTransition,
        updateDraftField: (field: 'title' | 'description', value: string) =>
            update('targets', field, value),
        updateSourceDraftField: (field: 'title' | 'description', value: string) =>
            update('sources', field, value),
        updateReviewNotes,
    };
}
