import { useMutation } from '@tanstack/react-query';
import {
    createCourse,
    updateCourse,
    deleteCourse,
    previewCourseSyllabus,
    updateCourseSyllabus,
    type CourseCreateResponse,
    type CourseWriteResponse,
    type LmsSuccessResponse,
    type CourseSyllabusReplacementInput,
    type CourseSyllabusSaveResponse,
} from '@/api';
import { confirmDialog, toast } from '@/shared/feedback';
import { getApiErrorCode, getApiErrorMessage } from '@/shared/utils/errors';
import type { CourseBasicFormValues } from './courseWizardTypes';
import { isSyllabusSaveConflict } from './plan/syllabusToken';
import { prepareDraftCoursePayload } from './courseAuthoringPayloads';
import { __, sprintf } from '@/shared/i18n/wordpress';

type CourseSyllabusMutationResult = CourseSyllabusSaveResponse | { cancelled: true };

interface CourseAuthoringCommandOptions {
    courseId: string | number | null;
    contentRevision: number;
    onCreated: (response: CourseCreateResponse) => void;
    onBasicSaved: (response: CourseWriteResponse, values: CourseBasicFormValues) => void;
    onSettingsSaved: (response: CourseWriteResponse, values: CourseBasicFormValues) => void;
    onDeleted: () => void;
    onSyllabusSaved: (response: CourseSyllabusMutationResult) => void;
    /**
     * The syllabus token the form was loaded from (course read `syllabus_revision`), kept
     * current through the page's own writes. Sent with the save, so a form loaded before
     * someone else's save is refused instead of replacing their work.
     */
    syllabusRevision?: () => string;
    /**
     * The sections token the outline was built from (course read
     * `structure_revision`), refreshed from each plan save's response. Sent
     * with the save, so a plan over sections changed elsewhere is refused.
     */
    structureRevision?: () => string;
    /** A refused save because the plan changed elsewhere: shown as a panel, not a toast. */
    onSyllabusConflict?: () => void;
}

// Request and preview/confirmation ownership. The page retains form baselines,
// revision acceptance and navigation after successful commands.
export function useCourseAuthoringCommands({
    courseId,
    contentRevision,
    onCreated,
    onBasicSaved,
    onSettingsSaved,
    onDeleted,
    onSyllabusSaved,
    syllabusRevision,
    structureRevision,
    onSyllabusConflict,
}: CourseAuthoringCommandOptions) {
    const basicMutation = useMutation<CourseCreateResponse, Error, CourseBasicFormValues>({
        mutationFn: (data) => createCourse(prepareDraftCoursePayload(data)),
        onSuccess: onCreated,
        onError: (error) =>
            toast.error(getApiErrorMessage(error, __('Failed to create course', 'iarf-network'))),
    });

    const updateBasicMutation = useMutation<CourseWriteResponse, Error, CourseBasicFormValues>({
        mutationFn: (data) =>
            updateCourse(courseId || 0, {
                ...prepareDraftCoursePayload(data),
                expected_revision: contentRevision,
            }),
        onSuccess: onBasicSaved,
        onError: (error) =>
            toast.error(getApiErrorMessage(error, __('Failed to update course', 'iarf-network'))),
    });

    const saveSettingsMutation = useMutation<CourseWriteResponse, Error, CourseBasicFormValues>({
        mutationFn: (data) =>
            updateCourse(courseId || 0, {
                ...prepareDraftCoursePayload(data),
                expected_revision: contentRevision,
            }),
        onSuccess: onSettingsSaved,
        onError: (error) =>
            toast.error(getApiErrorMessage(error, __('Failed to save settings', 'iarf-network'))),
    });

    const deleteCourseMutation = useMutation<LmsSuccessResponse, Error, void>({
        mutationFn: () => deleteCourse(courseId || 0),
        onSuccess: onDeleted,
        onError: (error) =>
            toast.error(getApiErrorMessage(error, __('Failed to delete course', 'iarf-network'))),
    });

    const syllabusMutation = useMutation<
        CourseSyllabusMutationResult,
        Error,
        CourseSyllabusReplacementInput
    >({
        mutationFn: async (data) => {
            const activeCourseId = courseId;
            if (activeCourseId === null) {
                throw new Error(
                    __('Save the course before updating its syllabus.', 'iarf-network'),
                );
            }
            const preview = await previewCourseSyllabus(activeCourseId, data);
            if (preview?.summary?.delete > 0) {
                const confirmed = await confirmDialog({
                    title: __('Apply syllabus replacement?', 'iarf-network'),
                    message: sprintf(
                        __(
                            'This replacement deletes %d existing syllabus item(s) and their linked resources. Continue?',
                            'iarf-network',
                        ),
                        preview.summary.delete,
                    ),
                    confirmLabel: __('Apply replacement', 'iarf-network'),
                    tone: 'danger',
                });
                if (!confirmed) return { cancelled: true };
            }
            return updateCourseSyllabus(activeCourseId, {
                ...data,
                expected_revision: Number(preview?.content_revision || contentRevision),
                // The form's own token when the read carried one; otherwise the preview's,
                // which fences only the moment between preview and save.
                ...(syllabusRevision?.() || preview?.current_revision || preview?.syllabus_revision
                    ? {
                          expected_syllabus_revision:
                              syllabusRevision?.() ||
                              preview.current_revision ||
                              preview.syllabus_revision,
                      }
                    : {}),
                ...(structureRevision?.() || preview?.structure_revision
                    ? {
                          expected_structure_revision:
                              structureRevision?.() || preview.structure_revision || undefined,
                      }
                    : {}),
            });
        },
        onSuccess: onSyllabusSaved,
        onError: (error) => {
            if (onSyllabusConflict && isSyllabusSaveConflict(getApiErrorCode(error))) {
                onSyllabusConflict();
                return;
            }
            toast.error(getApiErrorMessage(error, __('Failed to save syllabus', 'iarf-network')));
        },
    });

    return {
        basicMutation,
        updateBasicMutation,
        saveSettingsMutation,
        deleteCourseMutation,
        syllabusMutation,
    };
}
