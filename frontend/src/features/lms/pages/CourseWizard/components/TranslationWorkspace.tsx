import { useMemo, useState } from 'react';
import ScopedPortal from '@/shared/components/ScopedPortal';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import { confirmLeaving } from '@/shared/unsaved/unsavedWork';
import { __ } from '@/shared/i18n/wordpress';
import { languageDirection } from '@/shared/i18n/locale';
import type { Course, CourseMediaTrack } from '@/types';
import { useCoursePublication } from './useCoursePublication';
import { coursePath } from '../../../utils/permalinks';
import { languageName, normalizeLanguage } from './translationLanguages';
import { useTranslationTargetDraft } from './useTranslationTargetDraft';
import { useTranslationTargetCommands } from './useTranslationTargetCommands';
import { useTranslationInvitations } from './useTranslationInvitations';
import { buildTranslationEntityChoices, readableChoices } from './translationEntityChoices';
import TranslationCourseOutline from './TranslationCourseOutline';
import DetailsPanel from './translationWorkspace/DetailsPanel';
import WorkspaceReview from './translationWorkspace/WorkspaceReview';
import WorkspaceUnavailable from './translationWorkspace/WorkspaceUnavailable';
import WorkspaceDialogs from './translationWorkspace/WorkspaceDialogs';
import PaneSwitcher from './translationWorkspace/PaneSwitcher';
import ReviewNoteBanner from './translationWorkspace/ReviewNoteBanner';
import { carriesReviewNote } from './translationWorkspace/reviewNote';
import TranslationPanes from './translationWorkspace/TranslationPanes';
import WorkspaceToolbar from './translationWorkspace/WorkspaceToolbar';
import { useWorkspaceItem } from './translationWorkspace/useWorkspaceItem';
import { useWorkspaceLocalizations } from './translationWorkspace/useWorkspaceLocalizations';
import { useWorkspaceLanguages } from './translationWorkspace/useWorkspaceLanguages';
import { useWorkspaceLayout } from './translationWorkspace/useWorkspaceLayout';
import { useCourseRefreshOnLeave } from './translationWorkspace/savedTargetCache';
import { askToDiscard, workspaceNavigation } from './translationWorkspace/workspaceNavigation';
import { useWorkspaceTexts } from './translationWorkspace/useWorkspaceTexts';

