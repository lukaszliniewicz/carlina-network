import type { FieldErrors } from 'react-hook-form';
import { confirmDialog, toast } from '@/shared/feedback';
import { type OutlineUnitView } from './plan/PlanOutline';
import { releasePayload, structurePayload, type OutlineState } from './plan/outlineModel';
import {
    advanceSyllabusToken,
    courseAfterStructureSave,
    isStructureRevisionConflict,
    planSaveInFlight,
    type SyllabusRevisionPair,
} from './plan/syllabusToken';
import { unitFacts } from './plan/unitSummary';
import { newOutlineKey, outlineKeyOf, type PendingStructure } from './plan/usePlanOutline';
import { useEffect, useCallback } from 'react';
import { getCourse, saveCourseStructure } from '@/api';
import type { Course } from '@/types';
import { normalizeCoverPosition } from '@/shared/media/coverPosition';
import { usesCatalogueCover } from '../../utils/catalogueImage';
import { normalizeUnitsOpen } from '../../utils/unitProgression';
import { getUserTimezone } from '@/shared/utils/timezone';
import { normalizeRecordingPlan } from '../../utils/recordingPlan';
import { getApiErrorCode, getApiErrorMessage } from '@/shared/utils/errors';
import { type CourseBasicFormValues, type CourseSyllabusFormValues } from './courseWizardTypes';
import { editorMediaTrack } from './courseEditorMedia';
import { useCourseAuthoringCommands } from './useCourseAuthoringCommands';
import { syllabusReplacementPayload } from './courseAuthoringPayloads';
import { duplicateSyllabusItem, syllabusFormValuesFromCourse } from './courseSyllabusFormValues';
import { ROOT, settings } from './courseWizardShared';
import type { CourseWizardPageProps } from './courseWizardTypes';
import type { useCourseWizardState } from './useCourseWizardState';
import type { useCourseWizardCourse } from './useCourseWizardCourse';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';

