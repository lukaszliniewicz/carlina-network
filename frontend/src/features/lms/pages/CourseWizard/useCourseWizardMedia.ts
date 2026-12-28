import { confirmDialog, toast } from '@/shared/feedback';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import React, { useCallback, useRef } from 'react';
import axios from 'axios';
import { useMutation } from '@tanstack/react-query';
import {
    deleteCourseMediaTrack,
    getCourseMediaTracks,
    adoptCourseMediaDriveFile,
    type MediaLibraryItem,
} from '@/api';
import type { CourseMediaUploadResponse } from '@/types';
import {
    normalizeYouTubeDescription,
    normalizeYouTubeTitle,
    youtubeDescriptionDefault,
} from './components/youtubeMetadata';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { youtubeVideoId } from '@/shared/utils/activityVideo';
import { type CourseDirectUploadInput, type CourseDirectUploadResult } from './courseWizardTypes';
import { useLmsConnectionsQuery } from '@/features/lms/useLmsConnections';
import { forgetStartedUploads, hasStartedUpload } from './courseMediaTransfer';
import { uploadCourseMedia } from './courseMediaUpload';
import { canStartDriveAdoption } from './driveAdoptionPolicy';
import {
    DRIVE_ADOPTION_DIRTY_MESSAGE,
    uploadAndFormLeavePrompt,
    uploadLeavePrompt,
} from './courseWizardShared';
import type {
    CourseMediaAdoptionContext,
    CourseMediaAdoptionTarget,
    CourseWizardPageProps,
} from './courseWizardTypes';
import type { useCourseWizardState } from './useCourseWizardState';
import type { useCourseWizardCourse } from './useCourseWizardCourse';
import type { useCourseWizardSaving } from './useCourseWizardSaving';
import { __, sprintf } from '@/shared/i18n/wordpress';

