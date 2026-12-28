import { useEffect, useRef, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { useNavigate } from 'react-router';
import {
    requestCoursePublication,
    updateCourse,
    updateSessionCover,
    type CourseWriteInput,
    type SessionCoverWrite,
} from '@/api/lms';
import type { Course } from '@/types';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { courseManagementPath } from '../utils/permalinks';

export type QuickEditIntent = 'draft' | 'publish';
export type CourseQuickEditPatch = Pick<
    CourseWriteInput,
    | 'title'
    | 'description'
    | 'image_url'
    | 'cover_mode'
    | 'header_layout'
    | 'header_image_fit'
    | 'image_position'
    | 'image_attachment_id'
    | 'image_thumbnail_path'
    | 'catalogue_image_url'
    | 'catalogue_image_position'
    | 'catalogue_image_attachment_id'
    | 'catalogue_image_thumbnail_path'
>;

/** Retain the acknowledged draft revision if the subsequent publish request fails. */
export function useCourseQuickEdit(
    course: Course,
    initialRevision = course.content_revision,
    isEditing = true,
) {
    const queryClient = useQueryClient();
    const navigate = useNavigate();
    const revisionRef = useRef(Number(initialRevision));
    const savedRef = useRef<{ signature: string } | null>(null);
    const busyRef = useRef(false);
    const [saving, setSaving] = useState(false);
    const canPublish = Boolean(
        course.feature_flags?.async_publication &&
        (course.capabilities?.can_publish ?? course.capabilities?.can_publish_course ?? false),
    );

    useEffect(() => {
        const observedRevision = Number(initialRevision);
        // An idle cover panel may outlive a title edit. Active edits retain their guard.
        if (!isEditing && !saving && observedRevision > revisionRef.current) {
            revisionRef.current = observedRevision;
            savedRef.current = null;
        }
    }, [initialRevision, isEditing, saving]);

    const save = async (
        patch: CourseQuickEditPatch,
        intent: QuickEditIntent = 'draft',
        expectedRevision?: number,
        sessionCover?: SessionCoverWrite,
    ) => {
        if (busyRef.current) throw new Error(__('A save is already in progress.', 'iarf-network'));
        if (intent === 'publish' && !canPublish)
            throw new Error(
                __(
                    'Publication is unavailable for this item. You can still save a draft.',
                    'iarf-network',
                ),
            );
        const expected = savedRef.current
            ? revisionRef.current
            : (expectedRevision ?? revisionRef.current);
        if (!Number.isSafeInteger(expected) || expected < 0)
            throw new Error(
                __('Reload this editor to obtain the current draft revision.', 'iarf-network'),
            );
        busyRef.current = true;
        setSaving(true);
        const signature = JSON.stringify({ patch, sessionCover });
        let draftSaved = false;
        try {
            // Retrying publication must not rewrite an already acknowledged draft.
            if (savedRef.current?.signature !== signature) {
                if (Object.keys(patch).length) {
                    const response = await updateCourse(course.id, {
                        ...patch,
                        expected_revision: expected,
                    });
                    revisionRef.current = response.content_revision;
                    // Keep this acknowledgement if the subsequent session write fails.
                    savedRef.current = { signature: sessionCover ? '' : signature };
                } else if (!savedRef.current) revisionRef.current = expected;
                if (sessionCover) {
                    const response = await updateSessionCover(course.id, {
                        ...sessionCover,
                        expected_revision: revisionRef.current,
                    });
                    revisionRef.current = response.content_revision;
                    savedRef.current = { signature };
                }
            }
            draftSaved = true;
            if (intent === 'publish') {
                const publication = await requestCoursePublication(course.id, revisionRef.current);
                toast.show({
                    kind: 'success',
                    message:
                        publication.revision_state === 'published'
                            ? __('Changes published.', 'iarf-network')
                            : __(
                                  'Draft saved. Publication queued; follow its progress in the full editor.',
                                  'iarf-network',
                              ),
                    action: {
                        label: __('View publication', 'iarf-network'),
                        onClick: () => navigate(courseManagementPath(course, 'content')),
                    },
                });
            } else toast.success(__('Changes saved to draft.', 'iarf-network'));
        } catch (failure) {
            if (draftSaved && intent === 'publish')
                throw new Error(
                    sprintf(
                        /* translators: %s: the reason the publication request failed. */
                        __(
                            'Your changes are saved to draft. %s You can retry Publish or review the draft in the full editor.',
                            'iarf-network',
                        ),
                        getApiErrorMessage(
                            failure,
                            __('Publication could not be requested.', 'iarf-network'),
                        ),
                    ),
                );
            throw failure;
        } finally {
            busyRef.current = false;
            setSaving(false);
            // Refresh observations without delaying the publication request behind refetches.
            void Promise.all([
                queryClient.invalidateQueries({ queryKey: ['lms-course'] }),
                queryClient.invalidateQueries({ queryKey: ['lms-courses'] }),
                queryClient.invalidateQueries({ queryKey: ['course-activity-card', course.id] }),
                queryClient.invalidateQueries({ queryKey: ['lms-course-publication', course.id] }),
            ]);
        }
    };
    const saveSessionCover = (
        cover: SessionCoverWrite,
        intent: QuickEditIntent,
        patch: CourseQuickEditPatch = {},
    ) => save(patch, intent, undefined, cover);

    return { save, saveSessionCover, saving, canPublish };
}
