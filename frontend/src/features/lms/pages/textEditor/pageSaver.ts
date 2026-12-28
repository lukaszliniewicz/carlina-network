/**
 * Saving one course text: the engine behind the editor's Save button, its shortcut, its
 * background timer and the "kept on this device" state. No React and no DOM, so every
 * branch is testable with a fake api, a fake clock and a fake storage; the editor screen
 * passes the real ones in.
 *
 * Shape of a save:
 * - Edits are kept on the device at once (`status: 'kept'`), never written one keystroke at a time.
 * - One write is in flight at a time; a later `save()` waits for it and saves again if the
 *   text is still dirty.
 * - A stale course revision is repaired silently when the text itself did not move; a moved
 *   text becomes a conflict, and the editor decides which side to keep.
 * - A publication in progress is a wait, not an error: only the Save button with
 *   `{ supersede: true }` saves through it.
 *
 * The device draft is written best-effort: a storage that refuses it (quota, private mode)
 * leaves the text dirty in memory, which is still true and still saveable.
 */
import type { PageApiError, PageCheck } from '../../../../api/lms/pages.ts';
import {
    clearDeviceDraft,
    writeDeviceDraft,
    type DeviceDraft,
    type DraftStorage,
} from './pageDeviceDraft.ts';

export type SaveTrigger = 'button' | 'shortcut' | 'leave' | 'preview' | 'background';

/** What a save came to, for the editor's status line and its leaving guard. */
export type SaveOutcome = 'saved' | 'unchanged' | 'waiting' | 'conflict' | 'error';

export type SaverStatus = 'saved' | 'kept' | 'saving' | 'waiting' | 'conflict' | 'error';

export type PageCopy = { title: string; body: string };

/**
 * A server copy of what is being edited: a course text or a translation of it. `body_hash` is
 * null for a translation that has no body yet.
 */
export type SavedCopy = PageCopy & { body_hash: string | null };

/** What a write answers with (`CoursePageWrite`, `PageTranslationWrite`). */
export type SavedWrite = SavedCopy & {
    content_revision: number;
    checks: PageCheck[];
    differs_from_published?: boolean | null;
    /** A translation's: where it stands, and whether its source has moved on since. */
    status?: 'draft' | 'in_review' | 'ready';
    stale?: boolean;
};

/** The codes with which the server says the text moved under the editor. */
const CHANGED_CODES = new Set(['page_changed', 'page_translation_changed']);

export interface SaverError {
    code?: string;
    message: string;
    /** A 422 `page_markup_refused` place: `{ path, tag, reason }`. */
    place?: unknown;
}

export interface PageSaverState {
    status: SaverStatus;
    dirty: boolean;
    savedAt: number | null;
    lastWrite: SavedWrite | null;
    conflict: { theirs: SavedCopy; mine: PageCopy } | null;
    /** `since` of the publication that is holding the save back, when the server said. */
    waitingSince: string | null;
    error: SaverError | null;
    /** False when the device refused the last copy (storage full or blocked): nothing is kept. */
    deviceKept: boolean;
}

/**
 * What the saver sends; the editor maps it to `updateCoursePage`. Only what changed goes: the
 * body (with the hash it replaces) when the body changed, the title when the title changed.
 * The server keeps whatever is left out, so a body edit never writes back a title someone else
 * has changed since, and a title edit never touches the body.
 */
export interface PageWriteParams {
    title?: string;
    body?: string;
    expected_revision: number;
    expected_body_hash?: string | null;
    supersede_candidate?: boolean;
}

export interface PageSaverOptions {
    courseId: number;
    pageId: number;
    /** For a translation: its language, which also keys the device copy. */
    language?: string;
    initial: SavedCopy;
    /**
     * False for a translation the server does not have yet: until the first write succeeds,
     * every write sends the whole title and body (the server creates the row from it).
     */
    exists?: boolean;
    api: {
        write(params: PageWriteParams): Promise<SavedWrite>;
        read(): Promise<SavedCopy>;
    };
    getRevision(): number;
    setRevision(revision: number): void;
    storage: DraftStorage;
    now(): number;
    /**
     * The editor's HTML serialisation. Applied to a server body the saver adopts as its new
     * baseline (when a conflict loads theirs), so that "dirty" compares like with like.
     * Identity by default.
     */
    normalise?(body: string): string;
}

export interface PageSaver {
    getState(): PageSaverState;
    subscribe(listener: (state: PageSaverState) => void): () => void;
    change(copy: PageCopy): void;
    save(trigger: SaveTrigger, opts?: { supersede?: boolean }): Promise<SaveOutcome>;
    shouldBackgroundSave(): boolean;
    /**
     * Settle a conflict. `'theirs'` loads the server copy; `'copy'` does the same and also
     * returns the text the editor had, so it can be offered to copy from.
     */
    resolveConflict(which: 'theirs' | 'copy'): PageCopy & { mine?: PageCopy };
}

/** How often the editor may try the server again on its own. */
export const BACKGROUND_SAVE_INTERVAL_MS = 60_000;