export function useCourseWizardMedia(
    ctx: CourseWizardPageProps &
        ReturnType<typeof useCourseWizardState> &
        ReturnType<typeof useCourseWizardCourse> &
        ReturnType<typeof useCourseWizardSaving>,
) {
    // Undefined while the settings are not known: the upload then tries YouTube and reports a refusal.
    const connections = useLmsConnectionsQuery().data?.connections;
    const {
        queryClient,
        courseRevisionRef,
        acceptCourseRevision,
        sourceLanguageValue,
        syllabusItems,
        id,
        setBasicValue,
        getBasicValues,
        basicIsDirty,
        syllabusIsDirty,
        fields,
        createdId,
        courseRevision,
        setShowMedia,
        mediaTarget,
        setUploadState,
        setActiveUploads,
        formDirtyRef,
        youtubeMetadataDrafts,
        setDriveAdoptionTarget,
        course,
    } = ctx;
    const directUploadAbortRef = useRef<AbortController | null>(null);
    const stopDirectUpload = useCallback(() => directUploadAbortRef.current?.abort(), []);
    const directUploadMutation = useMutation<
        CourseDirectUploadResult,
        Error,
        CourseDirectUploadInput
    >({
        mutationFn: (input) => {
            const courseId = Number(createdId || course?.id || 0);
            directUploadAbortRef.current = new AbortController();
            return uploadCourseMedia(input, {
                signal: directUploadAbortRef.current.signal,
                courseId,
                contentRevision: Number(
                    courseRevisionRef.current || courseRevision || course?.content_revision || 0,
                ),
                sourceLanguage: sourceLanguageValue || course?.source_language || 'en',
                onRevision: (revision) => acceptCourseRevision(revision, courseId),
                onProgress: (progress) =>
                    setUploadState((current) => ({ ...current, ...progress })),
            });
        },
        onMutate: () => setActiveUploads((count) => count + 1),
        // Also after a stop or a failure: a part of it may be stored by then.
        onSettled: async () => {
            setActiveUploads((count) => count - 1);
            await Promise.all([
                queryClient.invalidateQueries({ queryKey: ['lms-course-media-tracks'] }),
                queryClient.invalidateQueries({ queryKey: ['lms-course'] }),
            ]);
        },
        onError: (error, { file }) => {
            const goOn = hasStartedUpload(Number(createdId || course?.id || 0), file)
                ? __('Add the same file again to go on from where it stopped.', 'iarf-network')
                : '';
            if (axios.isCancel(error))
                toast.info(`${__('Upload stopped.', 'iarf-network')} ${goOn}`.trim());
            else
                toast.error(
                    `${getApiErrorMessage(error, __('Upload failed.', 'iarf-network'))} ${goOn}`.trim(),
                );
        },
    });

    const driveAdoptionMutation = useMutation<
        CourseMediaUploadResponse,
        Error,
        { courseId: number; target: CourseMediaAdoptionTarget; gdriveId: string }
    >({
        mutationFn: ({ courseId, target, gdriveId }) =>
            adoptCourseMediaDriveFile(courseId, {
                entity_type: target.entity_type,
                entity_id: target.entity_id,
                role: target.role,
                language: target.language,
                timeline_group: target.timeline_group,
                expected_revision: target.expected_revision,
                ...(target.track_id ? { track_id: target.track_id } : {}),
                ...(target.announce_on_publish !== undefined
                    ? { announce_on_publish: target.announce_on_publish }
                    : {}),
                gdrive_id: gdriveId,
            }),
        onMutate: () => setActiveUploads((count) => count + 1),
        onSettled: () => setActiveUploads((count) => count - 1),
        onSuccess: async (response, variables) => {
            acceptCourseRevision(response.content_revision, variables.courseId);
            setDriveAdoptionTarget(null);
            await Promise.all([
                queryClient.invalidateQueries({ queryKey: ['lms-course', id] }),
                queryClient.invalidateQueries({ queryKey: ['lms-course', variables.courseId] }),
                queryClient.invalidateQueries({
                    queryKey: ['lms-course-media-tracks', variables.courseId],
                }),
                queryClient.invalidateQueries({
                    queryKey: ['lms-course-publication', variables.courseId],
                }),
                queryClient.invalidateQueries({ queryKey: ['lms-courses'] }),
            ]);
            toast.success(
                sprintf(
                    /* translators: %s: the name of the course item the file was imported for. */
                    __('%s imported into Library course storage.', 'iarf-network'),
                    variables.target.targetLabel,
                ),
            );
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The Google Drive file could not be imported.', 'iarf-network'),
                ),
            ),
    });
    // A file still being sent (from the computer or from Drive) stops when the page is left.
    const uploadBusy = directUploadMutation.isPending || driveAdoptionMutation.isPending;
    // An upload still being sent stops when the page is left, so the browser asks first.
    useUnsavedWork(uploadBusy, {
        confirmLeave: () =>
            confirmDialog(formDirtyRef.current ? uploadAndFormLeavePrompt() : uploadLeavePrompt()),
    });

    const openDriveAdoption = useCallback(
        (context: CourseMediaAdoptionContext, targetLabel: string) => {
            if (!canStartDriveAdoption(basicIsDirty, syllabusIsDirty)) {
                toast.warning(DRIVE_ADOPTION_DIRTY_MESSAGE());
                return;
            }
            const courseId = Number(createdId || course?.id || 0);
            if (!courseId || Number(context.entity_id) < 1) {
                toast.warning(
                    __('Save this item before choosing a Google Drive file.', 'iarf-network'),
                );
                return;
            }
            const revision = Number(
                courseRevisionRef.current || courseRevision || course?.content_revision || 0,
            );
            if (!revision) {
                toast.warning(
                    __(
                        'Reload the course to obtain its current revision before choosing a Google Drive file.',
                        'iarf-network',
                    ),
                );
                return;
            }
            setDriveAdoptionTarget({ ...context, expected_revision: revision, targetLabel });
        },
        [
            basicIsDirty,
            course,
            courseRevision,
            courseRevisionRef,
            createdId,
            setDriveAdoptionTarget,
            syllabusIsDirty,
        ],
    );

    const removeTypedMedia = useCallback(
        async (entityId: number, trackId: number, _label: 'recording') => {
            const courseId = Number(createdId || course?.id || 0);
            if (!courseId || !entityId || !trackId) {
                toast.error(
                    __('Reload this saved item before changing its media.', 'iarf-network'),
                );
                return false;
            }
            try {
                const response = await getCourseMediaTracks(courseId);
                const track = response.media_tracks.find(
                    (candidate) =>
                        candidate.entity_type === 'syllabus' &&
                        Number(candidate.entity_id) === entityId &&
                        Number(candidate.id) === trackId &&
                        (candidate.role === 'main' ||
                            (candidate.role === 'dub' && candidate.dub_mode === 'separate_video')),
                );
                if (!track?.id) {
                    toast.error(
                        __(
                            'The recording track has changed. Reload the editor and try again.',
                            'iarf-network',
                        ),
                    );
                    return false;
                }
                const confirmed = await confirmDialog({
                    title: __('Remove recording?', 'iarf-network'),
                    message: __(
                        'Detach this recording track from the course? Provider files and manually managed YouTube captions will not be deleted.',
                        'iarf-network',
                    ),
                    confirmLabel: __('Remove recording', 'iarf-network'),
                    tone: 'danger',
                });
                if (!confirmed) return false;
                const result = await deleteCourseMediaTrack(
                    courseId,
                    Number(track.id),
                    Number(courseRevisionRef.current),
                );
                acceptCourseRevision(result?.content_revision, courseId);
                forgetStartedUploads(courseId);
                queryClient.invalidateQueries({ queryKey: ['lms-course-media-tracks', courseId] });
                queryClient.invalidateQueries({ queryKey: ['lms-course', id] });
                return true;
            } catch (error: unknown) {
                toast.error(
                    getApiErrorMessage(error, __('Could not remove recording.', 'iarf-network')),
                );
                return false;
            }
        },
        [acceptCourseRevision, course, courseRevisionRef, createdId, id, queryClient],
    );

    const getSelectedMediaUrl = (result: MediaLibraryItem | string) => {
        if (typeof result === 'string') return result;
        return (
            result?.selectedUrl || result?.source_url || result?.url || result?.thumbnail_url || ''
        );
    };

    const clearCoverImage = () => {
        setBasicValue('image_position', { x: 50, y: 50 }, { shouldDirty: true });
        setBasicValue('image_url', '', { shouldDirty: true });
        setBasicValue('image_attachment_id', 0, { shouldDirty: true });
        setBasicValue('image_thumbnail_path', '', { shouldDirty: true });
    };

    const clearCatalogueImage = () => {
        // Return to the cover fallback without touching the page cover and
        // without copying its crop: the stored card crop is preserved and
        // travels with the save so the backend keeps it.
        setBasicValue('catalogue_image_url', '', { shouldDirty: true });
        setBasicValue('catalogue_image_attachment_id', 0, { shouldDirty: true });
        setBasicValue('catalogue_image_thumbnail_path', '', { shouldDirty: true });
    };

    const handleMediaSelect = (result: MediaLibraryItem | MediaLibraryItem[]) => {
        const selected = Array.isArray(result) ? result[0] : result;
        if (!selected) return;
        if (mediaTarget === 'catalogue') {
            const selectedId = Number(selected.id || 0);
            const currentId = Number(getBasicValues('catalogue_image_attachment_id') || 0);
            const sameImage =
                selectedId > 0 || currentId > 0
                    ? selectedId === currentId
                    : getSelectedMediaUrl(selected) === getBasicValues('catalogue_image_url');
            if (!sameImage)
                setBasicValue('catalogue_image_position', { x: 50, y: 50 }, { shouldDirty: true });
            setBasicValue('catalogue_image_url', getSelectedMediaUrl(selected), {
                shouldDirty: true,
            });
            setBasicValue('catalogue_image_attachment_id', Number(selected.id || 0), {
                shouldDirty: true,
            });
            setBasicValue('catalogue_image_thumbnail_path', selected.thumbnail_path || '', {
                shouldDirty: true,
            });
        } else {
            const selectedId = Number(selected.id || 0);
            const currentId = Number(getBasicValues('image_attachment_id') || 0);
            const sameImage =
                selectedId > 0 || currentId > 0
                    ? selectedId === currentId
                    : getSelectedMediaUrl(selected) === getBasicValues('image_url');
            if (!sameImage)
                setBasicValue('image_position', { x: 50, y: 50 }, { shouldDirty: true });
            setBasicValue('image_url', getSelectedMediaUrl(selected), { shouldDirty: true });
            setBasicValue('image_attachment_id', Number(selected.id || 0), {
                shouldDirty: true,
            });
            setBasicValue('image_thumbnail_path', selected.thumbnail_path || '', {
                shouldDirty: true,
            });
        }
        setShowMedia(false);
    };

    const handleFileUpload = async (
        event: React.ChangeEvent<HTMLInputElement>,
        index: number | null,
        announceOnPublish = true,
    ) => {
        const input = event.currentTarget;
        const file = input.files?.[0];
        if (!file) return;
        if (index === null) return;
        const entityId = Number(syllabusItems?.[index]?.id || 0);
        if (!entityId) {
            toast.warning(__('Save this syllabus item before uploading media.', 'iarf-network'));
            input.value = '';
            return;
        }
        try {
            const isVideo = file.type.startsWith('video/');
            const metadata =
                youtubeMetadataDrafts[`syllabus:${fields[index]?.fieldId || entityId}`];
            await directUploadMutation.mutateAsync({
                file,
                isVideo,
                entityType: 'syllabus',
                entityId,
                role: 'main',
                announceOnPublish,
                publishToYoutube: connections?.youtube_upload,
                youtubeTitle: normalizeYouTubeTitle(
                    metadata?.title || syllabusItems?.[index]?.title || '',
                    file.name,
                ),
                youtubeDescription: normalizeYouTubeDescription(
                    metadata?.description ||
                        youtubeDescriptionDefault(syllabusItems?.[index]?.description || ''),
                ),
            });
        } catch (err) {
            console.error(err);
        } finally {
            input.value = '';
        }
    };

    const getYoutubeId = (url?: string) => (url ? youtubeVideoId(url) : null);

    return {
        directUploadMutation,
        stopDirectUpload,
        driveAdoptionMutation,
        openDriveAdoption,
        removeTypedMedia,
        getSelectedMediaUrl,
        clearCoverImage,
        clearCatalogueImage,
        handleMediaSelect,
        handleFileUpload,
        getYoutubeId,
    };
}
