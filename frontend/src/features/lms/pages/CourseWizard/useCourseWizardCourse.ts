import { confirmDialog } from '@/shared/feedback';
import {
    unsavedCoursePrompt,
    uploadAndFormLeavePrompt,
    uploadLeavePrompt,
} from './courseWizardShared';
import { defaultOrganiserRows } from './organiserDefaults';
import { outlineKeyOf, usePlanOutline } from './plan/usePlanOutline';
import { useEffect, useCallback, useRef } from 'react';
import { useQuery } from '@tanstack/react-query';
import { getContentLanguages, getCourse, getCourseMediaTracks, getLmsSettings } from '@/api';
import type { ContentLanguage, Course } from '@/types';
import { getUserTimezone } from '@/shared/utils/timezone';
import { normalizeRecordingPlan } from '../../utils/recordingPlan';
import { resolveCourseWizardSurfaces } from './featureSurfaces';
import { type CourseSyllabusFormValues } from './courseWizardTypes';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import type { CourseWizardPageProps } from './courseWizardTypes';
import type { useCourseWizardState } from './useCourseWizardState';
import { __ } from '@/shared/i18n/wordpress';

const LANGUAGES = [
    { code: 'en', name: 'English' },
    { code: 'es', name: 'Spanish' },
    { code: 'fr', name: 'French' },
    { code: 'de', name: 'German' },
    { code: 'it', name: 'Italian' },
    { code: 'pt', name: 'Portuguese' },
    { code: 'ja', name: 'Japanese' },
    { code: 'zh', name: 'Chinese' },
    { code: 'hi', name: 'Hindi' },
    { code: 'pl', name: 'Polish' },
    { code: 'nl', name: 'Dutch' },
];

