import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { Link } from 'react-router';
import MediaLibraryModal from '@/shared/components/MediaLibraryModal';
import UserSearchModal from '@/shared/members/UserSearchModal';
import TranslationWorkspace from './components/TranslationWorkspace';
import DriveAdoptionDialog from './components/DriveAdoptionDialog';
import { canStartDriveAdoption } from './driveAdoptionPolicy';
import { DRIVE_ADOPTION_DIRTY_MESSAGE, ROOT, settings } from './courseWizardShared';
import type { CourseWizardProps } from './courseWizardTypes';
import { useCourseWizardState } from './useCourseWizardState';
import { useCourseWizardCourse } from './useCourseWizardCourse';
import { useCourseWizardSaving } from './useCourseWizardSaving';
import { useCourseWizardMedia } from './useCourseWizardMedia';
import { CourseStep } from './CourseStep';
import { PlanStep } from './plan/PlanStep';
import { SettingsStep } from './SettingsStep';

export default function CourseWizard({
    initialStep = 1,
    minimumRevision = 0,
    onEmbeddedStepChange,
    onRevision,
    onCreated,
    onDirtyChange,
    onUploadingChange,
}: CourseWizardProps = {}) {
    const pageProps = {
        initialStep,
        minimumRevision,
        onEmbeddedStepChange,
        onRevision,
        onCreated,
        onDirtyChange,
        onUploadingChange,
    };
    const wizardState = useCourseWizardState(pageProps);
    const wizardCourse = useCourseWizardCourse({ ...pageProps, ...wizardState });
    const wizardSaving = useCourseWizardSaving({ ...pageProps, ...wizardState, ...wizardCourse });
    const wizardMedia = useCourseWizardMedia({
        ...pageProps,
        ...wizardState,
        ...wizardCourse,
        ...wizardSaving,
    });
    const wizard = {
        ...pageProps,
        ...wizardState,
        ...wizardCourse,
        ...wizardSaving,
        ...wizardMedia,
    };
    const {
        isEdit,
        setBasicValue,
        basicIsDirty,
        syllabusIsDirty,
        createdId,
        courseRevision,
        showMedia,
        setShowMedia,
        mediaTarget,
        showUserSearch,
        setShowUserSearch,
        isFormReady,
        driveAdoptionTarget,
        setDriveAdoptionTarget,
        localizationEditorEnabled,
        asyncPublicationEnabled,
        isTranslationOnly,
        effectiveStep,
        wizardSurfaces,
        selectWizardStep,
        course,
        courseLoadFailed,
        refreshCourse,
        driveAdoptionMutation,
        handleMediaSelect,
    } = wizard;
    if (isEdit && !isFormReady) {
        return (
            <div className="p-6 text-sm text-gray-500">
                <p role={courseLoadFailed ? 'alert' : 'status'}>
                    {courseLoadFailed
                        ? __('The latest saved course could not be loaded.', 'iarf-network')
                        : __('Loading the latest saved course…', 'iarf-network')}
                </p>
                {courseLoadFailed && (
                    <button
                        type="button"
                        className="text-primary"
                        onClick={() => void refreshCourse()}
                    >
                        {__('Try again', 'iarf-network')}
                    </button>
                )}
            </div>
        );
    }

    return (
        <div className="w-full pb-8">
            {course && isEdit && !localizationEditorEnabled && settings.is_site_admin && (
                <div
                    role="status"
                    className="mb-6 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950"
                >
                    <p>
                        {__(
                            'Languages and translation are turned off on this site.',
                            'iarf-network',
                        )}{' '}
                        <Link
                            to={`${ROOT}/courses?panel=languages`}
                            className="font-bold text-primary underline"
                        >
                            {__('Open language settings', 'iarf-network')}
                        </Link>
                    </p>
                </div>
            )}

            {effectiveStep === 1 && !isTranslationOnly && <CourseStep wizard={wizard} />}

            {effectiveStep === 2 && !isTranslationOnly && <PlanStep wizard={wizard} />}

            {effectiveStep === 3 && !isTranslationOnly && <SettingsStep wizard={wizard} />}

            {course && wizardSurfaces.showTranslationWorkspace && (
                <TranslationWorkspace
                    course={{
                        ...course,
                        content_revision: courseRevision || course.content_revision,
                    }}
                    asyncPublicationEnabled={asyncPublicationEnabled}
                    onExitToSource={() => selectWizardStep(1)}
                />
            )}

            {showMedia && (
                <MediaLibraryModal
                    onSelect={handleMediaSelect}
                    onClose={() => {
                        setShowMedia(false);
                    }}
                    returnObject={true}
                    title={
                        mediaTarget === 'catalogue'
                            ? __('Choose catalogue thumbnail', 'iarf-network')
                            : __('Choose page cover', 'iarf-network')
                    }
                    selectLabel={__('Use selected image', 'iarf-network')}
                />
            )}
            {showUserSearch && (
                <UserSearchModal
                    maxSelections={1}
                    onClose={() => setShowUserSearch(false)}
                    onUserSelected={(uid) => {
                        setBasicValue('manager_user_id', Number(uid), { shouldDirty: true });
                        setShowUserSearch(false);
                    }}
                />
            )}
            <DriveAdoptionDialog
                key={
                    driveAdoptionTarget
                        ? `${driveAdoptionTarget.entity_type}-${driveAdoptionTarget.entity_id}-${driveAdoptionTarget.role}`
                        : 'closed'
                }
                isOpen={Boolean(driveAdoptionTarget)}
                targetLabel={
                    driveAdoptionTarget?.targetLabel || __('this course item', 'iarf-network')
                }
                isPending={driveAdoptionMutation.isPending}
                onClose={() => {
                    if (!driveAdoptionMutation.isPending) setDriveAdoptionTarget(null);
                }}
                onSubmit={(gdriveId) => {
                    if (!canStartDriveAdoption(basicIsDirty, syllabusIsDirty)) {
                        toast.warning(DRIVE_ADOPTION_DIRTY_MESSAGE());
                        return;
                    }
                    if (!driveAdoptionTarget) return;
                    const courseId = Number(createdId || course?.id || 0);
                    if (!courseId) return;
                    driveAdoptionMutation.mutate({
                        courseId,
                        target: driveAdoptionTarget,
                        gdriveId,
                    });
                }}
            />
        </div>
    );
}
