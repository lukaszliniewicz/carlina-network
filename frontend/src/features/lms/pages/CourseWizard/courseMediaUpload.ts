import {
    forgetStartedUploads,
    sendCourseMediaToYoutube,
    storeCourseMedia,
} from './courseMediaTransfer';
import { assertSessionUploadReady } from './sessionUploadPreflight';
import type { CourseMediaUploadContext, CourseMediaUploadResponse } from '@/types';
import type {
    CourseDirectUploadInput,
    CourseDirectUploadResult,
    CourseUploadState,
} from './courseWizardTypes';
import { normalizeYouTubeTitle, normalizeYouTubeDescription } from './components/youtubeMetadata';
import {
    readYoutubeReceipt,
    saveYoutubeReceipt,
    youtubeReceiptKey,
} from './components/youtubeUploadReceipt';
import { claimYoutubeOnce, youtubeRefusedMessage } from './components/youtubeUploadClaim';
import { __ } from '@/shared/i18n/wordpress';

interface CourseMediaUploadOptions {
    courseId: number;
    contentRevision: number;
    sourceLanguage: string;
    onRevision: (revision: number) => void;
    onProgress: (progress: Partial<CourseUploadState>) => void;
    /** Stops the sending of bytes. */
    signal?: AbortSignal;
}

// One captured entity/course identity across staged provider requests. This
// pipeline owns revision chaining; the page owns progress and error presentation.
export async function uploadCourseMedia(
    {
        file,
        isVideo,
        entityType,
        entityId,
        role = 'main',
        language,
        timelineGroup = 'original',
        trackId,
        announceOnPublish,
        youtubeTitle,
        youtubeDescription,
        publishToYoutube = true,
    }: CourseDirectUploadInput,
    {
        courseId,
        contentRevision,
        sourceLanguage,
        onRevision,
        onProgress,
        signal,
    }: CourseMediaUploadOptions,
): Promise<CourseDirectUploadResult> {
    onProgress({ gdrive: 0, youtube: 0 });
    if (!courseId || Number(entityId) < 1) {
        throw new Error(
            __(
                'Save this course content first so the upload can be bound to its exact entity.',
                'iarf-network',
            ),
        );
    }
    let revision = contentRevision;
    if (!revision)
        throw new Error(
            __(
                'Reload the course to obtain its current revision before uploading.',
                'iarf-network',
            ),
        );
    const context = (
        expectedRevision: number,
        activeTrackId?: number,
    ): CourseMediaUploadContext => ({
        entity_type: entityType,
        entity_id: Number(entityId),
        role,
        language: language || sourceLanguage,
        timeline_group: timelineGroup,
        expected_revision: expectedRevision,
        ...(activeTrackId ? { track_id: activeTrackId } : {}),
        ...(announceOnPublish !== undefined ? { announce_on_publish: announceOnPublish } : {}),
    });
    const acceptUpload = (response: CourseMediaUploadResponse) => {
        revision = Math.max(revision, Number(response.content_revision || 0));
        onRevision(revision);
        return Number(response.media_track?.id || trackId || 0) || undefined;
    };

    const receiptKey = youtubeReceiptKey(courseId, entityType, Number(entityId));
    if (isVideo && publishToYoutube && readYoutubeReceipt(receiptKey))
        throw new Error(
            __(
                'Check or discard the pending YouTube upload for this session before starting another one.',
                'iarf-network',
            ),
        );

    // Inline recordings (a session card, a time slot) are checked like the media matrix's.
    if (entityType === 'syllabus' && (role === 'main' || role === 'dub' || role === 'subtitle'))
        await assertSessionUploadReady({
            courseId,
            revision,
            syllabusId: Number(entityId),
            file,
            role,
            language: language || sourceLanguage,
            timelineGroup,
        });

    let activeTrackId = trackId;
    const stored = await storeCourseMedia({
        courseId,
        file,
        context: (track = activeTrackId) => context(revision, track),
        accept: acceptUpload,
        signal,
        onProgress: (percent) => onProgress({ gdrive: percent }),
    });
    activeTrackId = acceptUpload(stored);

    let finalResponse = stored;
    if (isVideo && publishToYoutube) {
        const video = await sendCourseMediaToYoutube(
            {
                courseId,
                file,
                context: (track = activeTrackId) => context(revision, track),
                accept: acceptUpload,
                signal,
                onProgress: (percent) => onProgress({ youtube: percent }),
            },
            {
                title: normalizeYouTubeTitle(youtubeTitle || '', file.name),
                description: normalizeYouTubeDescription(youtubeDescription || ''),
            },
        );
        activeTrackId = video.trackId;
        const claim = {
            ...context(revision, activeTrackId),
            library_version_id: video.staged.library_version_id,
            provider_ref: video.videoId,
        };
        saveYoutubeReceipt(receiptKey, { ...claim, course_id: courseId });
        finalResponse = video.staged;
        const outcome = await claimYoutubeOnce(courseId, claim);
        if (outcome.state === 'refused') {
            saveYoutubeReceipt(receiptKey, { ...claim, course_id: courseId, refused: true });
            throw new Error(youtubeRefusedMessage());
        }
        // While YouTube is still processing, the recording is already in the draft and the
        // receipt stays, so the surface that started the upload can check it again.
        if (outcome.state === 'claimed') {
            saveYoutubeReceipt(receiptKey, null);
            finalResponse = outcome.response;
            acceptUpload(outcome.response);
        }
    }

    forgetStartedUploads(courseId, file);
    return finalResponse;
}