export default function TranslationWorkspace({
    course,
    asyncPublicationEnabled,
    forceFullViewport = false,
    initialTargetLanguage = '',
    initialTextId = null,
    initialSessionId = null,
    onRevision,
    onExitToSource,
}: {
    course: Course;
    asyncPublicationEnabled: boolean;
    forceFullViewport?: boolean;
    initialTargetLanguage?: string;
    /** A text to open first: the editor's way back to the text it was translating. */
    initialTextId?: number | null;
    /** A session to select first: the review workbench's way in. */
    initialSessionId?: number | null;
    onRevision?: (revision: number) => void;
    onExitToSource: () => void;
}) {
    const entities = useMemo(() => buildTranslationEntityChoices(course), [course]);
    const [selectedKey, setSelectedKey] = useState(() => {
        const sessionKey = initialSessionId
            ? entities.find(
                  (entity) => entity.type === 'syllabus' && entity.id === initialSessionId,
              )?.key
            : undefined;
        return sessionKey || `course:${course.id}`;
    });
    const [inviteLanguage, setInviteLanguage] = useState('');
    const [inviteExpiryHours, setInviteExpiryHours] = useState(168);
    const [inviteSourceSubtitles, setInviteSourceSubtitles] = useState(false);
    const invitationCommands = useTranslationInvitations(course.id, coursePath(course));
    const layout = useWorkspaceLayout(course.id, forceFullViewport);
    useCourseRefreshOnLeave(course.id, course.slug);
    const [outlineFilter, setOutlineFilter] = useState<'all' | 'needs_work'>('all');
    const canManage = Boolean(course.capabilities?.can_manage_course);
    const canTranslate = Boolean(course.capabilities?.can_translate ?? canManage);
    const canSubmitReview = Boolean(course.capabilities?.can_submit_review ?? canTranslate);
    const canApprove = Boolean(
        course.capabilities?.can_approve ??
        course.capabilities?.can_approve_translations ??
        canManage,
    );
    const languages = useWorkspaceLanguages({
        course,
        canManage,
        initialTargetLanguage,
        invitationsWanted: layout.languageManagerOpen,
    });
    const {
        sourceLanguage,
        targetLanguage,
        setTargetLanguage,
        registry,
        languageResponse,
        configuredTargets,
        targets,
    } = languages;
    const translations = useWorkspaceLocalizations(course.id, targetLanguage, canManage);
    const { localizations, ownProgress, readableKeys } = translations;
    // Somebody invited to one session starts on it, not on a course they cannot read.
    const mayRead = (key: string) => !readableKeys || readableKeys.has(key);
    const selectedEntity =
        entities.find((entity) => entity.key === selectedKey && mayRead(entity.key)) ||
        entities.find((entity) => mayRead(entity.key)) ||
        entities[0];
    const selectedEntityType = selectedEntity?.type;
    const selectedEntityId = selectedEntity?.id;
    const {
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
    } = useWorkspaceItem({
        course,
        selectedEntity,
        targetLanguage,
        translations,
        languageRevision: languageResponse?.content_revision,
        canManage,
        canTranslate,
        canSubmitReview,
        canApprove,
        onRevision,
    });
    const targetDraft = useTranslationTargetDraft(course.id, configuredTargets);
    const canEditSourceSubtitles = Boolean(course.capabilities?.can_edit_source_subtitles);
    const selectedMediaTracks = useMemo<CourseMediaTrack[]>(
        () =>
            (course.media_tracks || []).filter(
                (track) =>
                    track.entity_type === selectedEntityType &&
                    Number(track.entity_id) === Number(selectedEntityId),
            ),
        [course.media_tracks, selectedEntityId, selectedEntityType],
    );

    const {
        textRows,
        selectedText,
        setSelectedTextId,
        headingsSummary,
        headingsShown,
        setHeadingsOpen,
        headingsDirty,
        headingsDirtyRef,
        markHeadingsDirty,
    } = useWorkspaceTexts(course, targetLanguage, initialTextId);
    // A translator's outline waits for their read, so that nothing else is offered first.
    const outline = readableChoices(course, entities, textRows, readableKeys);
    const outlineReady = canManage || Boolean(readableKeys);
    const detailsOpen = layout.propertiesOpen && !selectedText && !headingsShown;

    const navigation = workspaceNavigation({
        headingsDirtyRef,
        flushWorkspaceDrafts,
        setTargetLanguage,
        setSelectedKey,
        setSelectedTextId,
        setHeadingsOpen,
    });
    const { leaveHeadings, switchTarget, switchEntity, switchText, openHeadings } = navigation;
    useUnsavedWork(workspaceDirty || headingsDirty, {
        // Text that can be saved is saved on the way out; only what cannot is asked about.
        confirmLeave: async () => {
            if (!(await leaveHeadings())) return false;
            if (!workspaceDirty || (await flushQuietly()) || (await askToDiscard())) return true;
            // Staying: show what kept the text from saving, once the closing question has
            // given the focus back.
            window.setTimeout(callToConflict, 0);
            return false;
        },
    });

    const targetCommands = useTranslationTargetCommands({
        courseId: course.id,
        targets: configuredTargets,
        edits: targetDraft.targetEdits,
        newTarget: targetDraft.newTarget,
        flushDrafts: flushWorkspaceDrafts,
        getRevision: () => workingRevisionRef.current,
        acceptRevision,
        acknowledgeTargets: targetDraft.acknowledgeTargets,
        selectLanguage: setTargetLanguage,
        clearLanguage: (language) =>
            setTargetLanguage((current) => (current === language ? '' : current)),
    });

    const publication = useCoursePublication({
        course,
        expectedRevision: workingRevision,
        // Publication state is manager data; a translator never asks for it.
        enabled: asyncPublicationEnabled && canManage,
        onRevisionChange: acceptRevision,
    });

    const selectedLanguageEntry = registry.find(
        (entry) => normalizeLanguage(entry) === targetLanguage,
    );
    const sourceLanguageEntry = registry.find(
        (entry) => normalizeLanguage(entry) === sourceLanguage,
    );
    const targetName = selectedLanguageEntry
        ? languageName(selectedLanguageEntry)
        : targetLanguage.toUpperCase();
    const sourceName = sourceLanguageEntry
        ? languageName(sourceLanguageEntry)
        : sourceLanguage.toUpperCase();
    const selectedTargetSettings = configuredTargets.find(
        (entry) => normalizeLanguage(entry) === targetLanguage,
    );
    const entityDescriptor = selectedEntity
        ? `${selectedEntity.kind} ${
              entities
                  .filter((entity) => entity.kind === selectedEntity.kind)
                  .indexOf(selectedEntity) + 1
          }`
        : '';
    if (!selectedEntity) return <WorkspaceUnavailable onExit={onExitToSource} />;

    const { outlineOpen, setOutlineOpen, setPropertiesOpen, fullViewport } = layout;
    const openSubtitles = async () => {
        if (await flushWorkspaceDrafts()) layout.setSubtitleWorkspaceOpen(true);
    };

    const workspace = (
        <div
            className={`${fullViewport ? 'fixed inset-0 z-[10055] h-[100dvh] rounded-none border-0' : 'min-h-[calc(100vh-9rem)] rounded-2xl border border-gray-200'} flex flex-col overflow-hidden bg-white shadow-xl`}
        >
            <WorkspaceToolbar
                course={course}
                forceFullViewport={forceFullViewport}
                focusMode={layout.focusMode}
                onToggleFocus={() => layout.setFocusMode((value) => !value)}
                outlineOpen={outlineOpen}
                onToggleOutline={() => setOutlineOpen((value) => !value)}
                propertiesOpen={layout.propertiesOpen}
                onToggleProperties={() => setPropertiesOpen((value) => !value)}
                sourceName={sourceName}
                targetName={targetName}
                targetLanguage={targetLanguage}
                targets={targets}
                registry={registry}
                workingRevision={workingRevision}
                saveState={workspaceSaveState}
                dirty={workspaceDirty}
                saving={workspaceSaving}
                status={status}
                isStale={Boolean(currentLocalization?.is_stale)}
                hasLocalization={Boolean(currentLocalization)}
                textDirty={isDirty}
                sourceHashReady={sourceHashReady}
                isTransitioning={isTransitioning}
                canManage={canManage}
                canTranslate={canTranslate}
                canEditSourceSubtitles={canEditSourceSubtitles}
                canEdit={canEditSelectedEntity}
                canSubmit={canSubmitSelectedEntity}
                canApprove={canApproveSelectedEntity}
                canPublish={publication.canPublish}
                isPublishing={publication.isPublishing}
                onExit={async () => {
                    if (await confirmLeaving()) onExitToSource();
                }}
                onSwitchTarget={(language) => void switchTarget(language)}
                onManageLanguages={() => layout.setLanguageManagerOpen(true)}
                onOpenSubtitles={openSubtitles}
                onShare={() => {
                    setInviteLanguage(targetLanguage);
                    layout.setLanguageManagerOpen(true);
                }}
                onSave={() => void flushWorkspaceDrafts()}
                onTransition={transitionLocalization}
                onStillCorrect={() => confirmStillCorrect()}
                onSendBack={() => void sendBack()}
                onPublish={async () => {
                    if (await flushWorkspaceDrafts())
                        publication.requestPublication(workingRevisionRef.current);
                }}
            />

            <div
                className={`relative grid min-h-0 flex-1 grid-cols-1 overflow-hidden ${outlineOpen && detailsOpen ? 'xl:grid-cols-[17rem_minmax(0,1fr)_20rem]' : outlineOpen ? 'xl:grid-cols-[17rem_minmax(0,1fr)]' : detailsOpen ? 'xl:grid-cols-[minmax(0,1fr)_20rem]' : 'xl:grid-cols-1'}`}
            >
                {(outlineOpen || detailsOpen) && (
                    <button
                        type="button"
                        aria-label={__('Close open side panels', 'iarf-network')}
                        onClick={() => {
                            setOutlineOpen(false);
                            setPropertiesOpen(false);
                        }}
                        className="absolute inset-0 z-20 bg-slate-950/30 backdrop-blur-[1px] xl:hidden"
                    />
                )}
                {outlineOpen && (
                    <TranslationCourseOutline
                        entities={outlineReady ? outline.entities : []}
                        localizations={localizations}
                        selectedKey={selectedEntity.key}
                        activeEntityKey={selectedEntity.key}
                        languageName={
                            targetLanguage ? targetName : __('Translation', 'iarf-network')
                        }
                        filter={outlineFilter}
                        onToggleFilter={() =>
                            setOutlineFilter((value) => (value === 'all' ? 'needs_work' : 'all'))
                        }
                        onSelect={switchEntity}
                        texts={outlineReady ? outline.texts : []}
                        selectedTextId={selectedText?.id ?? null}
                        onSelectText={switchText}
                        headings={outlineReady && outline.headings ? headingsSummary : null}
                        headingsSelected={headingsShown}
                        onSelectHeadings={openHeadings}
                        completionPercent={
                            canManage
                                ? Number(selectedTargetSettings?.completion_percent || 0)
                                : null
                        }
                        ownProgress={ownProgress}
                        onClose={() => setOutlineOpen(false)}
                    />
                )}

                <main className="relative z-10 flex min-h-0 min-w-0 flex-col overflow-hidden">
                    <WorkspaceReview
                        course={course}
                        textId={selectedText?.id ?? null}
                        headingsShown={headingsShown}
                        language={targetLanguage}
                        getRevision={() => workingRevisionRef.current}
                        onRevision={acceptRevision}
                        onHeadingsDirtyChange={markHeadingsDirty}
                    >
                        <>
                            {carriesReviewNote(status, reviewNotes) && (
                                <ReviewNoteBanner note={reviewNotes} />
                            )}
                            <PaneSwitcher
                                mobilePane={layout.mobilePane}
                                setMobilePane={layout.setMobilePane}
                                desktopPane={layout.desktopPane}
                                setDesktopPane={layout.setDesktopPane}
                            />
                            <TranslationPanes
                                entity={selectedEntity}
                                itemName={entityDescriptor}
                                source={{
                                    name: sourceName,
                                    language: sourceLanguage,
                                    direction: languageDirection(sourceLanguage),
                                    editable: canManage,
                                    title: sourceTitle,
                                    passages: sourcePassages,
                                    conflict: sourceConflict,
                                    onTitle: (value) => updateSourceDraftField('title', value),
                                    onPassage: updateSourcePassage,
                                }}
                                target={{
                                    name: targetName,
                                    language: targetLanguage || sourceLanguage,
                                    direction: languageDirection(targetLanguage || sourceLanguage),
                                    editable: canEditSelectedEntity,
                                    title: translatedTitle,
                                    passages: targetPassages,
                                    conflict: targetConflict,
                                    onTitle: (value) => updateDraftField('title', value),
                                    onPassage: updateTargetPassage,
                                }}
                                targetState={targetState}
                                conflictCalled={conflictCalled}
                                onConflictShown={answerConflictCall}
                                deliveryLevel={selectedTargetSettings?.delivery_level}
                                mobilePane={layout.mobilePane}
                                desktopPane={layout.desktopPane}
                                showSourcePlayer={layout.showSourcePanePlayer}
                                showTargetPlayer={layout.showTargetPanePlayer}
                                mediaTracks={selectedMediaTracks}
                                registry={registry}
                                canOpenSubtitles={
                                    canManage || canTranslate || canEditSourceSubtitles
                                }
                                onOpenSubtitles={openSubtitles}
                                onManageMedia={
                                    canManage ? () => layout.setMediaManagerOpen(true) : undefined
                                }
                            />
                        </>
                    </WorkspaceReview>
                </main>

                {detailsOpen && (
                    <DetailsPanel
                        course={course}
                        canManage={canManage}
                        targetLanguage={targetLanguage}
                        targetName={targetName}
                        deliveryLevel={selectedTargetSettings?.delivery_level}
                        selectedEntity={selectedEntity}
                        currentLocalization={currentLocalization}
                        status={status}
                        reviewNotes={reviewNotes}
                        updateReviewNotes={updateReviewNotes}
                        publication={publication}
                        workingRevision={workingRevision}
                        saveState={saveState}
                        onClose={() => setPropertiesOpen(false)}
                        onManageLanguages={() => layout.setLanguageManagerOpen(true)}
                        onManageMedia={() => layout.setMediaManagerOpen(true)}
                    />
                )}
            </div>

            <WorkspaceDialogs
                course={course}
                entities={entities}
                selectedEntity={selectedEntity}
                layout={layout}
                languages={languages}
                canManage={canManage}
                targetName={targetName}
                workingRevision={workingRevision}
                acceptRevision={acceptRevision}
                targetDraft={targetDraft}
                commands={targetCommands}
                invitationCommands={invitationCommands}
                invite={{
                    inviteLanguage,
                    setInviteLanguage,
                    inviteExpiryHours,
                    setInviteExpiryHours,
                    inviteSourceSubtitles,
                    setInviteSourceSubtitles,
                    sourceSubtitleInviteAvailable: Boolean(
                        course.capabilities?.source_subtitle_invites_available,
                    ),
                }}
                switchTarget={switchTarget}
            />
        </div>
    );

    // A fixed element cannot escape a stacking context created by an animated
    // app-content ancestor. Portal focus mode to the document so the global
    // sidebar cannot cover its controls (or intercept their clicks). The
    // scoped portal keeps the workspace on the owner's appearance boundary
    // (mode, tokens, lang/dir) without remounting form state.
    return fullViewport && typeof document !== 'undefined' ? (
        <ScopedPortal>{workspace}</ScopedPortal>
    ) : (
        workspace
    );
}
