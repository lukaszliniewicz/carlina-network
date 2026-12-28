import { lazy, Suspense } from 'react';
import PendingEditorDialog from '@/shared/components/PendingEditorDialog';
import { __ } from '@/shared/i18n/wordpress';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import type { Course } from '@/types';
import type { TranslationEntityChoice } from '../translationEntityChoices';
import type { useTranslationInvitations } from '../useTranslationInvitations';
import type { useTranslationTargetCommands } from '../useTranslationTargetCommands';
import type { useTranslationTargetDraft } from '../useTranslationTargetDraft';
import LanguageManagerDialog, { type InviteForm } from './LanguageManagerDialog';
import type { useWorkspaceLanguages } from './useWorkspaceLanguages';
import type { useWorkspaceLayout } from './useWorkspaceLayout';

const SubtitleWorkspace = lazy(() => loadChunkWithRecovery(() => import('../SubtitleWorkspace')));
const TranslationMediaManager = lazy(() =>
    loadChunkWithRecovery(() => import('../TranslationMediaManager')),
);

/** What opens over the workspace: languages, subtitles and media. */
export default function WorkspaceDialogs({
    course,
    entities,
    selectedEntity,
    layout,
    languages,
    canManage,
    targetName,
    workingRevision,
    acceptRevision,
    targetDraft,
    commands,
    invitationCommands,
    invite,
    switchTarget,
}: {
    course: Course;
    entities: TranslationEntityChoice[];
    selectedEntity: TranslationEntityChoice;
    layout: ReturnType<typeof useWorkspaceLayout>;
    languages: ReturnType<typeof useWorkspaceLanguages>;
    canManage: boolean;
    targetName: string;
    workingRevision: number;
    acceptRevision: (value: unknown) => void;
    targetDraft: ReturnType<typeof useTranslationTargetDraft>;
    commands: ReturnType<typeof useTranslationTargetCommands>;
    invitationCommands: ReturnType<typeof useTranslationInvitations>;
    invite: InviteForm;
    switchTarget: (language: string) => Promise<void>;
}) {
    const { sourceLanguage, targetLanguage, registry, configuredTargets, invitations } = languages;
    return (
        <>
            {layout.languageManagerOpen && (
                <LanguageManagerDialog
                    canManage={canManage}
                    sourceLanguage={sourceLanguage}
                    targetLanguage={targetLanguage}
                    registry={registry}
                    configuredTargets={configuredTargets}
                    courseId={course.id}
                    invitations={invitations}
                    targetDraft={targetDraft}
                    commands={commands}
                    invitationCommands={invitationCommands}
                    invite={invite}
                    switchTarget={switchTarget}
                    onClose={() => layout.setLanguageManagerOpen(false)}
                />
            )}

            {layout.subtitleWorkspaceOpen && (
                <Suspense
                    fallback={
                        <PendingEditorDialog
                            title={__('Opening subtitles', 'iarf-network')}
                            onClose={() => layout.setSubtitleWorkspaceOpen(false)}
                        />
                    }
                >
                    <SubtitleWorkspace
                        course={{ ...course, content_revision: workingRevision }}
                        entities={entities}
                        initialEntityKey={selectedEntity.key}
                        targetLanguage={targetLanguage}
                        onClose={() => layout.setSubtitleWorkspaceOpen(false)}
                        onRevision={acceptRevision}
                        onManageMedia={() => {
                            layout.setSubtitleWorkspaceOpen(false);
                            layout.setMediaManagerOpen(true);
                        }}
                    />
                </Suspense>
            )}

            {layout.mediaManagerOpen && canManage && (
                <Suspense
                    fallback={
                        <PendingEditorDialog
                            title={__('Opening media', 'iarf-network')}
                            onClose={layout.closeMediaManager}
                        />
                    }
                >
                    <TranslationMediaManager
                        key={`${selectedEntity.key}:${targetLanguage || sourceLanguage}`}
                        course={{ ...course, content_revision: workingRevision }}
                        entityType={selectedEntity.type}
                        entityId={selectedEntity.id}
                        expectedRevision={workingRevision}
                        onRevisionChange={acceptRevision}
                        defaultLanguage={targetLanguage || sourceLanguage}
                        languages={registry}
                        entityTitle={selectedEntity.title}
                        entityDescription={selectedEntity.description}
                        canManageMedia={canManage}
                        sourceSubtitleRevisions={course.source_subtitle_revisions || []}
                        sourceSubtitleTargetLanguage={targetLanguage}
                        sourceSubtitleTargetLanguages={
                            course.capabilities?.source_subtitle_target_languages || []
                        }
                        targetName={targetName}
                        onClose={layout.closeMediaManager}
                    />
                </Suspense>
            )}
        </>
    );
}
