import { COURSE_DEVICE_DRAFT_PREFIX } from '../../../../shared/utils/courseDeviceKeys.ts';

/**
 * The copy of a text that stays on this device while it is not saved on the server.
 *
 * The editor writes one draft per text (`iarf-lms-text-draft:<course>:<page>`, and
 * `...:<page>:<language>` for a translation of it), and the
 * draft remembers which server copy it grew from: `baseHash` is that copy's `body_hash`,
 * or null when the editor was opened without one. That is what lets the editor offer to
 * restore a draft when the server text has not moved, and only to copy from it when it has.
 *
 * Nothing here throws: a storage that is full, denied or absent (private mode) simply
 * yields null or false, and the editor carries on.
 */

export type DeviceDraft = {
    courseId: number;
    pageId: number;
    /** The translation's language; absent for the text itself. */
    language?: string;
    /** `body_hash` of the server copy this draft started from or was last saved against. */
    baseHash: string | null;
    title: string;
    body: string;
    /** When the draft was last written, from the editor's clock. */
    keptAt: number;
};

/** What a draft needs from a storage: `localStorage`, `sessionStorage` or a fake in tests. */
export type DraftStorage = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>;

export const deviceDraftKey = (courseId: number, pageId: number, language = ''): string =>
    `${COURSE_DEVICE_DRAFT_PREFIX}${courseId}:${pageId}${language ? `:${language}` : ''}`;

const isDraftOf = (
    value: unknown,
    courseId: number,
    pageId: number,
    language: string,
): value is DeviceDraft => {
    if (!value || typeof value !== 'object') return false;
    const draft = value as Partial<DeviceDraft>;
    return (
        draft.courseId === courseId &&
        draft.pageId === pageId &&
        (draft.language ?? '') === language &&
        (draft.baseHash === null || typeof draft.baseHash === 'string') &&
        typeof draft.title === 'string' &&
        typeof draft.body === 'string' &&
        typeof draft.keptAt === 'number' &&
        Number.isFinite(draft.keptAt)
    );
};

/** The stored draft, or null when there is none, it cannot be read, or it is not this text's. */
export const readDeviceDraft = (
    storage: DraftStorage,
    courseId: number,
    pageId: number,
    language = '',
): DeviceDraft | null => {
    let raw: string | null;
    try {
        raw = storage.getItem(deviceDraftKey(courseId, pageId, language));
    } catch {
        return null;
    }
    if (!raw) return null;
    let parsed: unknown;
    try {
        parsed = JSON.parse(raw);
    } catch {
        return null;
    }
    return isDraftOf(parsed, courseId, pageId, language) ? parsed : null;
};

/** Keep the draft; false when the storage refuses it (quota, private mode and so on). */
export const writeDeviceDraft = (storage: DraftStorage, draft: DeviceDraft): boolean => {
    try {
        storage.setItem(
            deviceDraftKey(draft.courseId, draft.pageId, draft.language ?? ''),
            JSON.stringify(draft),
        );
        return true;
    } catch {
        return false;
    }
};

export const clearDeviceDraft = (
    storage: DraftStorage,
    courseId: number,
    pageId: number,
    language = '',
): void => {
    try {
        storage.removeItem(deviceDraftKey(courseId, pageId, language));
    } catch {
        // Nothing to do: without storage there is no draft to clear.
    }
};

/**
 * What to offer when a text opens with a draft beside it.
 *
 * - `none`: no draft, or the draft says nothing new.
 * - `same_base`: the server text is the one the draft grew from, so restoring it loses nothing.
 * - `other_base`: the server text changed since the draft was kept; offer the draft as a copy
 *   to paste from, never as the text to load.
 */
export const restoreOffer = (
    serverPage: { body: string; title: string; body_hash: string | null },
    draft: DeviceDraft | null,
): 'none' | 'same_base' | 'other_base' => {
    if (!draft) return 'none';
    if (draft.title === serverPage.title && draft.body === serverPage.body) return 'none';
    // A translation not saved yet has no hash on either side: nothing moved under the draft.
    if (draft.baseHash === serverPage.body_hash) return 'same_base';
    return 'other_base';
};