export function useCourseWizardSaving(
    ctx: CourseWizardPageProps &
        ReturnType<typeof useCourseWizardState> &
        ReturnType<typeof useCourseWizardCourse>,
) {
    const {
        minimumRevision,
        onEmbeddedStepChange,
        onCreated,
        navigate,
        queryClient,
        revisionCourseIdRef,
        resetCourseRevision,
        acceptCourseRevision,
        courseType,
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
        dirtyRef,
        id,
        rebaseBasic,
        resetSyllabus,
        getSyllabusValues,
        syllabusIsDirty,
        fields,
        remove,
        insert,
        setStep,
        createdId,
        setCreatedId,
        courseRevision,
        expandedSessions,
        setExpandedSessions,
        setUntitledNotice,
        setOpenZones,
        planSavedAt,
        setPlanSavedAt,
        setIsFormReady,
        setSyllabusHydration,
        pendingStructure,
        setPendingStructure,
        sectionsInFlight,
        setSectionsInFlight,
        planConflict,
        setPlanConflict,
        forcedHydration,
        setForcedHydration,
        courseZone,
        outline,
        effectiveStep,
        mediaTracks,
        mergeSavedPlanIds,
        course,
        refreshCourse,
    } = ctx;
    useEffect(() => {
        if (course) {
            // A background refresh must not replace unsaved text or silently
            // advance its conflict-check revision beneath the editor.
            if (
                revisionCourseIdRef.current === String(course.id) &&
                dirtyRef.current &&
                !structureSyncRef.current
            ) {
                mergeSavedPlanIds(course);
                return;
            }
            structureSyncRef.current = false;
            // A new section must hydrate from a snapshot that includes our last save,
            // rather than advancing the guard on an older form snapshot.
            if (Number(course.content_revision || 0) < minimumRevision) return;
            // The query payload is the authoritative form snapshot for this
            // course identity; hydrate the editor once that snapshot arrives.
            // Hydrate the fetched course snapshot; dirty forms keep their edits on refresh.
            setCreatedId(course.id);
            if (revisionCourseIdRef.current !== String(course.id))
                resetCourseRevision(course.content_revision, course.id);
            else acceptCourseRevision(course.content_revision, course.id);
            // The parent management workspace owns canonical module URLs.
            // A standalone edit route no longer exists after workspace
            // migration, so the editor must not discard its module.
            const canManageCourse = Boolean(course.capabilities?.can_manage_course);
            const canTranslate = Boolean(course.capabilities?.can_translate);
            if (!canManageCourse && !canTranslate) {
                toast.warning(
                    __('You do not have permission to edit this course.', 'iarf-network'),
                );
                navigate(`${ROOT}/courses`);
                return;
            }
            rebaseBasic({
                title: course.title,
                description: course.description || '',
                type: course.type,
                status: course.status,
                image_url: course.image_url || '',
                cover_mode: course.cover_mode || 'fixed',
                header_layout: course.header_layout || 'immersive',
                header_image_fit: course.header_image_fit || 'contain',
                image_position: normalizeCoverPosition(course.image_position),
                image_attachment_id: Number(course.image_attachment_id || 0),
                image_thumbnail_path: course.image_thumbnail_path || '',
                // The backend projects EFFECTIVE catalogue delivery fields, so a
                // fallback read carries the cover URL. Only a custom catalogue
                // image hydrates the identity triple; a fallback starts empty
                // so the card keeps tracking the cover. The stored card crop is
                // always independent and is never copied from the page crop.
                catalogue_image_url: usesCatalogueCover(course)
                    ? ''
                    : course.catalogue_image_url || '',
                catalogue_image_position: normalizeCoverPosition(
                    course.catalogue_image_position ?? course.image_position,
                ),
                catalogue_image_attachment_id: usesCatalogueCover(course)
                    ? 0
                    : Number(course.catalogue_image_attachment_id || 0),
                catalogue_image_thumbnail_path: usesCatalogueCover(course)
                    ? ''
                    : course.catalogue_image_thumbnail_path || '',
                access_mode:
                    course.access_mode ||
                    (course.requires_enrollment == 1 ? 'enrollment' : 'members'),
                show_in_library: course.show_in_library == 1,
                public_preview: course.public_preview == 1,
                units_open: normalizeUnitsOpen(course.units_open),
                enable_reminders: course.enable_reminders == 1,
                hour_before_reminder: course.hour_before_reminder == 1,
                is_completed: course.is_completed == 1,
                max_enrollment: course.max_enrollment,
                notify_participants:
                    course.notify_participants !== undefined
                        ? course.notify_participants == 1
                        : true,
                timezone: course.timezone || getUserTimezone(),
                recording_plan: normalizeRecordingPlan(course.recording_plan),
                source_language: course.source_language || 'en',
                manager_user_id: Number(course.manager_user_id || settings.user_id || 0),
                contributors: (course.contributors || [])
                    .filter((contributor) => contributor.role !== 'organiser')
                    .map((contributor) => ({
                        ...contributor,
                        role: contributor.role as Exclude<typeof contributor.role, 'organiser'>,
                    })),
                organisers: course.organisers?.length
                    ? course.organisers.map((contributor) => ({
                          ...contributor,
                          role: 'organiser' as const,
                      }))
                    : [],
            });
            const { items, course_materials } = syllabusFormValuesFromCourse(course);
            // A read never replaces unsaved edits, unless the member asked for that; it only adds ids.
            if (dirtyRef.current && !discardEditsRef.current) mergeSavedPlanIds(course);
            else {
                discardEditsRef.current = false;
                appliedPlanRef.current = null;
                resetSyllabus({ items, course_materials });
            }
            syllabusTokenRef.current = course.syllabus_revision || '';
            structureTokenRef.current = course.structure_revision || '';
            setSyllabusHydration((current) => current + 1);
            const reopen = Number(new URLSearchParams(window.location.search).get('open') || 0);
            if (
                reopen &&
                reopen !== reopenedUnitRef.current &&
                items.some((item) => Number(item.id) === reopen)
            ) {
                reopenedUnitRef.current = reopen;
                setExpandedSessions((current) => ({ ...current, [`id:${reopen}`]: true }));
                setOpenZones((current) => ({ ...current, [`id:${reopen}:texts`]: true }));
                scrollToUnitRef.current = `id:${reopen}`;
            }
            setIsFormReady(true);
        }
    }, [
        acceptCourseRevision,
        course,
        forcedHydration,
        id,
        minimumRevision,
        rebaseBasic,
        resetCourseRevision,
        resetSyllabus,
        mergeSavedPlanIds,
        navigate,
        appliedPlanRef,
        dirtyRef,
        discardEditsRef,
        reopenedUnitRef,
        revisionCourseIdRef,
        scrollToUnitRef,
        setCreatedId,
        setExpandedSessions,
        setIsFormReady,
        setOpenZones,
        setSyllabusHydration,
        structureSyncRef,
        structureTokenRef,
        syllabusTokenRef,
    ]);

    const {
        basicMutation,
        updateBasicMutation,
        saveSettingsMutation,
        deleteCourseMutation,
        syllabusMutation,
    } = useCourseAuthoringCommands({
        courseId: createdId,
        contentRevision: Number(courseRevision || course?.content_revision || 0),
        onCreated: (res) => {
            setCreatedId(res.id);
            resetCourseRevision(res.content_revision || 1, res.id);
            setStep(2);
            onEmbeddedStepChange?.(2);
            onCreated?.(res);
        },
        onBasicSaved: (response, values) => {
            rebaseBasic(values);
            acceptCourseRevision(response.content_revision, createdId);
            queryClient.invalidateQueries({ queryKey: ['lms-course', id] });
            toast.success(
                __(
                    'Course details saved. Publish when ready to update the participant view.',
                    'iarf-network',
                ),
            );
        },
        onSettingsSaved: (response, values) => {
            rebaseBasic(values);
            acceptCourseRevision(response.content_revision, createdId);
            void queryClient.invalidateQueries({ queryKey: ['lms-course', id] });
            toast.success(
                values.recording_plan !== normalizeRecordingPlan(course?.recording_plan)
                    ? __(
                          'Course settings saved. Publish when ready to update participant recording notices.',
                          'iarf-network',
                      )
                    : __('Course settings saved.', 'iarf-network'),
            );
        },
        onDeleted: () => navigate(`${ROOT}/courses`),
        syllabusRevision: () => syllabusTokenRef.current,
        structureRevision: () => structureTokenRef.current,
        onSyllabusConflict: () => setPlanConflict('plan'),
        onSyllabusSaved: (result) => {
            if ('cancelled' in result) return;
            if (result.applied_revision) syllabusTokenRef.current = result.applied_revision;
            if ('structure_revision' in result)
                structureTokenRef.current = result.structure_revision || '';
            setPlanConflict(null);
            acceptCourseRevision(result.content_revision, createdId);
            // With sections to save, the chain reads the course itself.
            if (!structureSnapshotRef.current)
                void queryClient.invalidateQueries({ queryKey: ['lms-course', id] });
            if (result.warnings?.length) {
                const firstWarning =
                    result.warnings[0]?.message ||
                    __(
                        'The syllabus saved with an external synchronization warning.',
                        'iarf-network',
                    );
                const suffix =
                    result.warnings.length > 1 ? ` (+${result.warnings.length - 1} more)` : '';
                toast.warning(`${firstWarning}${suffix}`);
            }
            // The baseline is the plan the server took, not the form as it stands: text typed
            // while the save was being answered stays unsaved until the next save.
            const applied = sentPlanRef.current ?? getSyllabusValues();
            sentPlanRef.current = null;
            appliedPlanRef.current = applied;
            resetSyllabus(applied, { keepValues: true });
            const sections = structureSnapshotRef.current;
            structureSnapshotRef.current = null;
            if (sections) void saveSections(sections);
            else {
                setPlanSavedAt(new Date());
                toast.success(__('Course plan saved.', 'iarf-network'));
            }
        },
    });

    const handleBasicSubmit = async (data: CourseBasicFormValues) => {
        if (effectiveStep === 3) {
            saveSettingsMutation.mutate(data);
            return;
        }
        if (createdId) {
            updateBasicMutation.mutate(data);
        } else {
            basicMutation.mutate(data);
        }
    };

    // A refused save says so. Only the title shows its own message; the other fields are named here.
    const handleBasicRefused = (errors: FieldErrors<CourseBasicFormValues>) => {
        const fields = Object.keys(errors)
            .filter((field) => field !== 'title')
            .map((field) => field.replace(/_/g, ' '));
        if (fields.length)
            toast.error(
                sprintf(
                    /* translators: %s: the list of fields that could not be saved. */
                    __('Nothing was saved. Please check: %s.', 'iarf-network'),
                    fields.join(', '),
                ),
            );
    };

    // Either half of "Save plan" running disables the plan controls: the
    // sections half runs fire-and-forget after the syllabus save succeeds,
    // and a second save in that window would send stale tokens.
    const sectionsSaving = sectionsInFlight || pendingStructure?.state === 'saving';
    const planSaveBusy = planSaveInFlight({
        syllabusPending: syllabusMutation.isPending,
        sectionsSaving,
    });

    const handleSyllabusSubmit = (data: CourseSyllabusFormValues) => {
        if (planSaveBusy) return;
        // A session without a title is not sent: it opens, and its title field says which one it is.
        const untitled = data.items.findIndex((item) => !String(item.title || '').trim());
        if (untitled >= 0) {
            const key = data.items[untitled].outline_key ?? '';
            setExpandedSessions((current) => ({ ...current, [key]: true }));
            outline.revealUnit(key);
            focusTitleOfRef.current = key;
            setUntitledNotice({
                key,
                message: sprintf(__('Session %d needs a title', 'iarf-network'), untitled + 1),
            });
            return;
        }
        structureSnapshotRef.current = outline.needsStructureSave() ? outline.state : null;
        releasesSnapshotRef.current =
            structureSnapshotRef.current && outline.releasesDirty ? outline.releasesByKey() : null;
        sentPlanRef.current = data;
        syllabusMutation.mutate(syllabusReplacementPayload(data, courseZone));
    };

    /**
     * The second half of "Save plan" where the course has sections: read the saved
     * plan for the new units' ids (the plan save returns none; the order is the one
     * just sent), hydrate the form from that read with the asked-for sections shown
     * as pending, then save the sections, fenced by the structure token the plan
     * save left behind. A refused sections save keeps them pending with a retry
     * that sends only the sections, never the plan again.
     */
    const sendSections = async (pending: PendingStructure, read?: Course) => {
        const courseKey = Number(createdId || course?.id || 0);
        try {
            const fresh = read ?? (await getCourse(String(id)));
            const result = await saveCourseStructure(courseKey, {
                sections: pending.sections,
                ...(pending.available_at ? { available_at: pending.available_at } : {}),
                expected_revision: Number(fresh.content_revision || 0),
                // The first attempt fences with the token the plan save left
                // behind; a retry (token dropped) fences with the fresh read's.
                ...(pending.structure_revision || fresh.structure_revision
                    ? {
                          expected_structure_revision:
                              pending.structure_revision || fresh.structure_revision,
                      }
                    : {}),
            });
            if (result.structure_revision) structureTokenRef.current = result.structure_revision;
            setPlanConflict(null);
            acceptCourseRevision(result.content_revision, createdId);
            structureSyncRef.current = true;
            queryClient.setQueryData(['lms-course', id], courseAfterStructureSave(fresh, result));
            setPendingStructure(null);
            setPlanSavedAt(new Date());
            void queryClient.invalidateQueries({ queryKey: ['lms-course', id] });
            toast.success(__('Course plan saved.', 'iarf-network'));
        } catch (error) {
            setPendingStructure({
                ...pending,
                state: 'failed',
                message: getApiErrorMessage(
                    error,
                    __('the sections could not be saved', 'iarf-network'),
                ),
            });
            // The plan is saved but its sections are not: say so in the
            // conflict panel. Retry (in the banner above) re-reads the
            // sections as they now stand and sends only these sections
            // against that fresh token; reloading discards them instead.
            if (isStructureRevisionConflict(getApiErrorCode(error))) setPlanConflict('sections');
        }
    };

    const saveSections = async (snapshot: OutlineState) => {
        setSectionsInFlight(true);
        try {
            let pending: PendingStructure;
            let fresh: Course;
            try {
                fresh = await getCourse(String(id));
                const ids = (fresh.syllabus ?? []).map((item) => Number(item.id));
                if (ids.length !== snapshot.order.length)
                    throw new Error(
                        __(
                            'the saved plan no longer matches the outline. Reload the page and set the sections again.',
                            'iarf-network',
                        ),
                    );
                const idOf = (key: string) => ids[snapshot.order.indexOf(key)] ?? null;
                const releases = releasesSnapshotRef.current;
                releasesSnapshotRef.current = null;
                pending = {
                    sections: structurePayload(snapshot, idOf),
                    ...(releases
                        ? { available_at: releasePayload(snapshot.order, idOf, releases) }
                        : {}),
                    ...(structureTokenRef.current
                        ? { structure_revision: structureTokenRef.current }
                        : {}),
                    state: 'saving',
                    message: '',
                };
                structureSyncRef.current = true;
                setPendingStructure(pending);
                queryClient.setQueryData(['lms-course', id], fresh);
            } catch (error) {
                toast.error(
                    sprintf(
                        /* translators: %s: the reason the sections could not be read. */
                        __('The plan is saved, but its sections are not: %s', 'iarf-network'),
                        getApiErrorMessage(
                            error,
                            __('the saved plan could not be read', 'iarf-network'),
                        ),
                    ),
                );
                return;
            }
            await sendSections(pending, fresh);
        } finally {
            setSectionsInFlight(false);
        }
    };

    const retrySections = async () => {
        if (!pendingStructure) return;
        // The author has seen the refusal: drop the stale token so the retry
        // fences with the fresh read's token. It still sends only the
        // sections, never the plan again.
        const pending: PendingStructure = {
            ...pendingStructure,
            structure_revision: undefined,
            state: 'saving',
            message: '',
        };
        setPlanConflict(null);
        setPendingStructure(pending);
        setSectionsInFlight(true);
        try {
            await sendSections(pending);
        } finally {
            setSectionsInFlight(false);
        }
    };

    const unitNoun =
        courseType === 'self-paced'
            ? { one: 'lesson', many: 'lessons' }
            : { one: 'session', many: 'sessions' };
    const textCounts = new Map<number, number>();
    for (const page of course?.structure?.pages ?? [])
        textCounts.set(page.syllabus_id, (textCounts.get(page.syllabus_id) ?? 0) + 1);
    const outlineUnits: OutlineUnitView[] = fields.map((field, index) => {
        const item = syllabusItems[index] || field;
        const unitId = Number(item.id || 0);
        return {
            key: outlineKeyOf(field),
            fieldKey: field.fieldId,
            index,
            title: String(item.title || ''),
            facts: unitFacts({
                item,
                dated: courseType !== 'self-paced',
                textCount: unitId ? (textCounts.get(unitId) ?? 0) : 0,
                hasRecording: unitId
                    ? Boolean(editorMediaTrack(mediaTracks, 'syllabus', unitId))
                    : false,
            }),
            expanded: Boolean(expandedSessions[outlineKeyOf(field)]),
        };
    });

    // After this page's own resource writes the syllabus token moves to the
    // write's after token, but only when the write started from the token the
    // plan holds. Otherwise another writable change landed in between (the
    // write's revision fence let it through), the held token stays stale and
    // the next save is refused with the conflict panel instead of adopting it.
    const advanceSyllabusTokenFromWrite = useCallback(
        (pair?: SyllabusRevisionPair) => {
            syllabusTokenRef.current = advanceSyllabusToken(syllabusTokenRef.current, pair);
        },
        [syllabusTokenRef],
    );
    const reloadPlan = async () => {
        setPlanConflict(null);
        setPendingStructure(null);
        await refreshCourse();
        // The next hydration replaces the form even though it holds unsaved changes.
        structureSyncRef.current = true;
        discardEditsRef.current = true;
        setForcedHydration((current) => current + 1);
    };

    // The plan step's state line: what a save would do now, or when the last one landed.
    const planSaveState = planSaveBusy
        ? 'Saving…'
        : planConflict === 'plan'
          ? __('Not saved: the plan changed elsewhere', 'iarf-network')
          : planConflict === 'sections'
            ? __('Sections not saved: they changed elsewhere', 'iarf-network')
            : pendingStructure?.state === 'failed'
              ? __('Sections not saved yet', 'iarf-network')
              : syllabusIsDirty || outline.dirty
                ? __('Unsaved changes', 'iarf-network')
                : planSavedAt
                  ? sprintf(
                        /* translators: %s: the time of the last save, such as 14:05. */
                        __('Saved %s', 'iarf-network'),
                        planSavedAt.toLocaleTimeString(displayLocale(), {
                            hour: '2-digit',
                            minute: '2-digit',
                        }),
                    )
                  : '';

    const addUnit = (sectionKey: string | null) => {
        const { key, insertAt } = outline.placeNewUnit(sectionKey);
        // Open the new unit and put the cursor in its title once it renders.
        setExpandedSessions((current) => ({ ...current, [key]: true }));
        focusTitleOfRef.current = key;
        insert(insertAt, {
            outline_key: key,
            title: '',
            description: '',
            start_time: '',
            generate_zoom: false,
            manual_zoom_url: '',
            library_sync_mode: 'owned',
            contributors: [],
        });
    };

    const deleteUnit = async (unit: OutlineUnitView) => {
        if (
            await confirmDialog({
                message:
                    unitNoun.one === 'lesson'
                        ? __('Delete this lesson?', 'iarf-network')
                        : __('Delete this session?', 'iarf-network'),
                confirmLabel:
                    unitNoun.one === 'lesson'
                        ? __('Delete lesson', 'iarf-network')
                        : __('Delete session', 'iarf-network'),
                tone: 'danger',
            })
        )
            remove(unit.index);
    };

    const duplicateSession = (index: number, sourceKey: string) => {
        const key = newOutlineKey();
        const { item, omitted } = duplicateSyllabusItem(getSyllabusValues(`items.${index}`), key);
        insert(index + 1, item);
        outline.joinSectionOf(sourceKey, key);
        if (omitted > 0) {
            toast.warning(
                __(
                    'Files are not copied with a duplicate. Add them to the copy again.',
                    'iarf-network',
                ),
            );
        }
    };

    return {
        handleBasicSubmit,
        handleBasicRefused,
        sectionsSaving,
        planSaveBusy,
        handleSyllabusSubmit,
        sendSections,
        saveSections,
        retrySections,
        unitNoun,
        textCounts,
        outlineUnits,
        advanceSyllabusTokenFromWrite,
        reloadPlan,
        planSaveState,
        addUnit,
        deleteUnit,
        duplicateSession,
        basicMutation,
        updateBasicMutation,
        saveSettingsMutation,
        deleteCourseMutation,
        syllabusMutation,
    };
}
