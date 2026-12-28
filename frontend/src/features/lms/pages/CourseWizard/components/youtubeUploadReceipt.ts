import type { CourseMediaUploadContext } from '@/types';

export type PendingYoutubeUpload = CourseMediaUploadContext & {
    course_id: number;
    library_version_id: number;
    provider_ref: string;
    /** YouTube refused the video; checking again cannot change that, so only discarding remains. */
    refused?: boolean;
};

/** Fired on this window whenever a receipt is saved or cleared, so each surface showing one follows it. */
export const YOUTUBE_RECEIPT_EVENT = 'iarf:youtube-receipt-change';

// A page checks by itself thirty seconds after an upload, then once a minute, for ten minutes.
const FIRST_RECHECK_MS = 30_000;
const RECHECK_EVERY_MS = 60_000;
const RECHECK_WINDOW_MS = 600_000;

export const youtubeReceiptKey = (courseId: number, entityType: string, entityId: number) =>
    `iarf:lms:youtube-pending:${typeof window === 'undefined' ? 0 : Number(window.IARF_Settings?.user_id || 0)}:${courseId}:${entityType}:${entityId}`;

/** The wait before the next automatic check, or null once the ten-minute window has closed. */
export function nextYoutubeRecheckDelay(checksSoFar: number, elapsedMs: number): number | null {
    const delay = checksSoFar === 0 ? FIRST_RECHECK_MS : RECHECK_EVERY_MS;
    return elapsedMs + delay <= RECHECK_WINDOW_MS ? delay : null;
}

export function parseYoutubeReceipt(raw: string | null): PendingYoutubeUpload | null {
    try {
        const value: unknown = JSON.parse(raw || 'null');
        if (!value || typeof value !== 'object') return null;
        const row = value as Record<string, unknown>;
        if (
            !Number.isSafeInteger(row.course_id) ||
            Number(row.course_id) <= 0 ||
            !Number.isSafeInteger(row.entity_id) ||
            Number(row.entity_id) <= 0 ||
            !Number.isSafeInteger(row.library_version_id) ||
            Number(row.library_version_id) <= 0 ||
            !['course', 'syllabus', 'attachment'].includes(String(row.entity_type)) ||
            !['main', 'dub'].includes(String(row.role)) ||
            typeof row.language !== 'string' ||
            typeof row.timeline_group !== 'string' ||
            !/^[A-Za-z0-9_-]{11}$/.test(String(row.provider_ref))
        )
            return null;
        return {
            course_id: Number(row.course_id),
            entity_type: row.entity_type as PendingYoutubeUpload['entity_type'],
            entity_id: Number(row.entity_id),
            role: row.role as PendingYoutubeUpload['role'],
            language: row.language,
            timeline_group: row.timeline_group,
            expected_revision: Number(row.expected_revision || 0),
            library_version_id: Number(row.library_version_id),
            provider_ref: String(row.provider_ref),
            ...(Number.isSafeInteger(row.track_id) && Number(row.track_id) > 0
                ? { track_id: Number(row.track_id) }
                : {}),
            ...(row.refused === true ? { refused: true } : {}),
            ...(row.dub_mode === 'alternate_audio' || row.dub_mode === 'separate_video'
                ? { dub_mode: row.dub_mode }
                : {}),
        };
    } catch {
        return null;
    }
}

export function readYoutubeReceipt(key: string): PendingYoutubeUpload | null {
    try {
        return parseYoutubeReceipt(localStorage.getItem(key));
    } catch {
        return null;
    }
}

export function saveYoutubeReceipt(key: string, receipt: PendingYoutubeUpload | null): boolean {
    try {
        if (receipt) localStorage.setItem(key, JSON.stringify(receipt));
        else localStorage.removeItem(key);
    } catch {
        return false;
    }
    if (typeof window !== 'undefined' && typeof window.dispatchEvent === 'function')
        window.dispatchEvent(new Event(YOUTUBE_RECEIPT_EVENT));
    return true;
}