/**
 * The same reading as `pageApiError` in `api/lms/pages.ts`, done here so the engine loads
 * without the axios client (and so tests can run it in Node). An axios error marks itself
 * with `isAxiosError`.
 */
const readApiError = (failure: unknown): PageApiError | null => {
    if (!failure || typeof failure !== 'object') return null;
    const candidate = failure as {
        isAxiosError?: unknown;
        response?: { status?: number; data?: unknown };
    };
    if (candidate.isAxiosError !== true) return null;
    const status = candidate.response?.status;
    const payload: unknown = candidate.response?.data;
    if (!payload || typeof payload !== 'object') {
        return status === undefined ? null : { status };
    }
    const body = payload as { code?: unknown; message?: unknown; data?: unknown };
    return {
        ...(status === undefined ? {} : { status }),
        ...(typeof body.code === 'string' ? { code: body.code } : {}),
        ...(typeof body.message === 'string' ? { message: body.message } : {}),
        ...(body.data && typeof body.data === 'object'
            ? { data: body.data as Record<string, unknown> }
            : {}),
    };
};

export function createPageSaver(options: PageSaverOptions): PageSaver {
    const {
        courseId,
        pageId,
        initial,
        api,
        getRevision,
        setRevision,
        storage,
        now,
        normalise = (value: string) => value,
        language = '',
    } = options;
    let exists = options.exists !== false;

    let status: SaverStatus = 'saved';
    let dirty = false;
    let savedAt: number | null = null;
    let lastWrite: SavedWrite | null = null;
    let conflict: { theirs: SavedCopy; mine: PageCopy } | null = null;
    let waitingSince: string | null = null;
    let error: SaverError | null = null;
    let deviceKept = true;

    /** The text as the editor has it. */
    let title = initial.title;
    let body = initial.body;
    /** `body_hash` of the server copy the text is based on. */
    let baseHash: string | null = initial.body_hash;
    /** The last server copy we know of, which is what "dirty" is measured against. */
    let serverTitle = initial.title;
    let serverBody = initial.body;

    let lastAttemptAt: number | null = null;
    /** Save calls run one after another, so only one write is ever in flight. */
    let queue: Promise<unknown> = Promise.resolve();

    const listeners = new Set<(state: PageSaverState) => void>();

    const buildState = (): PageSaverState => ({
        status,
        dirty,
        savedAt,
        lastWrite,
        conflict: conflict ? { theirs: conflict.theirs, mine: { ...conflict.mine } } : null,
        waitingSince,
        error: error ? { ...error } : null,
        deviceKept,
    });

    /**
     * The snapshot `getState()` hands out. It is rebuilt in `notify()` and nowhere else, so
     * React's `useSyncExternalStore(subscribe, getState)` sees the same object until something
     * actually changes (a fresh object per call would re-render forever).
     */
    let current: PageSaverState = buildState();

    const notify = () => {
        current = buildState();
        for (const listener of [...listeners]) listener(current);
    };

    const keepDraft = () => {
        const draft: DeviceDraft = {
            courseId,
            pageId,
            ...(language ? { language } : {}),
            baseHash,
            title,
            body,
            keptAt: now(),
        };
        deviceKept = writeDeviceDraft(storage, draft);
    };

    const dropDraft = () => {
        clearDeviceDraft(storage, courseId, pageId, language);
        deviceKept = true;
    };

    const fail = (
        failure: unknown,
        parsed: PageApiError | null = readApiError(failure),
    ): SaveOutcome => {
        const message =
            parsed?.message ||
            (failure instanceof Error ? failure.message : '') ||
            'The text could not be saved.';
        const place =
            parsed?.data && Object.prototype.hasOwnProperty.call(parsed.data, 'place')
                ? parsed.data.place
                : undefined;
        error = {
            ...(parsed?.code ? { code: parsed.code } : {}),
            message,
            ...(place === undefined ? {} : { place }),
        };
        status = 'error';
        notify();
        return 'error';
    };

    const toConflict = (theirs: SavedCopy): SaveOutcome => {
        conflict = { theirs, mine: { title, body } };
        status = 'conflict';
        error = null;
        notify();
        return 'conflict';
    };

    const readServer = async (): Promise<{ page: SavedCopy } | { failure: unknown }> => {
        try {
            return { page: await api.read() };
        } catch (failure) {
            return { failure };
        }
    };

    const handleFailure = async (
        failure: unknown,
        parsed: PageApiError | null,
    ): Promise<SaveOutcome> => {
        if (parsed?.code && CHANGED_CODES.has(parsed.code)) {
            const read = await readServer();
            if ('failure' in read) return fail(read.failure);
            return toConflict(read.page);
        }
        if (parsed?.code === 'publication_candidate_active') {
            status = 'waiting';
            waitingSince = typeof parsed.data?.since === 'string' ? parsed.data.since : null;
            dirty = true;
            keepDraft();
            error = null;
            notify();
            return 'waiting';
        }
        return fail(failure, parsed);
    };

    /** A translation that was never created, read again and still not there. */
    const stillMissing = (failure: unknown) =>
        !exists && readApiError(failure)?.code === 'page_translation_not_found';

    const adoptRevision = (parsed: PageApiError | null) => {
        const revision = Number(parsed?.data?.content_revision);
        if (Number.isFinite(revision) && revision > 0) setRevision(revision);
    };

    const send = (supersede: boolean): Promise<SavedWrite> => {
        lastAttemptAt = now();
        return api.write({
            ...(title !== serverTitle || !exists ? { title } : {}),
            ...(body !== serverBody || !exists ? { body, expected_body_hash: baseHash } : {}),
            expected_revision: getRevision(),
            ...(supersede ? { supersede_candidate: true } : {}),
        });
    };

    const runSave = async (
        trigger: SaveTrigger,
        opts: { supersede?: boolean },
    ): Promise<SaveOutcome> => {
        if (status === 'conflict') return 'conflict';
        if (!dirty) return 'unchanged';

        // Only the Save button may cancel a publication in progress; the shortcut, leaving
        // the screen and the background timer must never do it by accident.
        const supersede = trigger === 'button' && opts?.supersede === true;

        status = 'saving';
        error = null;
        notify();

        const sentTitle = title;
        const sentBody = body;

        let result: SavedWrite;
        try {
            result = await send(supersede);
        } catch (failure) {
            const parsed = readApiError(failure);
            if (parsed?.code !== 'course_revision_conflict') {
                return handleFailure(failure, parsed);
            }
            // The course moved, not necessarily this text: look, and retry once if the text
            // is where we left it. A translation nobody has created is where we left it when
            // it is still not there.
            const read = await readServer();
            if ('failure' in read) {
                if (!stillMissing(read.failure)) return fail(read.failure);
            } else if (read.page.body_hash !== baseHash) {
                return toConflict(read.page);
            }
            adoptRevision(parsed);
            try {
                result = await send(supersede);
            } catch (retryFailure) {
                const retry = readApiError(retryFailure);
                if (retry?.code === 'course_revision_conflict') {
                    const fresh = await readServer();
                    if ('failure' in fresh) {
                        // Still nothing to conflict with: the next Save starts from this revision.
                        if (stillMissing(fresh.failure)) adoptRevision(retry);
                        return fail(retryFailure, retry);
                    }
                    return toConflict(fresh.page);
                }
                return handleFailure(retryFailure, retry);
            }
        }

        baseHash = result.body_hash;
        exists = true;
        serverTitle = sentTitle;
        serverBody = sentBody;
        setRevision(result.content_revision);
        lastWrite = result;
        savedAt = now();
        waitingSince = null;
        error = null;
        status = 'saved';
        if (title === sentTitle && body === sentBody) {
            dirty = false;
            dropDraft();
        } else {
            // The text moved while the request was out: it is still unsaved, and the draft
            // now names the copy that was just acknowledged.
            dirty = true;
            keepDraft();
        }
        notify();
        return 'saved';
    };

    const save = (
        trigger: SaveTrigger,
        opts: { supersede?: boolean } = {},
    ): Promise<SaveOutcome> => {
        const run = queue.then(() => runSave(trigger, opts));
        queue = run.catch(() => undefined);
        return run;
    };

    const change = (copy: PageCopy) => {
        title = copy.title;
        body = copy.body;
        const unchanged = title === serverTitle && body === serverBody;
        dirty = !unchanged;
        // Typing on after a conflict is still mine: what a "keep mine" hands back.
        if (status === 'conflict' && conflict) conflict = { ...conflict, mine: { title, body } };
        if (status !== 'conflict') {
            if (unchanged) {
                status = 'saved';
                waitingSince = null;
            } else if (status !== 'waiting') {
                // A publication in progress is not cancelled by typing: the notice stays until
                // a later save answers.
                status = 'kept';
                error = null;
            }
        }
        if (unchanged) dropDraft();
        else keepDraft();
        notify();
    };

    const shouldBackgroundSave = (): boolean => {
        if (!dirty || status === 'saving' || status === 'conflict') return false;
        return lastAttemptAt === null || now() - lastAttemptAt >= BACKGROUND_SAVE_INTERVAL_MS;
    };

    const resolveConflict = (which: 'theirs' | 'copy'): PageCopy & { mine?: PageCopy } => {
        const mine = conflict?.mine ?? { title, body };
        const theirs = conflict?.theirs;
        if (!theirs) return which === 'copy' ? { title, body, mine } : { title, body };

        // The editor's serialisation, so that the loaded copy is not immediately "dirty".
        const adopted = normalise(theirs.body);
        baseHash = theirs.body_hash;
        // Someone else's copy was read back, so it exists: from now on only changes are sent.
        exists = true;
        serverTitle = theirs.title;
        serverBody = adopted;
        title = theirs.title;
        body = adopted;
        dirty = false;
        status = 'saved';
        conflict = null;
        error = null;
        waitingSince = null;
        dropDraft();
        notify();
        return which === 'copy'
            ? { title: theirs.title, body: adopted, mine }
            : { title: theirs.title, body: adopted };
    };

    return {
        getState: () => current,
        subscribe(listener) {
            listeners.add(listener);
            return () => {
                listeners.delete(listener);
            };
        },
        change,
        save,
        shouldBackgroundSave,
        resolveConflict,
    };
}
