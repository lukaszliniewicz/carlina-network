export type CourseWizardSurfaceFlags = {
    asyncPublicationEnabled: boolean;
    localizationEditorEnabled: boolean;
    step: number;
};

/**
 * Keep rollout flags independent: publication must be operable during the
 * reliability canary before the translation workspace is exposed.
 */
export const resolveCourseWizardSurfaces = ({
    asyncPublicationEnabled,
    localizationEditorEnabled,
    step,
}: CourseWizardSurfaceFlags) => ({
    showPublicationPanel: asyncPublicationEnabled && (step === 1 || step === 3),
    showTranslationWorkspace: localizationEditorEnabled && step === 4,
    showLanguageStep: localizationEditorEnabled,
});
