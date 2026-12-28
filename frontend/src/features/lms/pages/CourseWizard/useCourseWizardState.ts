import { type OutlineState } from './plan/outlineModel';
import { type PendingStructure } from './plan/usePlanOutline';
import { useState, useCallback, useRef } from 'react';
import { useForm, useFieldArray, useWatch } from 'react-hook-form';
import { useNavigate, useParams } from 'react-router';
import { useQueryClient } from '@tanstack/react-query';
import { getUserTimezone } from '@/shared/utils/timezone';
import { normalizeRecordingPlan } from '../../utils/recordingPlan';
import type { CourseResource } from '../../utils/courseResources';
import { zodResolver } from '@hookform/resolvers/zod';
import {
    courseBasicSchema,
    type CourseBasicFormValues,
    type CourseSyllabusFormValues,
    type CourseUploadState,
} from './courseWizardTypes';
import { settings } from './courseWizardShared';
import type {
    CourseMediaAdoptionTarget,
    CourseWizardPageProps,
    MaterialFieldPath,
} from './courseWizardTypes';

export function useCourseWizardState(ctx: CourseWizardPageProps) {
    const { initialStep, onRevision } = ctx;
    const { id } = useParams();
    const isEdit = !!id;
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const [step, setStep] = useState<number>(initialStep);
    const [createdId, setCreatedId] = useState<string | number | null>(id || null);
    const [courseRevision, setCourseRevision] = useState(0);
    const courseRevisionRef = useRef(0);
    const revisionCourseIdRef = useRef<string | null>(null);
    const resetCourseRevision = useCallback(
        (value: unknown, sourceCourseId: string | number) => {
            // The course is remembered at revision 0 too: a later read of it must not replace typed text.
            const next = Number(value || 0);
            revisionCourseIdRef.current = String(sourceCourseId);
            courseRevisionRef.current = next;
            setCourseRevision(next);
            if (next) onRevision?.(next);
        },
        [onRevision],
    );
    const acceptCourseRevision = useCallback(
        (value: unknown, sourceCourseId: string | number | null | undefined) => {
            const next = Number(value || 0);
            const courseKey =
                sourceCourseId === null || sourceCourseId === undefined
                    ? ''
                    : String(sourceCourseId);
            if (!next || !courseKey) return;
            // A mismatched owner is a stale response. Course changes reset through
            // resetCourseRevision() in the course-identity effect only.
            if (revisionCourseIdRef.current !== courseKey) return;
            if (next <= courseRevisionRef.current) return;
            courseRevisionRef.current = next;
            setCourseRevision(next);
            onRevision?.(next);
        },
        [onRevision],
    );
    const [showMedia, setShowMedia] = useState(false);
    const [mediaTarget, setMediaTarget] = useState<'cover' | 'catalogue'>('cover');
    const [showUserSearch, setShowUserSearch] = useState(false);
    const [expandedSessions, setExpandedSessions] = useState<Record<string, boolean>>({});
    // The session that a save would not send, with the words its title field shows.
    const [untitledNotice, setUntitledNotice] = useState<{ key: string; message: string } | null>(
        null,
    );
    // A unit's open parts (description, recording, texts, materials, more), by outline key.
    const [openZones, setOpenZones] = useState<Record<string, boolean>>({});
    // When the plan (and its sections) last saved in this visit, for the step's state line.
    const [planSavedAt, setPlanSavedAt] = useState<Date | null>(null);
    const [isFormReady, setIsFormReady] = useState(!isEdit);
    const [uploadState, setUploadState] = useState<CourseUploadState>({
        gdrive: 0,
        youtube: 0,
    });
    const [youtubeMetadataDrafts, setYoutubeMetadataDrafts] = useState<
        Record<string, { title: string; description: string }>
    >({});
    const [recordingAnnouncementDrafts, setRecordingAnnouncementDrafts] = useState<
        Record<string, boolean>
    >({});
    const [driveAdoptionTarget, setDriveAdoptionTarget] =
        useState<CourseMediaAdoptionTarget | null>(null);

    const updateYoutubeMetadataDraft = (
        key: string,
        field: 'title' | 'description',
        value: string,
        defaults: { title: string; description: string },
    ) =>
        setYoutubeMetadataDrafts((current) => ({
            ...current,
            [key]: { ...(current[key] || defaults), [field]: value },
        }));

    const toggleSession = (sessionId: string) => {
        setExpandedSessions((previous) => ({
            ...previous,
            [sessionId]: !previous[sessionId],
        }));
    };

    // The defaults are the form's baseline: a course read or a save sets them, and the preset
    // organiser joins them without making the form edited (see rebaseBasicFields).
    const basicDefaults: CourseBasicFormValues = {
        title: '',
        description: '',
        type: 'live',
        status: 'draft',
        image_url: '',
        cover_mode: 'fixed',
        header_layout: 'immersive',
        header_image_fit: 'contain',
        image_attachment_id: 0,
        image_thumbnail_path: '',
        image_position: { x: 50, y: 50 },
        catalogue_image_url: '',
        catalogue_image_attachment_id: 0,
        catalogue_image_thumbnail_path: '',
        catalogue_image_position: { x: 50, y: 50 },
        access_mode: 'members',
        show_in_library: false,
        public_preview: false,
        units_open: 'all',
        hour_before_reminder: false,
        is_completed: false,
        max_enrollment: 0,
        notify_participants: true,
        recording_plan: 'unspecified',
        timezone: getUserTimezone(),
        source_language: 'en',
        manager_user_id: settings.user_id || 0,
        contributors: [],
        organisers: [],
    };
    const basicBaselineRef = useRef<CourseBasicFormValues>(basicDefaults);
    const {
        register: registerBasic,
        handleSubmit: submitBasic,
        setValue: setBasicValue,
        reset: resetBasic,
        getValues: getBasicValues,
        getFieldState: getBasicFieldState,
        control: basicControl,
        formState: { errors: basicErrors, isDirty: basicIsDirty },
    } = useForm<CourseBasicFormValues>({
        resolver: zodResolver(courseBasicSchema),
        defaultValues: basicDefaults,
    });
    // Sets the saved values, which the form is then measured against.
    const rebaseBasic = useCallback(
        (values: CourseBasicFormValues) => {
            basicBaselineRef.current = values;
            resetBasic(values);
        },
        [resetBasic],
    );
    // Adds values to the saved baseline without making them edits. A field the author has changed keeps its value.
    const rebaseBasicFields = useCallback(
        (fields: Partial<CourseBasicFormValues>) => {
            const next = { ...basicBaselineRef.current, ...fields };
            basicBaselineRef.current = next;
            resetBasic(next, { keepDirtyValues: true, keepErrors: true, keepTouched: true });
        },
        [resetBasic],
    );
    const imageUrl = useWatch({ control: basicControl, name: 'image_url' });
    const imagePosition = useWatch({ control: basicControl, name: 'image_position' });
    const coverMode = useWatch({ control: basicControl, name: 'cover_mode' });
    const remindersOn = useWatch({ control: basicControl, name: 'enable_reminders' });
    const headerLayout = useWatch({ control: basicControl, name: 'header_layout' });
    const headerImageFit = useWatch({ control: basicControl, name: 'header_image_fit' });
    const followsSessions = coverMode === 'schedule';
    const coverPreviewFit: 'contain' | 'cover' =
        headerLayout === 'split' && headerImageFit !== 'cover' ? 'contain' : 'cover';
    const coverPreviewAspectRatio = headerLayout === 'split' ? 4 / 3 : 3;
    const catalogueImageUrl = useWatch({ control: basicControl, name: 'catalogue_image_url' });
    const catalogueImagePosition = useWatch({
        control: basicControl,
        name: 'catalogue_image_position',
    });
    const [positioningCover, setPositioningCover] = useState(false);
    const [positioningCatalogue, setPositioningCatalogue] = useState(false);
    const courseType = useWatch({ control: basicControl, name: 'type' });
    const unitsOpen = useWatch({ control: basicControl, name: 'units_open' });
    const accessMode = useWatch({ control: basicControl, name: 'access_mode' });
    const recordingPlan = normalizeRecordingPlan(
        useWatch({ control: basicControl, name: 'recording_plan' }),
    );
    const currentTimezone = useWatch({ control: basicControl, name: 'timezone' });
    const sourceLanguageValue = useWatch({ control: basicControl, name: 'source_language' });
    const basicContributors = useWatch({ control: basicControl, name: 'contributors' }) || [];

    const {
        control,
        register: registerSyllabus,
        handleSubmit: submitSyllabus,
        reset: resetSyllabus,
        getValues: getSyllabusValues,
        setValue: setSyllabusValue,
        setFocus: setSyllabusFocus,
        formState: { isDirty: syllabusIsDirty },
    } = useForm<CourseSyllabusFormValues>({
        defaultValues: { items: [], course_materials: [] },
    });
    const { fields, remove, insert, move } = useFieldArray({
        control,
        name: 'items',
        keyName: 'fieldId',
    });
    const [syllabusHydration, setSyllabusHydration] = useState(0);
    const [pendingStructure, setPendingStructure] = useState<PendingStructure | null>(null);
    // The sections half of a plan save is in flight, from the fresh read that
    // opens it until the structure save lands or refuses. Save plan stays
    // disabled meanwhile: a second save would send the pre-save tokens.
    const [sectionsInFlight, setSectionsInFlight] = useState(false);
    const structureSnapshotRef = useRef<OutlineState | null>(null);
    /** Release dates taken with the outline snapshot, when they changed (P10). */
    const releasesSnapshotRef = useRef<Record<string, string | null> | null>(null);
    const focusTitleOfRef = useRef<string | null>(null);
    // The syllabus token the form holds (course read `syllabus_revision`), kept current through
    // this page's own resource writes and saves, and sent with a plan save.
    const syllabusTokenRef = useRef('');
    // The sections token the outline holds (course read `structure_revision`), refreshed by
    // each plan save and sent with the plan save and the structure save after it.
    const structureTokenRef = useRef('');
    // A save refused because the plan changed elsewhere ('plan'), or its sections did
    // ('sections' after the plan itself saved); a reload hydrates despite the form.
    const [planConflict, setPlanConflict] = useState<'plan' | 'sections' | null>(null);
    const [forcedHydration, setForcedHydration] = useState(0);
    // `?open=<unit id>`: back from a unit's text, that unit opens again at its Texts, once.
    const reopenedUnitRef = useRef(0);
    const scrollToUnitRef = useRef<string | null>(null);
    const structureSyncRef = useRef(false);
    // The member chose the saved plan over the edits in the form: the next hydration replaces them.
    const discardEditsRef = useRef(false);
    // The plan the last save sent, and the plan the server took once that save succeeded. The
    // next read of the saved plan pairs its unit ids with the applied plan (mergeSavedPlanIds).
    const sentPlanRef = useRef<CourseSyllabusFormValues | null>(null);
    const appliedPlanRef = useRef<CourseSyllabusFormValues | null>(null);
    const { fields: materialFields, remove: removeMaterial } = useFieldArray({
        control,
        name: 'course_materials',
        keyName: 'fieldId',
    });
    const syllabusItems = useWatch({ control, name: 'items' }) || [];
    const courseMaterials = useWatch({ control, name: 'course_materials' }) || [];
    const retainResource = (path: MaterialFieldPath, resource: CourseResource) => {
        const current = getSyllabusValues(path) || [];
        if (current.some((item) => Number(item.id) === resource.id)) return;
        setSyllabusValue(
            path,
            [...current, { ...resource, context: resource.url ? 'link' : 'resource' }],
            { shouldDirty: true },
        );
    };
    const removeSavedResource = (path: MaterialFieldPath, resourceId: number) => {
        setSyllabusValue(
            path,
            (getSyllabusValues(path) || []).filter((item) => Number(item.id) !== resourceId),
            { shouldDirty: true },
        );
    };

    const [subtitleBusy, setSubtitleBusy] = useState(false);
    const dirtyRef = useRef(false);
    // Files being sent for this course: a running upload counts as unsaved work.
    const [activeUploads, setActiveUploads] = useState(0);
    // The form's own unsaved edits, without a file being sent.
    const formDirtyRef = useRef(false);

    return {
        isEdit,
        navigate,
        queryClient,
        courseRevisionRef,
        revisionCourseIdRef,
        resetCourseRevision,
        acceptCourseRevision,
        updateYoutubeMetadataDraft,
        toggleSession,
        imageUrl,
        imagePosition,
        coverMode,
        remindersOn,
        headerLayout,
        headerImageFit,
        followsSessions,
        coverPreviewFit,
        coverPreviewAspectRatio,
        catalogueImageUrl,
        catalogueImagePosition,
        courseType,
        unitsOpen,
        accessMode,
        recordingPlan,
        currentTimezone,
        sourceLanguageValue,
        basicContributors,
        structureSnapshotRef,
        releasesSnapshotRef,
        focusTitleOfRef,
        syllabusTokenRef,
        structureTokenRef,
        reopenedUnitRef,
        scrollToUnitRef,
        structureSyncRef,
        discardEditsRef,
        sentPlanRef,
        appliedPlanRef,
        syllabusItems,
        courseMaterials,
        retainResource,
        removeSavedResource,
        dirtyRef,
        activeUploads,
        setActiveUploads,
        formDirtyRef,
        id,
        registerBasic,
        submitBasic,
        setBasicValue,
        rebaseBasic,
        rebaseBasicFields,
        getBasicValues,
        getBasicFieldState,
        basicControl,
        basicErrors,
        basicIsDirty,
        control,
        registerSyllabus,
        submitSyllabus,
        resetSyllabus,
        getSyllabusValues,
        setSyllabusValue,
        setSyllabusFocus,
        syllabusIsDirty,
        fields,
        remove,
        insert,
        move,
        materialFields,
        removeMaterial,
        step,
        setStep,
        createdId,
        setCreatedId,
        courseRevision,
        setCourseRevision,
        showMedia,
        setShowMedia,
        mediaTarget,
        setMediaTarget,
        showUserSearch,
        setShowUserSearch,
        expandedSessions,
        setExpandedSessions,
        untitledNotice,
        setUntitledNotice,
        openZones,
        setOpenZones,
        planSavedAt,
        setPlanSavedAt,
        isFormReady,
        setIsFormReady,
        uploadState,
        setUploadState,
        youtubeMetadataDrafts,
        setYoutubeMetadataDrafts,
        recordingAnnouncementDrafts,
        setRecordingAnnouncementDrafts,
        driveAdoptionTarget,
        setDriveAdoptionTarget,
        positioningCover,
        setPositioningCover,
        positioningCatalogue,
        setPositioningCatalogue,
        syllabusHydration,
        setSyllabusHydration,
        pendingStructure,
        setPendingStructure,
        sectionsInFlight,
        setSectionsInFlight,
        planConflict,
        setPlanConflict,
        forcedHydration,
        setForcedHydration,
        subtitleBusy,
        setSubtitleBusy,
    };
}
