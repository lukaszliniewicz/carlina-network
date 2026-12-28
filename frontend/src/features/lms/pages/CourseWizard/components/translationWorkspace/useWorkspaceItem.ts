import { useEffect, useMemo } from 'react';
import { promptDialog } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import type { Course } from '@/types';
import {
    entityApprovable,
    entityEditable,
    entitySubmittable,
    translationAccessFor,
} from '../../../../utils/translationAccess';
import type { TranslationEntityChoice } from '../translationEntityChoices';
import { normalizeLanguage } from '../translationLanguages';
import { useTranslationReviewWorkflow } from '../useTranslationReviewWorkflow';
import { useTranslationTextDraft } from '../useTranslationTextDraft';
import type { TargetState } from './TranslationPanes';
import type { WorkspaceSaveState } from './WorkspaceToolbar';
import { useDescriptionPassages } from './useDescriptionPassages';
import type { useWorkspaceLocalizations } from './useWorkspaceLocalizations';

/** The item on screen in one language: its texts, what may be done with them and how they stand. */
export function useWorkspaceItem({
    course,
    selectedEntity,
    targetLanguage,
    translations,
    languageRevision,
    canManage,
    canTranslate,
    canSubmitReview,
    canApprove,
    onRevision,
}: {
    course: Course;
    selectedEntity: TranslationEntityChoice | undefined;
    targetLanguage: string;
    translations: ReturnType<typeof useWorkspaceLocalizations>;
    languageRevision: number | undefined;
    canManage: boolean;
    canTranslate: boolean;
    canSubmitReview: boolean;
    canApprove: boolean;
    onRevision?: (revision: number) => void;
}) {
    const selectedEntityType = selectedEntity?.type;
    const selectedEntityId = selectedEntity?.id;
    // The server's per-language answer, when sent, narrows the course-level
    // flags to this language and this entity (a session grant edits only
    // its own session; a declared reviewer approves but does not save).
    const currentAccess = translationAccessFor(course.capabilities, targetLanguage);
    const canEditSelectedEntity = selectedEntity
        ? entityEditable(currentAccess, selectedEntity.key, canTranslate)
        : canTranslate;
    const canSubmitSelectedEntity = selectedEntity
        ? entitySubmittable(currentAccess, selectedEntity.key, canSubmitReview)
        : canSubmitReview;
    const canApproveSelectedEntity = selectedEntity
        ? entityApprovable(currentAccess, selectedEntity.key, canApprove)
        : canApprove;
    const { localizationResponse, localizations, isFetching, isLoading } = translations;
    const currentLocalization = useMemo(
        () =>
            localizations.find(
                (localization) =>
                    localization.entity_type === selectedEntityType &&
                    Number(localization.entity_id) === Number(selectedEntityId) &&
                    normalizeLanguage(localization) === targetLanguage,
            ),
        [localizations, selectedEntityId, selectedEntityType, targetLanguage],
    );
    const reviewContextKey = `${course.id}:${selectedEntity?.key || 'none'}:${targetLanguage}`;
    const currentSourceEntity = (localizationResponse?.source_entities || []).find(
        (entity) =>
            entity.entity_type === selectedEntity?.type &&
            Number(entity.entity_id) === Number(selectedEntity?.id),
    );
    const {
        targetConflict,
        sourceConflict,
        translatedTitle,
        translatedDescription,
        sourceTitle,
        sourceDescription,
        isDirty,
        isSourceDirty,
        saveState,
        sourceSaveState,
        isSaving,
        isSourceSaving,
        sourceHashReady,
        workingRevision,
        workingRevisionRef,
        acceptRevision,
        flushWorkspaceDrafts,
        flushQuietly,
        callToConflict,
        conflictCalled,
        answerConflictCall,
        prepareReviewTransition,
        updateDraftField,
        updateSourceDraftField,
        reviewNotes,
        updateReviewNotes,
    } = useTranslationTextDraft({
        courseId: course.id,
        courseSlug: course.slug,
        courseRevision: Number(course.content_revision || 0),
        entity: selectedEntity,
        language: targetLanguage,
        localization: currentLocalization,
        sourceHash: currentSourceEntity?.source_hash || currentLocalization?.source_hash || '',
        sourceReadRevision: Number(localizationResponse?.content_revision || 0),
        isFetching,
        canEditSource: canManage,
        canEditTarget: canEditSelectedEntity,
        onRevision,
    });
    useEffect(() => {
        acceptRevision(languageRevision);
        acceptRevision(localizationResponse?.content_revision);
    }, [acceptRevision, languageRevision, localizationResponse?.content_revision]);

    const { transitionLocalization, confirmStillCorrect, isTransitioning } =
        useTranslationReviewWorkflow({
            courseId: course.id,
            entityType: selectedEntityType || 'course',
            entityId: selectedEntityId || 0,
            language: targetLanguage,
            contextKey: reviewContextKey,
            reviewNotes,
            prepareTransition: prepareReviewTransition,
            acceptRevision,
        });

    // Sending back asks for the note the translator will read; it is stored
    // as the review note by the draft transition itself.
    const sendBack = async () => {
        const note = await promptDialog({
            title: __('Send this translation back?', 'iarf-network'),
            message: __(
                'Write a short note for the translator. It is saved as the review note.',
                'iarf-network',
            ),
            inputLabel: __('Note for the translator', 'iarf-network'),
            confirmLabel: __('Send back', 'iarf-network'),
            required: true,
            multiline: true,
            initialValue: reviewNotes,
        });
        if (note === null) return;
        updateReviewNotes(note);
        transitionLocalization('draft', note);
    };

    const itemKey = `${course.id}:${selectedEntity?.key || 'none'}`;
    const [sourcePassages, updateSourcePassage] = useDescriptionPassages(
        `${itemKey}:source`,
        sourceDescription,
        (value) => updateSourceDraftField('description', value),
    );
    const [targetPassages, updateTargetPassage] = useDescriptionPassages(
        `${itemKey}:${targetLanguage}`,
        translatedDescription,
        (value) => updateDraftField('description', value),
    );

    const status = currentLocalization?.status || 'draft';
    const workspaceDirty = isDirty || isSourceDirty;
    const workspaceSaving = isSaving || isSourceSaving;
    const workspaceSaveState: WorkspaceSaveState =
        sourceSaveState === 'conflict' || saveState === 'conflict'
            ? 'conflict'
            : sourceSaveState === 'error' || saveState === 'error'
              ? 'error'
              : workspaceSaving
                ? 'syncing'
                : workspaceDirty
                  ? 'unsaved'
                  : 'saved';
    const targetState: TargetState = !targetLanguage
        ? 'no-language'
        : isLoading
          ? 'loading'
          : !sourceHashReady
            ? 'no-source-hash'
            : 'ready';

    return {
        canEditSelectedEntity,
        canSubmitSelectedEntity,
        canApproveSelectedEntity,
        currentLocalization,
        status,
        translatedTitle,
        targetConflict,
        sourceConflict,
        flushQuietly,
        callToConflict,
        conflictCalled,
        answerConflictCall,
        sourceTitle,
        sourcePassages,
        targetPassages,
        updateSourcePassage,
        updateTargetPassage,
        updateDraftField,
        updateSourceDraftField,
        reviewNotes,
        updateReviewNotes,
        isDirty,
        saveState,
        sourceHashReady,
        workingRevision,
        workingRevisionRef,
        acceptRevision,
        flushWorkspaceDrafts,
        transitionLocalization,
        confirmStillCorrect,
        isTransitioning,
        sendBack,
        workspaceDirty,
        workspaceSaving,
        workspaceSaveState,
        targetState,
    };
}
