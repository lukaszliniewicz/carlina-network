import axios from 'axios';
import { claimCourseMediaYoutubeUpload, getCourseMediaTracks } from '@/api';
import type { CourseMediaUploadResponse } from '@/types';
import type { PendingYoutubeUpload } from './youtubeUploadReceipt';
import { __ } from '@/shared/i18n/wordpress';

// The Library answers this while YouTube is still processing the video. The file is already saved.
const PROCESSING = 'youtube_upload_processing';
// Refusals no later check can change. Their receipt waits for the user to discard it.
const REFUSED = ['youtube_upload_evidence_mismatch', 'youtube_upload_unavailable'];
/** What a refused video is reported as; its receipt then waits for the user to discard it. */
export const youtubeRefusedMessage = () =>
    __(
        'YouTube did not accept this video, so it cannot be linked to the recording. Discard the pending upload to continue.',
        'iarf-network',
    );

export type YoutubeClaimOutcome =
    | { state: 'claimed'; response: CourseMediaUploadResponse }
    | { state: 'processing' }
    | { state: 'refused'; error: unknown };

type YoutubeClaim = Omit<PendingYoutubeUpload, 'course_id'>;

const refusalCode = (error: unknown): string | undefined => {
    if (!axios.isAxiosError<{ code?: unknown }>(error)) return undefined;
    const code = error.response?.data?.code;
    return typeof code === 'string' ? code : undefined;
};

/** One claim with the revision it carries. Any other failure is thrown. */
export async function claimYoutubeOnce(
    courseId: number,
    claim: YoutubeClaim,
): Promise<YoutubeClaimOutcome> {
    try {
        return { state: 'claimed', response: await claimCourseMediaYoutubeUpload(courseId, claim) };
    } catch (error) {
        const code = refusalCode(error);
        if (code === PROCESSING) return { state: 'processing' };
        if (code && REFUSED.includes(code)) return { state: 'refused', error };
        throw error;
    }
}

/** A later check. The course's current revision is read first, so the claim is not stale. */
export async function claimPendingYoutube(
    receipt: PendingYoutubeUpload,
): Promise<YoutubeClaimOutcome> {
    const { course_id: courseId, ...claim } = receipt;
    const latest = await getCourseMediaTracks(courseId, { silent: true });
    return claimYoutubeOnce(courseId, {
        ...claim,
        expected_revision: Number(latest.content_revision),
    });
}