export function useCourseWizardCourse(
    ctx: CourseWizardPageProps & ReturnType<typeof useCourseWizardState>,
) {
    const {
        onEmbeddedStepChange,
        onDirtyChange,
        isEdit,
        currentTimezone,
        sourceLanguageValue,
        focusTitleOfRef,
        scrollToUnitRef,
        appliedPlanRef,
        dirtyRef,
        activeUploads,
        formDirtyRef,
        onUploadingChange,
        id,
        setBasicValue,
        getBasicFieldState,
        basicIsDirty,
        resetSyllabus,
        getSyllabusValues,
        setSyllabusFocus,
        syllabusIsDirty,
        fields,
        move,
        step,
        setStep,
        createdId,
        expandedSessions,
        syllabusHydration,
        pendingStructure,
        subtitleBusy,
        isFormReady,
        getBasicValues,
        rebaseBasicFields,
    } = ctx;
    const {
        data: course,
        isError: courseLoadFailed,
        refetch: refreshCourse,
    } = useQuery({
        queryKey: ['lms-course', id],
        queryFn: () => {
            if (!id)
                throw new Error(__('A course ID is required to load the course.', 'iarf-network'));
            return getCourse(id);
        },
        enabled: isEdit,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });
    // Every date in the plan is typed, shown and saved in this zone.
    const courseZone = currentTimezone || course?.timezone || getUserTimezone();
    const wasPublished = Number(course?.published_revision ?? 0) > 0;
    useEffect(() => {
        const key = focusTitleOfRef.current;
        if (!key) return;
        const index = fields.findIndex((field) => outlineKeyOf(field) === key);
        if (index < 0) return;
        focusTitleOfRef.current = null;
        setSyllabusFocus(`items.${index}.title`);
    }, [fields, expandedSessions, setSyllabusFocus, focusTitleOfRef]);
    useEffect(() => {
        const key = scrollToUnitRef.current;
        if (!key) return;
        const field = fields.find((candidate) => outlineKeyOf(candidate) === key);
        const body = field && document.getElementById(`session-${field.fieldId}`);
        if (!body) return;
        scrollToUnitRef.current = null;
        body.parentElement?.scrollIntoView({ block: 'start' });
    }, [fields, expandedSessions, scrollToUnitRef]);
    const outline = usePlanOutline({
        fields,
        move,
        structure: course?.structure,
        hydration: syllabusHydration,
        pending: pendingStructure,
    });
    useEffect(() => {
        formDirtyRef.current =
            basicIsDirty ||
            syllabusIsDirty ||
            subtitleBusy ||
            outline.dirty ||
            pendingStructure !== null;
        dirtyRef.current = formDirtyRef.current || activeUploads > 0;
        onDirtyChange?.(dirtyRef.current);
    }, [
        basicIsDirty,
        syllabusIsDirty,
        subtitleBusy,
        outline.dirty,
        pendingStructure,
        activeUploads,
        onDirtyChange,
        dirtyRef,
        formDirtyRef,
    ]);
    useEffect(() => {
        onUploadingChange?.(activeUploads > 0);
        return () => onUploadingChange?.(false);
    }, [activeUploads, onUploadingChange]);
    // An unmounted editor has nothing unsaved left for its owner to guard.
    useEffect(() => () => onDirtyChange?.(false), [onDirtyChange]);
    const workspaceDirty =
        basicIsDirty ||
        syllabusIsDirty ||
        subtitleBusy ||
        outline.dirty ||
        pendingStructure !== null;
    const { data: lmsFeatureSettings } = useQuery({
        queryKey: ['lms-settings'],
        queryFn: () => getLmsSettings(),
        staleTime: NETWORK_QUERY_STALE_TIME.static,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });
    const recordingDefaultInitializedRef = useRef(false);
    useEffect(() => {
        if (isEdit || recordingDefaultInitializedRef.current || !lmsFeatureSettings) return;
        recordingDefaultInitializedRef.current = true;
        if (!getBasicFieldState('recording_plan').isDirty)
            setBasicValue(
                'recording_plan',
                normalizeRecordingPlan(lmsFeatureSettings.recording_plan_default),
            );
    }, [isEdit, lmsFeatureSettings, getBasicFieldState, setBasicValue]);
    // The preset organiser is a baseline, not an edit. It is listed once the form holds a course read
    // (or is new) and the settings have arrived, unless the author has changed the field. A later read
    // (syllabusHydration moves) that brings no organisers lists it again.
    useEffect(() => {
        if (!isFormReady || !lmsFeatureSettings) return;
        const organisers = defaultOrganiserRows(lmsFeatureSettings.default_organiser);
        if (!organisers.length || getBasicFieldState('organisers').isDirty) return;
        if (getBasicValues('organisers')?.length) return;
        rebaseBasicFields({ organisers });
    }, [
        isFormReady,
        lmsFeatureSettings,
        syllabusHydration,
        getBasicFieldState,
        getBasicValues,
        rebaseBasicFields,
    ]);
    const { data: contentLanguages = [] } = useQuery({
        queryKey: ['lms-content-languages'],
        queryFn: () => getContentLanguages().catch((): ContentLanguage[] => []),
        staleTime: NETWORK_QUERY_STALE_TIME.static,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });
    const sourceLanguageOptions = (() => {
        const languageRegistry: ContentLanguage[] = contentLanguages.length
            ? contentLanguages
            : LANGUAGES.map((language) => ({
                  code: language.code,
                  english_name: language.name,
              }));
        const options = languageRegistry
            .map((language) => ({
                code: language.code || language.language_code || language.language,
                name:
                    language.native_name ||
                    language.english_name ||
                    language.label ||
                    language.code ||
                    language.language_code,
            }))
            .filter((language): language is { code: string; name: string } =>
                Boolean(language.code && language.name),
            );
        if (
            sourceLanguageValue &&
            !options.some((language) => language.code === sourceLanguageValue)
        ) {
            options.push({
                code: sourceLanguageValue,
                name: `${sourceLanguageValue} (disabled)`,
            });
        }
        return options;
    })();
    const localizationEditorEnabled = Boolean(
        course?.feature_flags?.localization_editor ??
        lmsFeatureSettings?.localization_editor_enabled,
    );
    const asyncPublicationEnabled = Boolean(
        course?.feature_flags?.async_publication ?? lmsFeatureSettings?.async_publication_enabled,
    );
    const isTranslationOnly = Boolean(
        course?.capabilities?.can_translate && !course?.capabilities?.can_manage_course,
    );
    const effectiveStep = isTranslationOnly ? 4 : step;
    const wizardSurfaces = resolveCourseWizardSurfaces({
        asyncPublicationEnabled,
        localizationEditorEnabled,
        step: effectiveStep,
    });
    const mediaCourseId = Number(createdId || course?.id || 0);
    const mediaQuery = useQuery({
        queryKey: ['lms-course-media-tracks', mediaCourseId],
        queryFn: () => getCourseMediaTracks(mediaCourseId, { silent: true }),
        enabled: mediaCourseId > 0 && !isTranslationOnly && localizationEditorEnabled,
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        refetchOnWindowFocus: false,
        refetchOnReconnect: false,
    });
    const mediaTracks = mediaQuery.isError
        ? []
        : mediaQuery.data?.media_tracks || course?.media_tracks || [];

    const selectWizardStep = useCallback(
        async (nextStep: number) => {
            if (nextStep > 1 && !createdId) return;
            const uploading = activeUploads > 0;
            if (
                (uploading || formDirtyRef.current) &&
                !(await confirmDialog(
                    uploading
                        ? formDirtyRef.current
                            ? uploadAndFormLeavePrompt()
                            : uploadLeavePrompt()
                        : unsavedCoursePrompt(),
                ))
            )
                return;
            setStep(nextStep);
            onEmbeddedStepChange?.(nextStep as 1 | 2 | 3 | 4);
        },
        [createdId, onEmbeddedStepChange, formDirtyRef, setStep, activeUploads],
    );

    /**
     * A read of the saved plan after a plan save. A unit that already had an id keeps it,
     * whatever order the read lists the units in. The saved ids that no sent unit had are the
     * units the server created: they go in order to the sent units without an id, and only when
     * there are as many of each. The form keeps what is typed since the save; the saved plan
     * becomes its baseline, so only those edits count as unsaved.
     */
    const mergeSavedPlanIds = useCallback(
        (saved: Course) => {
            const applied = appliedPlanRef.current;
            if (!applied) return;
            appliedPlanRef.current = null;
            const sentIds = new Set(
                applied.items.map((item) => Number(item.id || 0)).filter(Boolean),
            );
            const createdIds = (saved.syllabus ?? [])
                .map((item) => Number(item.id || 0))
                .filter((id) => id && !sentIds.has(id));
            const unsent = applied.items.filter((item) => !Number(item.id || 0));
            const idByKey = new Map<string | undefined, number>();
            applied.items.forEach((item) => {
                if (Number(item.id || 0)) idByKey.set(item.outline_key, Number(item.id));
            });
            if (createdIds.length === unsent.length)
                unsent.forEach((item, index) => idByKey.set(item.outline_key, createdIds[index]));
            const current = getSyllabusValues();
            const withIds: CourseSyllabusFormValues = {
                ...current,
                items: current.items.map((item) => {
                    const id = idByKey.get(item.outline_key);
                    return id && Number(item.id) !== id ? { ...item, id } : item;
                }),
            };
            resetSyllabus(
                {
                    ...applied,
                    items: applied.items.map((item) => {
                        const id = idByKey.get(item.outline_key);
                        return id ? { ...item, id } : item;
                    }),
                },
                { keepValues: true },
            );
            // The values are reset explicitly so the unit rows pick up their ids; the saved plan
            // stays the baseline, so only what is typed since the save counts as unsaved.
            resetSyllabus(withIds, { keepDefaultValues: true });
        },
        [getSyllabusValues, resetSyllabus, appliedPlanRef],
    );

    return {
        courseZone,
        wasPublished,
        outline,
        workspaceDirty,
        recordingDefaultInitializedRef,
        sourceLanguageOptions,
        localizationEditorEnabled,
        asyncPublicationEnabled,
        isTranslationOnly,
        effectiveStep,
        wizardSurfaces,
        mediaCourseId,
        mediaQuery,
        mediaTracks,
        selectWizardStep,
        mergeSavedPlanIds,
        course,
        courseLoadFailed,
        refreshCourse,
        lmsFeatureSettings,
        contentLanguages,
    };
}
