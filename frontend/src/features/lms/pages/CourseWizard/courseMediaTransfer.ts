import axios from 'axios';
import {
    completeCourseMediaDriveUpload,
    getCourseMediaTracks,
    startCourseMediaDriveUpload,
    startCourseMediaYoutubeUpload,
    uploadCourseMediaFile,
} from '@/api';
import { __ } from '@/shared/i18n/wordpress';
import type { CourseMediaUploadContext, CourseMediaUploadResponse } from '@/types';
import { sendResumable } from '../../utils/resumableUpload';

/** An upload that was started for a file: where its bytes go, and the server's answer once stored. */
interface StartedUpload {
    staged?: CourseMediaUploadResponse;
    stored?: CourseMediaUploadResponse;
}

interface MediaTransfer {
    courseId: number;
    file: File;
    /** The place in the course at its current revision. */
    context: (trackId?: number) => CourseMediaUploadContext;
    /** Takes over the revision of an answer and returns its track. */
    accept: (response: CourseMediaUploadResponse) => number | undefined;
    signal?: AbortSignal;
    onProgress: (percent: number) => void;
}

/** Above this a file goes to Google Drive directly; captions always go through the site, which checks them. */
const DIRECT_TO_DRIVE = 100 * 1024 * 1024;

// Upload addresses are secrets of this tab: they stay in memory, and are gone after a reload.
const startedUploads = new Map<string, StartedUpload>();

const fileKey = (courseId: number, file: File) =>
    JSON.stringify([courseId, file.name, file.size, file.lastModified]);

/** The track is left out: the first attempt may be the one that creates it. */
const uploadKey = (
    provider: 'drive' | 'youtube',
    { courseId, file }: MediaTransfer,
    place: CourseMediaUploadContext,
    wording: string[] = [],
) =>
    fileKey(courseId, file) +
    JSON.stringify([
        provider,
        place.entity_type,
        place.entity_id,
        place.role,
        place.dub_mode || '',
        place.language,
        place.timeline_group,
        Boolean(place.replace_sources),
        ...wording,
    ]);

/** Forgets what was started for one file, or for the whole course. */
export function forgetStartedUploads(courseId: number, file?: File) {
    const prefix = file ? fileKey(courseId, file) : `[${courseId},`;
    for (const key of [...startedUploads.keys()])
        if (key.startsWith(prefix)) startedUploads.delete(key);
}

/** Whether a further attempt with this file goes on where the last one stopped. */
export const hasStartedUpload = (courseId: number, file: File) =>
    [...startedUploads.keys()].some((key) => key.startsWith(fileKey(courseId, file)));

/** Refused for good, by the provider or by the site: the next attempt has to start anew. */
const isFinalRefusal = (error: unknown): boolean => {
    const answer = axios.isAxiosError<{ code?: string }>(error) ? error.response : undefined;
    return (
        [400, 404, 409, 410, 422].includes(Number(answer?.status)) &&
        !['course_revision_conflict', 'publication_candidate_active'].includes(
            String(answer?.data?.code || ''),
        )
    );
};

const declaration = (file: File) => ({
    file_name: file.name,
    file_type: file.type || 'application/octet-stream',
    file_size: file.size,
});

async function sendStarted<T>(
    key: string,
    { file, signal, onProgress }: MediaTransfer,
    staged: CourseMediaUploadResponse,
    resume: boolean,
): Promise<T> {
    try {
        return await sendResumable<T>({
            url: String(staged.upload_url),
            file,
            type: declaration(file).file_type,
            resume,
            signal,
            onProgress,
        });
    } catch (error) {
        if (isFinalRefusal(error)) startedUploads.delete(key);
        throw error;
    }
}

/** Meanwhile the recording may have been detached or replaced, here or by somebody else. */
const isStillInCourse = async (courseId: number, stored: CourseMediaUploadResponse) => {
    const { media_tracks: tracks = [] } = await getCourseMediaTracks(courseId);
    return tracks.some((track) =>
        track.sources?.some(
            (source) => Number(source.library_version_id) === Number(stored.library_version_id),
        ),
    );
};

/**
 * Stores the file with the course. The same file for the same place goes on where a large upload
 * stopped, and is not stored twice when only the step after this one has failed.
 */
export async function storeCourseMedia(
    transfer: MediaTransfer,
): Promise<CourseMediaUploadResponse> {
    const { courseId, file, context, accept, signal, onProgress } = transfer;
    const key = uploadKey('drive', transfer, context());
    const before = startedUploads.get(key)?.stored;
    if (before) {
        if (await isStillInCourse(courseId, before)) return before;
        startedUploads.delete(key);
    }
    if (file.size <= DIRECT_TO_DRIVE || context().role === 'subtitle') {
        const stored = await uploadCourseMediaFile(courseId, file, context(), onProgress, signal);
        startedUploads.set(key, { stored });
        return stored;
    }
    const begun = startedUploads.get(key)?.staged;
    const staged =
        begun ||
        (await startCourseMediaDriveUpload(courseId, { ...context(), ...declaration(file) }));
    const trackId = accept(staged);
    if (!staged.upload_url || !staged.gdrive_id)
        throw new Error(
            __('Google Drive did not return a resumable upload identity.', 'iarf-network'),
        );
    startedUploads.set(key, { staged });
    await sendStarted(key, transfer, staged, Boolean(begun));
    try {
        const stored = await completeCourseMediaDriveUpload(courseId, {
            ...context(trackId),
            library_version_id: staged.library_version_id,
            gdrive_id: staged.gdrive_id,
        });
        startedUploads.set(key, { staged, stored });
        return stored;
    } catch (error) {
        if (isFinalRefusal(error)) startedUploads.delete(key);
        throw error;
    }
}

/** Sends a video to YouTube and returns its ID with the entry it belongs to. */
export async function sendCourseMediaToYoutube(
    transfer: MediaTransfer,
    { title, description }: { title: string; description: string },
): Promise<{ staged: CourseMediaUploadResponse; trackId?: number; videoId: string }> {
    const { courseId, file, context, accept } = transfer;
    // Title and description are given to YouTube at the start, so other wording is another upload.
    const key = uploadKey('youtube', transfer, context(), [title, description]);
    const known = startedUploads.get(key);
    const staged =
        known?.staged ||
        (await startCourseMediaYoutubeUpload(courseId, {
            ...context(),
            title,
            description,
            privacy_status: 'unlisted',
            ...declaration(file),
        }));
    const trackId = accept(staged);
    if (!staged.upload_url)
        throw new Error(__('YouTube did not return a resumable upload URL.', 'iarf-network'));
    startedUploads.set(key, { staged });
    const answer = await sendStarted<string | { id?: string }>(
        key,
        transfer,
        staged,
        Boolean(known),
    );
    // From here the receipt of the video takes over: sending the file again would publish it twice.
    forgetStartedUploads(courseId, file);
    const videoId = String((typeof answer === 'string' ? answer : answer?.id) || '');
    if (!/^[A-Za-z0-9_-]{11}$/.test(videoId))
        throw new Error(__('YouTube did not return a valid video ID.', 'iarf-network'));
    return { staged, trackId, videoId };
}
