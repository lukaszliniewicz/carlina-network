/**
 * The non-UI half of the text editor (lessons plan P4): the device copy of a draft, the save
 * engine, and the paste cleaner. Invented text throughout; the api, the clock and the storage
 * are fakes, so every branch runs without a browser.
 */
import assert from 'node:assert/strict';
import test from 'node:test';
import { JSDOM } from 'jsdom';
import type { CoursePage, CoursePageWrite } from '../src/api/lms/pages.ts';
import {
    clearDeviceDraft,
    deviceDraftKey,
    readDeviceDraft,
    restoreOffer,
    writeDeviceDraft,
    type DeviceDraft,
} from '../src/features/lms/pages/textEditor/pageDeviceDraft.ts';
import {
    BACKGROUND_SAVE_INTERVAL_MS,
    createPageSaver,
    type PageSaverOptions,
    type PageWriteParams,
} from '../src/features/lms/pages/textEditor/pageSaver.ts';
import { cleanPastedHtml } from '../src/features/lms/pages/textEditor/pastePageHtml.ts';
import { loadPageSchema } from './helpers/lms-page-schema.mjs';

// The cleaner runs on DOMParser; in Node the test supplies one.
const dom = new JSDOM('');
globalThis.DOMParser = dom.window.DOMParser as unknown as typeof DOMParser;

// The page's own embed rule, from the same bundle the schema test loads.
const { isPageEmbedUrl, close: closePageSchema } = await loadPageSchema();
closePageSchema();
const clean = (html: string) => cleanPastedHtml(html, isPageEmbedUrl).html;

/* ------------------------------------------------------------------ */
/* Fakes                                                               */
/* ------------------------------------------------------------------ */

const memoryStorage = (refuseWrites = false) => {
    const items = new Map<string, string>();
    return {
        items,
        getItem(key: string): string | null {
            return items.get(key) ?? null;
        },
        setItem(key: string, value: string): void {
            if (refuseWrites) throw new Error('QuotaExceededError');
            items.set(key, value);
        },
        removeItem(key: string): void {
            items.delete(key);
        },
    };
};

const draft: DeviceDraft = {
    courseId: 3,
    pageId: 41,
    baseHash: 'hash-a',
    title: 'Systems',
    body: '<p>Unsaved.</p>',
    keptAt: 1_700_000_000_000,
};

const page = (overrides: Partial<CoursePage> = {}): CoursePage => ({
    id: 41,
    syllabus_id: 7,
    title: 'Systems',
    language: 'en',
    source_language: 'en',
    fallback: false,
    body: '<p>Start here.</p>',
    body_hash: 'hash-a',
    word_count: 2,
    reading_minutes: 1,
    outline: [],
    state: 'draft',
    differs_from_published: false,
    updated_at: '2026-12-08T10:00:00Z',
    ...overrides,
});

const written = (overrides: Partial<CoursePage> = {}, revision = 6): CoursePageWrite => ({
    ...page(overrides),
    content_revision: revision,
    removed: [],
    checks: [],
    dry_run: false,
});

/** An axios-shaped WP_Error for the page routes. */
const apiError = (code: string, data: Record<string, unknown> = {}, status = 409) =>
    Object.assign(new Error(code), {
        isAxiosError: true,
        response: { status, data: { code, message: `${code} from the server`, data } },
    });

type Answer = { ok: CoursePageWrite } | { fail: unknown };

/** A server that remembers its page and answers writes from a queue. */
const fakeApi = (initial: CoursePage) => {
    const state = { page: initial };
    const writes: PageWriteParams[] = [];
    const reads: CoursePage[] = [];
    const answers: Answer[] = [];
    const api: PageSaverOptions['api'] = {
        write: async (params) => {
            writes.push(params);
            const answer = answers.shift();
            if (!answer) throw new Error('the test queued no answer for this write');
            if ('fail' in answer) throw answer.fail;
            state.page = { ...answer.ok };
            return answer.ok;
        },
        read: async () => {
            reads.push(state.page);
            return state.page;
        },
    };
    return { api, writes, reads, answers, state };
};

const harness = (
    api: PageSaverOptions['api'],
    options: {
        initial?: CoursePage;
        revision?: number;
        storage?: ReturnType<typeof memoryStorage>;
        normalise?: (body: string) => string;
    } = {},
) => {
    const initial = options.initial ?? page();
    const storage = options.storage ?? memoryStorage();
    const clock = { at: 1_000 };
    const revisions: number[] = [];
    let revision = options.revision ?? 5;
    const saver = createPageSaver({
        courseId: 3,
        pageId: initial.id,
        initial: { title: initial.title, body: initial.body, body_hash: initial.body_hash },
        api,
        getRevision: () => revision,
        setRevision: (next) => {
            revision = next;
            revisions.push(next);
        },
        storage,
        now: () => clock.at,
        ...(options.normalise ? { normalise: options.normalise } : {}),
    });
    return { saver, storage, clock, revisions, revision: () => revision };
};

const tick = () => new Promise((resolve) => setImmediate(resolve));

/* ------------------------------------------------------------------ */
/* The device draft                                                    */
/* ------------------------------------------------------------------ */

test('a device draft is kept under the text it belongs to', () => {
    const storage = memoryStorage();
    assert.equal(deviceDraftKey(3, 41), 'iarf-lms-text-draft:3:41');
    assert.equal(readDeviceDraft(storage, 3, 41), null);

    assert.equal(writeDeviceDraft(storage, draft), true);
    assert.deepEqual(readDeviceDraft(storage, 3, 41), draft);

    clearDeviceDraft(storage, 3, 41);
    assert.equal(readDeviceDraft(storage, 3, 41), null);
});

test('a device draft that cannot be believed is not offered', () => {
    const storage = memoryStorage();
    writeDeviceDraft(storage, draft);

    assert.equal(readDeviceDraft(storage, 4, 41), null, 'another course is not this draft');
    assert.equal(readDeviceDraft(storage, 3, 42), null, 'another text is not this draft');

    storage.setItem(deviceDraftKey(3, 41), '{not json');
    assert.equal(readDeviceDraft(storage, 3, 41), null);

    storage.setItem(deviceDraftKey(3, 41), JSON.stringify({ ...draft, body: 7 }));
    assert.equal(readDeviceDraft(storage, 3, 41), null);

    storage.setItem(deviceDraftKey(3, 41), JSON.stringify({ ...draft, keptAt: 'yesterday' }));
    assert.equal(readDeviceDraft(storage, 3, 41), null);
});

test('a storage that refuses writes says so instead of throwing', () => {
    const storage = memoryStorage(true);
    assert.equal(writeDeviceDraft(storage, draft), false);
    assert.equal(storage.items.size, 0);
    assert.doesNotThrow(() => clearDeviceDraft(storage, 3, 41));
});

test('a draft is offered back only against the copy it grew from', () => {
    const server = { title: 'Systems', body: '<p>Start here.</p>', body_hash: 'hash-a' };

    assert.equal(restoreOffer(server, null), 'none');
    assert.equal(
        restoreOffer(server, { ...draft, body: '<p>Start here.</p>' }),
        'none',
        'a draft that says nothing new is no draft',
    );
    assert.equal(restoreOffer(server, draft), 'same_base');
    assert.equal(
        restoreOffer({ ...server, body_hash: 'hash-b' }, draft),
        'other_base',
        'the server moved on: offer the draft as a copy only',
    );
    assert.equal(restoreOffer(server, { ...draft, baseHash: null }), 'other_base');
});

/* ------------------------------------------------------------------ */
/* The save engine                                                     */
/* ------------------------------------------------------------------ */

test('an edit is kept on the device, then saved with the revision it was read at', async () => {
    const initial = page();
    const server = fakeApi(initial);
    const { saver, storage, revisions, clock } = harness(server.api, { initial });

    saver.change({ title: 'Systems', body: '<p>Start here, then read on.</p>' });
    assert.equal(saver.getState().status, 'kept');
    assert.equal(saver.getState().dirty, true);
    assert.deepEqual(readDeviceDraft(storage, 3, 41), {
        courseId: 3,
        pageId: 41,
        baseHash: 'hash-a',
        title: 'Systems',
        body: '<p>Start here, then read on.</p>',
        keptAt: 1_000,
    });

    server.answers.push({
        ok: written({ body: '<p>Start here, then read on.</p>', body_hash: 'hash-b' }),
    });
    clock.at = 2_000;

    assert.equal(await saver.save('button'), 'saved');
    // The title did not change, so it is not sent: the server keeps whatever it holds.
    assert.deepEqual(server.writes, [
        {
            body: '<p>Start here, then read on.</p>',
            expected_body_hash: 'hash-a',
            expected_revision: 5,
        },
    ]);
    const state = saver.getState();
    assert.equal(state.status, 'saved');
    assert.equal(state.dirty, false);
    assert.equal(state.savedAt, 2_000);
    assert.equal(state.lastWrite?.body_hash, 'hash-b');
    assert.deepEqual(revisions, [6]);
    assert.equal(readDeviceDraft(storage, 3, 41), null);
});

test('a clean text sends nothing', async () => {
    const server = fakeApi(page());
    const { saver } = harness(server.api);

    assert.equal(await saver.save('button'), 'unchanged');
    assert.equal(server.writes.length, 0);
    assert.equal(saver.getState().status, 'saved');

    saver.change({ title: 'Systems', body: '<p>Start here.</p>' });
    assert.equal(saver.getState().dirty, false, 'back to the server copy');
    assert.equal(await saver.save('leave'), 'unchanged');
    assert.equal(server.writes.length, 0);
});

test('a stale course revision is repaired silently when the text did not move', async () => {
    const initial = page();
    const server = fakeApi(initial);
    const { saver, revisions } = harness(server.api, { initial });
    saver.change({ title: 'Systems', body: '<p>Start here, then read on.</p>' });

    server.answers.push({ fail: apiError('course_revision_conflict', { content_revision: 9 }) });
    server.answers.push({ ok: written({ body_hash: 'hash-b' }, 10) });

    assert.equal(await saver.save('button'), 'saved');
    assert.equal(server.writes.length, 2);
    assert.equal(server.writes[0]?.expected_revision, 5);
    assert.equal(server.writes[1]?.expected_revision, 9, 'the read revision is used');
    assert.deepEqual(revisions, [9, 10]);
    assert.equal(saver.getState().status, 'saved');
});

test('a stale revision on a text that moved is a conflict, not a retry', async () => {
    const initial = page();
    const server = fakeApi(initial);
    const { saver } = harness(server.api, { initial });
    saver.change({ title: 'Systems', body: '<p>Mine.</p>' });

    server.answers.push({ fail: apiError('course_revision_conflict', { content_revision: 9 }) });
    server.state.page = page({ body: '<p>Theirs.</p>', body_hash: 'hash-z' });

    assert.equal(await saver.save('button'), 'conflict');
    assert.equal(server.writes.length, 1, 'no write over the other editor');
    const state = saver.getState();
    assert.equal(state.status, 'conflict');
    assert.equal(state.conflict?.theirs.body_hash, 'hash-z');
    assert.deepEqual(state.conflict?.mine, { title: 'Systems', body: '<p>Mine.</p>' });
    assert.equal(state.dirty, true);
});

test('a text that changed under the editor is a conflict, whichever guard caught it', async () => {
    const initial = page();
    const server = fakeApi(initial);
    const { saver, storage } = harness(server.api, { initial });
    saver.change({ title: 'Systems', body: '<p>Mine.</p>' });

    server.answers.push({ fail: apiError('page_changed') });
    server.state.page = page({
        title: 'Systems, revised',
        body: '<p>Theirs.</p>',
        body_hash: 'hash-z',
    });

    assert.equal(await saver.save('button'), 'conflict');
    assert.equal(saver.getState().conflict?.theirs.title, 'Systems, revised');
    assert.notEqual(readDeviceDraft(storage, 3, 41), null, 'the work stays on the device');

    assert.deepEqual(saver.resolveConflict('theirs'), {
        title: 'Systems, revised',
        body: '<p>Theirs.</p>',
    });
    assert.equal(saver.getState().status, 'saved');
    assert.equal(saver.getState().dirty, false);
    assert.equal(saver.getState().conflict, null);
    assert.equal(readDeviceDraft(storage, 3, 41), null);
});

test('resolving a conflict with a copy also hands the editor text back', async () => {
    const initial = page();
    const server = fakeApi(initial);
    const { saver } = harness(server.api, { initial });
    saver.change({ title: 'Systems', body: '<p>Mine.</p>' });

    server.answers.push({ fail: apiError('page_changed') });
    server.state.page = page({ body: '<p>Theirs.</p>', body_hash: 'hash-z' });
    await saver.save('button');

    assert.deepEqual(saver.resolveConflict('copy'), {
        title: 'Systems',
        body: '<p>Theirs.</p>',
        mine: { title: 'Systems', body: '<p>Mine.</p>' },
    });
});

test('a publication in progress is a wait, and the text is saved after it', async () => {
    const initial = page();
    const server = fakeApi(initial);
    const { saver, storage, clock } = harness(server.api, { initial });
    saver.change({ title: 'Systems', body: '<p>Start here, then read on.</p>' });

    server.answers.push({
        fail: apiError('publication_candidate_active', { since: '2026-12-09T09:00:00Z' }),
    });

    assert.equal(await saver.save('button'), 'waiting');
    const waiting = saver.getState();
    assert.equal(waiting.status, 'waiting');
    assert.equal(waiting.waitingSince, '2026-12-09T09:00:00Z');
    assert.equal(waiting.dirty, true);
    assert.equal(server.writes[0]?.supersede_candidate, undefined);
    assert.notEqual(readDeviceDraft(storage, 3, 41), null);

    assert.equal(saver.shouldBackgroundSave(), false, 'not straight after an attempt');
    clock.at += BACKGROUND_SAVE_INTERVAL_MS;
    assert.equal(saver.shouldBackgroundSave(), true);

    server.answers.push({ ok: written({ body_hash: 'hash-b' }) });
    assert.equal(await saver.save('background'), 'saved');
    assert.equal(server.writes[1]?.supersede_candidate, undefined, 'the timer never cancels');
    assert.equal(saver.getState().waitingSince, null);
});

test('only the Save button may save through a publication', async () => {
    const initial = page();
    const server = fakeApi(initial);
    const { saver } = harness(server.api, { initial });
    saver.change({ title: 'Systems', body: '<p>Start here, then read on.</p>' });

    server.answers.push({ fail: apiError('publication_candidate_active', { since: null }) });
    assert.equal(await saver.save('shortcut', { supersede: true }), 'waiting');
    assert.equal(saver.getState().waitingSince, null, 'the server may not say');
    assert.equal(server.writes[0]?.supersede_candidate, undefined);

    server.answers.push({ ok: written({ body_hash: 'hash-b' }) });
    assert.equal(await saver.save('button', { supersede: true }), 'saved');
    assert.equal(server.writes[1]?.supersede_candidate, true);
});

test('a body edit sends no title, so a title changed elsewhere is not written back', async () => {
    const initial = page();
    const server = fakeApi(initial);
    const { saver } = harness(server.api, { initial });
    saver.change({ title: 'Systems', body: '<p>Start here, again.</p>' });
    server.answers.push({
        ok: written({ body: '<p>Start here, again.</p>', body_hash: 'hash-b' }),
    });
    assert.equal(await saver.save('button'), 'saved');
    assert.equal('title' in server.writes[0], false);
    assert.equal(server.writes[0].body, '<p>Start here, again.</p>');
    assert.equal(server.writes[0].expected_body_hash, 'hash-a');
});

test('a title edit sends no body and no hash', async () => {
    const initial = page();
    const server = fakeApi(initial);
    const { saver } = harness(server.api, { initial });
    saver.change({ title: 'Systems thinking', body: '<p>Start here.</p>' });
    server.answers.push({ ok: written({ title: 'Systems thinking' }) });
    assert.equal(await saver.save('button'), 'saved');
    assert.equal(server.writes[0].title, 'Systems thinking');
    assert.equal('body' in server.writes[0], false);
    assert.equal('expected_body_hash' in server.writes[0], false);
    assert.equal(saver.getState().dirty, false);
});

test('what is typed after a conflict is what "keep mine" hands back', async () => {
    const initial = page();
    const server = fakeApi(initial);
    const { saver } = harness(server.api, { initial });
    saver.change({ title: 'Systems', body: '<p>Mine.</p>' });
    server.answers.push({ fail: apiError('page_changed') });
    server.state.page = page({ body: '<p>Theirs.</p>', body_hash: 'hash-z' });
    assert.equal(await saver.save('button'), 'conflict');
    saver.change({ title: 'Systems', body: '<p>Mine, and more.</p>' });
    assert.equal(saver.getState().status, 'conflict');
    assert.deepEqual(saver.resolveConflict('copy').mine, {
        title: 'Systems',
        body: '<p>Mine, and more.</p>',
    });
});

test('a device that refuses the copy is not called a keeper', async () => {
    const initial = page();
    const server = fakeApi(initial);
    const { saver } = harness(server.api, { initial, storage: memoryStorage(true) });
    saver.change({ title: 'Systems', body: '<p>Too much.</p>' });
    assert.equal(saver.getState().status, 'kept');
    assert.equal(saver.getState().deviceKept, false);
    server.answers.push({ ok: written({ body: '<p>Too much.</p>', body_hash: 'hash-b' }) });
    assert.equal(await saver.save('button'), 'saved');
    assert.equal(saver.getState().deviceKept, true);
});

test('a refused body is an error that keeps the text', async () => {
    const initial = page();
    const server = fakeApi(initial);
    const { saver, storage } = harness(server.api, { initial });
    saver.change({
        title: 'Systems',
        body: '<p>Start here.<iframe src="https://example.test/"></iframe></p>',
    });

    const place = { path: 'body > p > iframe', tag: 'iframe', reason: 'element_not_allowed' };
    server.answers.push({ fail: apiError('page_markup_refused', { place }, 422) });

    assert.equal(await saver.save('button'), 'error');
    const state = saver.getState();
    assert.equal(state.status, 'error');
    assert.equal(state.error?.code, 'page_markup_refused');
    assert.equal(state.error?.message, 'page_markup_refused from the server');
    assert.deepEqual(state.error?.place, place);
    assert.equal(state.dirty, true);
    assert.notEqual(readDeviceDraft(storage, 3, 41), null);
});

test('a save that fails for no code still says something useful', async () => {
    const initial = page();
    const server = fakeApi(initial);
    const { saver } = harness(server.api, { initial });
    saver.change({ title: 'Systems', body: '<p>Start here, then read on.</p>' });

    server.answers.push({ fail: new Error('Network Error') });

    assert.equal(await saver.save('button'), 'error');
    assert.equal(saver.getState().error?.message, 'Network Error');
    assert.equal(saver.getState().error?.code, undefined);
});

test('an edit made while the request is out is still unsaved afterwards', async () => {
    const initial = page();
    const storage = memoryStorage();
    const writes: PageWriteParams[] = [];
    let release: ((value: CoursePageWrite) => void) | undefined;
    const saver = createPageSaver({
        courseId: 3,
        pageId: 41,
        initial: { title: initial.title, body: initial.body, body_hash: initial.body_hash },
        api: {
            write: (params) => {
                writes.push(params);
                return new Promise<CoursePageWrite>((resolve) => {
                    release = resolve;
                });
            },
            read: async () => initial,
        },
        getRevision: () => 5,
        setRevision: () => undefined,
        storage,
        now: () => 1_000,
    });

    saver.change({ title: 'Systems', body: '<p>First edit.</p>' });
    const pending = saver.save('button');
    await tick();

    assert.equal(saver.getState().status, 'saving');
    saver.change({ title: 'Systems', body: '<p>Second edit, made while saving.</p>' });
    assert.equal(saver.getState().dirty, true);

    release?.(written({ body: '<p>First edit.</p>', body_hash: 'hash-b' }));
    assert.equal(await pending, 'saved');

    const state = saver.getState();
    assert.equal(state.status, 'saved');
    assert.equal(state.dirty, true, 'the second edit is not on the server yet');
    assert.equal(state.lastWrite?.body_hash, 'hash-b');
    assert.deepEqual(readDeviceDraft(storage, 3, 41), {
        courseId: 3,
        pageId: 41,
        baseHash: 'hash-b',
        title: 'Systems',
        body: '<p>Second edit, made while saving.</p>',
        keptAt: 1_000,
    });
});

test('a second save waits for the first and then saves what is still dirty', async () => {
    const initial = page();
    const writes: PageWriteParams[] = [];
    const releases: Array<(value: CoursePageWrite) => void> = [];
    const saver = createPageSaver({
        courseId: 3,
        pageId: 41,
        initial: { title: initial.title, body: initial.body, body_hash: initial.body_hash },
        api: {
            write: (params) => {
                writes.push(params);
                return new Promise<CoursePageWrite>((resolve) => {
                    releases.push(resolve);
                });
            },
            read: async () => initial,
        },
        getRevision: () => 5,
        setRevision: () => undefined,
        storage: memoryStorage(),
        now: () => 1_000,
    });

    saver.change({ title: 'Systems', body: '<p>First edit.</p>' });
    const first = saver.save('button');
    await tick();
    saver.change({ title: 'Systems', body: '<p>Second edit.</p>' });
    const second = saver.save('shortcut');
    await tick();
    assert.equal(writes.length, 1, 'one write at a time');

    releases[0]?.(written({ body: '<p>First edit.</p>', body_hash: 'hash-b' }));
    assert.equal(await first, 'saved');
    await tick();
    assert.equal(writes.length, 2, 'the second call saved the pending edit');
    releases[1]?.(written({ body: '<p>Second edit.</p>', body_hash: 'hash-c' }));
    assert.equal(await second, 'saved');
});

test('the background timer has its own pace', async () => {
    const initial = page();
    const server = fakeApi(initial);
    const { saver, clock } = harness(server.api, { initial });

    assert.equal(saver.shouldBackgroundSave(), false, 'nothing to save');

    saver.change({ title: 'Systems', body: '<p>Start here, then read on.</p>' });
    assert.equal(saver.shouldBackgroundSave(), true, 'never tried yet');

    server.answers.push({
        fail: apiError('publication_candidate_active', { since: '2026-12-09T09:00:00Z' }),
    });
    await saver.save('background');
    assert.equal(saver.shouldBackgroundSave(), false, 'not straight after an attempt');

    clock.at += BACKGROUND_SAVE_INTERVAL_MS - 1;
    assert.equal(saver.shouldBackgroundSave(), false, 'not before the minute is up');
    clock.at += 1;
    assert.equal(saver.shouldBackgroundSave(), true);

    server.answers.push({ fail: apiError('page_changed') });
    server.state.page = page({ body: '<p>Theirs.</p>', body_hash: 'hash-z' });
    await saver.save('background');
    assert.equal(saver.getState().status, 'conflict');
    clock.at += BACKGROUND_SAVE_INTERVAL_MS;
    assert.equal(saver.shouldBackgroundSave(), false, 'a conflict is the editor’s to settle');
});

test('subscribers hear about each step and can leave', async () => {
    const server = fakeApi(page());
    const { saver } = harness(server.api);
    const heard: string[] = [];
    const unsubscribe = saver.subscribe((state) => heard.push(state.status));

    saver.change({ title: 'Systems', body: '<p>Mine.</p>' });
    server.answers.push({ ok: written({ body_hash: 'hash-b' }) });
    await saver.save('button');
    unsubscribe();
    saver.change({ title: 'Systems', body: '<p>Mine again.</p>' });

    assert.deepEqual(heard, ['kept', 'saving', 'saved']);
});

test('getState hands out one object until something changes', () => {
    const server = fakeApi(page());
    const { saver } = harness(server.api);

    const before = saver.getState();
    assert.equal(saver.getState(), before, 'the same object, or useSyncExternalStore loops');

    const seen: unknown[] = [];
    const unsubscribe = saver.subscribe((state) => seen.push(state));
    saver.change({ title: 'Systems', body: '<p>Mine.</p>' });
    unsubscribe();

    assert.notEqual(saver.getState(), before, 'a change makes a new snapshot');
    assert.equal(seen[0], saver.getState(), 'listeners hear the snapshot getState returns');
});

test('typing does not drop the publication notice', async () => {
    const initial = page();
    const server = fakeApi(initial);
    const { saver } = harness(server.api, { initial });
    saver.change({ title: 'Systems', body: '<p>Start here, then read on.</p>' });

    server.answers.push({
        fail: apiError('publication_candidate_active', { since: '2026-12-09T09:00:00Z' }),
    });
    assert.equal(await saver.save('button'), 'waiting');

    saver.change({ title: 'Systems', body: '<p>Another line, while waiting.</p>' });
    const state = saver.getState();
    assert.equal(state.status, 'waiting');
    assert.equal(state.waitingSince, '2026-12-09T09:00:00Z');
    assert.equal(state.dirty, true);

    server.answers.push({ ok: written({ body_hash: 'hash-b' }) });
    assert.equal(await saver.save('button'), 'saved');
    assert.equal(saver.getState().status, 'saved');
    assert.equal(saver.getState().waitingSince, null);
});

test("a loaded server copy is adopted through the editor's serialiser", async () => {
    const initial = page();
    const server = fakeApi(initial);
    const { saver } = harness(server.api, {
        initial,
        normalise: (value) => value.trim(),
    });
    saver.change({ title: 'Mine', body: '<p>Mine.</p>' });

    server.answers.push({ fail: apiError('page_changed') });
    server.state.page = page({
        title: 'Their title',
        body: '  <p>Theirs.</p>  ',
        body_hash: 'hash-z',
    });
    assert.equal(await saver.save('button'), 'conflict');

    const next = saver.resolveConflict('theirs');
    assert.deepEqual(next, { title: 'Their title', body: '<p>Theirs.</p>' });

    saver.change({ title: next.title, body: next.body });
    assert.equal(saver.getState().dirty, false, 'the loaded copy is not an edit');
});

/* ------------------------------------------------------------------ */
/* Pasting                                                             */
/* ------------------------------------------------------------------ */

// A Google Docs clipboard fragment: the not-bold <b> wrapper, headings as h1 and h2, styled
// spans for a bold lead-in and an italic aside, a list with a paragraph in every item, and a
// redirect link.
const googleDocs =
    '<meta charset="utf-8"><b style="font-weight:normal;" id="docs-internal-guid-4f0c1a2b-7fff-1d2e-9a3f-0123456789ab">' +
    '<h1 dir="ltr"><span style="font-size:20pt;font-family:Arial;color:#000000;font-weight:400;">What a system is</span></h1>' +
    '<p dir="ltr"><span style="font-size:11pt;font-family:Arial;font-weight:700;">Bold lead-in.</span>' +
    '<span style="font-size:11pt;font-family:Arial;"> The rest of the sentence.</span>' +
    '<span style="font-size:11pt;font-family:Arial;font-style:italic;"> Italic aside.</span></p>' +
    '<h2 dir="ltr"><span style="font-size:16pt;font-weight:400;">Reading</span></h2>' +
    '<ul><li dir="ltr" style="list-style-type:disc;"><p dir="ltr"><span style="font-weight:700;">First</span><span> item</span></p></li>' +
    '<li dir="ltr" style="list-style-type:disc;"><p dir="ltr"><span>Second item</span></p></li></ul>' +
    '<p dir="ltr"><a href="https://www.google.com/url?q=https://example.org/reading&amp;sa=D&amp;ust=1730000000000000&amp;usg=AOvVaw0abc" style="text-decoration:none;">' +
    '<span style="color:#1155cc;text-decoration:underline;">example.org/reading</span></a></p>' +
    '<p dir="ltr"><span style="font-weight:700;font-style:italic;">Both at once.</span></p>' +
    '<span style="font-weight:400;"> </span></b>';

test('a Google Docs paste loses its styling and keeps its structure', () => {
    assert.equal(
        clean(googleDocs),
        '<h2>What a system is</h2>' +
            '<p><strong>Bold lead-in.</strong> The rest of the sentence.<em> Italic aside.</em></p>' +
            '<h2>Reading</h2>' +
            '<ul><li><strong>First</strong> item</li><li>Second item</li></ul>' +
            '<p><a href="https://example.org/reading">example.org/reading</a></p>' +
            '<p><strong><em>Both at once.</em></strong></p>',
    );
});

// A Word fragment: WordSection1, MsoNormal paragraphs, the void o:p tag, an h1, bold and
// italic runs, and list paragraphs whose class and mso-list style are dropped.
const word =
    '<div class=WordSection1><h1>Systems<o:p></o:p></h1>' +
    '<p class=MsoNormal>Plain line.<o:p></o:p></p>' +
    '<p class=MsoNormal><b>Bold lead-in.</b> Then text.<o:p></o:p></p>' +
    "<p class=MsoNormal><span style='font-style:italic'>Italic.</span><o:p></o:p></p>" +
    "<p class=MsoListParagraphCxSpFirst style='text-indent:-18.0pt;mso-list:l0 level1 lfo1'><![if !supportLists]>" +
    "<span style='font-family:Symbol'>·<span style='font:7.0pt \"Times New Roman\"'>&nbsp;&nbsp;&nbsp; </span></span><![endif]>First point<o:p></o:p></p>" +
    "<p class=MsoListParagraphCxSpLast style='text-indent:-18.0pt;mso-list:l0 level1 lfo1'><![if !supportLists]>" +
    "<span style='font-family:Symbol'>·<span style='font:7.0pt \"Times New Roman\"'>&nbsp;&nbsp;&nbsp; </span></span><![endif]>Second point<o:p></o:p></p></div>";

test('a Word paste keeps its paragraphs, and its list paragraphs stay paragraphs', () => {
    assert.equal(
        clean(word),
        '<h2>Systems</h2>' +
            '<p>Plain line.</p>' +
            '<p><strong>Bold lead-in.</strong> Then text.</p>' +
            '<p><em>Italic.</em></p>' +
            '<p>·&nbsp;&nbsp;&nbsp; First point</p>' +
            '<p>·&nbsp;&nbsp;&nbsp; Second point</p>',
    );
});

test('nothing executable survives a paste', () => {
    assert.equal(
        clean(
            '<p onclick="steal()">x</p><script>alert(1)</script><a href="javascript:alert(1)">y</a>' +
                '<iframe src="https://example.test/"></iframe>',
        ),
        '<p>x</p>y',
    );
    assert.equal(clean('<p><span style="font-weight:700"> </span>text</p>'), '<p> text</p>');
    assert.equal(clean(''), '');
});

test("a text's own figure survives cut and paste in its stored form, and a diagram whole", () => {
    assert.equal(
        clean(
            '<p>Before</p><figure class="iarf-figure" data-iarf-width="small" style="margin:0" onclick="x()">' +
                '<img data-iarf-attachment-id="42" alt="A lamp" src="https://network.invalid/wp-json/iarf/v1/assets/a/large" width="300">' +
                '<figcaption><em>Lit</em> at dusk</figcaption></figure>',
        ),
        '<p>Before</p><figure class="iarf-figure" data-iarf-width="small"><img data-iarf-attachment-id="42" alt="A lamp"><figcaption>Lit at dusk</figcaption></figure>',
    );
    // A figure naming no attachment, or an odd width, is not carried.
    assert.equal(
        clean('<figure class="iarf-figure"><img src="https://example.org/a.png" alt="x"></figure>'),
        '',
    );
    assert.equal(
        clean(
            '<figure class="iarf-figure" data-iarf-width="huge"><img data-iarf-attachment-id="7" alt=""></figure>',
        ),
        '<figure class="iarf-figure"><img data-iarf-attachment-id="7" alt=""></figure>',
    );
    const diagram =
        '<figure class="iarf-mermaid"><div class="iarf-mermaid-header"><span class="iarf-mermaid-badge">Diagram</span></div>' +
        '<div class="iarf-mermaid-stage"><pre class="iarf-mermaid-source"><code class="language-mermaid">graph LR\n  A --&gt; B</code></pre></div></figure>';
    assert.equal(clean(diagram), diagram);
});

test('a copy of a text keeps its recording times, material links, local times and embeds', () => {
    const copied =
        '<p>Listen at <a class="iarf-lms-seek" data-iarf-seek="582" data-iarf-slot="7" href="#recording">09:42</a>, ' +
        'read <a class="iarf-lms-material" data-iarf-resource-id="137" data-iarf-page="16" href="https://example.org/reading.pdf" target="_blank">the reading</a>, ' +
        'meet at <time class="iarf-local-time" datetime="2026-12-26T10:00:00.000Z" data-iarf-source-local="26-12-2026 10:00" data-iarf-source-timezone="Europe/Warsaw" contenteditable="false" title="Original">10:00</time>.</p>' +
        '<div class="aspect-video w-full my-3 iarf-iframe-wrapper"><iframe src="https://www.youtube-nocookie.com/embed/abc" frameborder="0" allowfullscreen="true" class="w-full h-full rounded-lg"></iframe></div>';
    assert.equal(
        cleanPastedHtml(copied, isPageEmbedUrl).html,
        '<p>Listen at <a class="iarf-lms-seek" data-iarf-seek="582" data-iarf-slot="7" href="#recording">09:42</a>, ' +
            'read <a class="iarf-lms-material" data-iarf-resource-id="137" data-iarf-page="16" href="https://example.org/reading.pdf">the reading</a>, ' +
            'meet at <time class="iarf-local-time" datetime="2026-12-26T10:00:00.000Z" data-iarf-source-local="26-12-2026 10:00" data-iarf-source-timezone="Europe/Warsaw">10:00</time>.</p>' +
            '<iframe src="https://www.youtube-nocookie.com/embed/abc"></iframe>',
    );
});

test('a recording time, material link or local time that fails the page checks keeps only its words', () => {
    assert.equal(
        clean(
            '<p><a class="iarf-lms-seek" data-iarf-seek="09:42" href="#recording">09:42</a> ' +
                '<a class="iarf-lms-material" href="https://example.org/">the reading</a> ' +
                '<time class="iarf-local-time" datetime="tomorrow">10:00</time></p>',
        ),
        '<p>09:42 the reading 10:00</p>',
    );
});

test("a picture that is not one of the text's figures is left out and named by its alt text", () => {
    assert.deepEqual(
        cleanPastedHtml(
            '<p>Before</p><p><img src="file:///tmp/clip_image001.png" alt="Sales chart"> after</p>' +
                '<p><img src="data:image/png;base64,AAAA"> more</p>',
            isPageEmbedUrl,
        ),
        { html: '<p>Before</p><p> after</p><p> more</p>', pictures: ['Sales chart', ''] },
    );
    assert.deepEqual(cleanPastedHtml('<p>Plain text.</p>', isPageEmbedUrl).pictures, []);
});

/* ------------------------------------------------------------------ */
/* Translations (lessons plan P5)                                      */
/* ------------------------------------------------------------------ */

/** A saver for the German translation of text 41, the server answering from a queue. */
const translationHarness = (
    exists: boolean,
    storage = memoryStorage(),
    server: { missing: boolean } = { missing: false },
) => {
    const writes: PageWriteParams[] = [];
    const answers: Array<{ ok: CoursePageWrite } | { fail: unknown }> = [];
    let revision = 5;
    const saver = createPageSaver({
        courseId: 3,
        pageId: 41,
        language: 'de',
        exists,
        initial: exists
            ? { title: 'Systeme', body: '<p>Hier beginnen.</p>', body_hash: 'de-hash-a' }
            : { title: 'Systems', body: '<p>Start here.</p>', body_hash: null },
        api: {
            write: async (params) => {
                writes.push(params);
                const answer = answers.shift();
                if (!answer) throw new Error('the test queued no answer for this write');
                if ('fail' in answer) throw answer.fail;
                return answer.ok;
            },
            read: async () => {
                if (server.missing)
                    throw apiError('page_translation_not_found', { source: {} }, 404);
                return {
                    title: 'Systeme',
                    body: '<p>Von jemand anderem.</p>',
                    body_hash: 'de-hash-other',
                };
            },
        },
        getRevision: () => revision,
        setRevision: (next) => {
            revision = next;
        },
        storage,
        now: () => 1_000,
    });
    return { saver, writes, answers, storage, server };
};

test('a translation nobody has started is created whole on its first save, then saved by change', async () => {
    const { saver, writes, answers } = translationHarness(false);
    saver.change({ title: 'Systems', body: '<p>Hier beginnen.</p>' });
    answers.push({
        ok: written({ title: 'Systems', body: '<p>Hier beginnen.</p>', body_hash: 'de-hash-a' }),
    });
    assert.equal(await saver.save('button'), 'saved');
    // The title was not changed from the source copy, and it is sent all the same: the row is new.
    assert.deepEqual(writes[0], {
        title: 'Systems',
        body: '<p>Hier beginnen.</p>',
        expected_body_hash: null,
        expected_revision: 5,
    });
    saver.change({ title: 'Systems', body: '<p>Hier beginnen, bitte.</p>' });
    answers.push({
        ok: written({ body: '<p>Hier beginnen, bitte.</p>', body_hash: 'de-hash-b' }, 7),
    });
    assert.equal(await saver.save('button'), 'saved');
    assert.equal('title' in writes[1], false);
    assert.equal(writes[1].expected_body_hash, 'de-hash-a');
});

test('a translation keeps its device copy under its own language', async () => {
    const storage = memoryStorage();
    const { saver } = translationHarness(true, storage);
    saver.change({ title: 'Systeme', body: '<p>Ungespeichert.</p>' });
    assert.ok(storage.items.has(deviceDraftKey(3, 41, 'de')));
    assert.equal(storage.items.has(deviceDraftKey(3, 41)), false);
    assert.equal(readDeviceDraft(storage, 3, 41), null);
    assert.equal(readDeviceDraft(storage, 3, 41, 'de')?.body, '<p>Ungespeichert.</p>');
    assert.equal(readDeviceDraft(storage, 3, 41, 'nl'), null);
});

test('a translation that changed under the editor is a conflict', async () => {
    const { saver, answers } = translationHarness(true);
    saver.change({ title: 'Systeme', body: '<p>Meine Fassung.</p>' });
    answers.push({ fail: apiError('page_translation_changed', { body_hash: 'de-hash-other' }) });
    assert.equal(await saver.save('button'), 'conflict');
    assert.equal(saver.getState().conflict?.theirs.body, '<p>Von jemand anderem.</p>');
    assert.equal(saver.getState().conflict?.mine.body, '<p>Meine Fassung.</p>');
});

test('a draft kept for a translation not saved yet is offered back as it was', () => {
    const kept: DeviceDraft = { ...draft, language: 'de', baseHash: null };
    assert.equal(
        restoreOffer({ title: 'Systems', body: '<p>Start here.</p>', body_hash: null }, kept),
        'same_base',
    );
    // Once someone else has saved the translation, the draft is a copy to take from.
    assert.equal(
        restoreOffer({ title: 'Systeme', body: '<p>Anders.</p>', body_hash: 'de-hash-a' }, kept),
        'other_base',
    );
});

test('a translation not created yet still saves when the course moved meanwhile', async () => {
    const { saver, writes, answers } = translationHarness(false, memoryStorage(), {
        missing: true,
    });
    saver.change({ title: 'Systeme', body: '<p>Hier beginnen.</p>' });
    answers.push({ fail: apiError('course_revision_conflict', { content_revision: 9 }) });
    answers.push({
        ok: written(
            { title: 'Systeme', body: '<p>Hier beginnen.</p>', body_hash: 'de-hash-a' },
            10,
        ),
    });
    assert.equal(await saver.save('button'), 'saved');
    assert.equal(writes.length, 2);
    assert.equal(writes[1].expected_revision, 9);
    assert.equal(writes[1].expected_body_hash, null);
});

test('after taking the version someone else created, only changes are sent', async () => {
    const { saver, writes, answers } = translationHarness(false);
    saver.change({ title: 'Systeme', body: '<p>Meine Fassung.</p>' });
    answers.push({ fail: apiError('page_translation_changed', { body_hash: 'de-hash-other' }) });
    assert.equal(await saver.save('button'), 'conflict');
    saver.resolveConflict('theirs');
    saver.change({ title: 'Systeme', body: '<p>Von jemand anderem, verbessert.</p>' });
    answers.push({
        ok: written({ body: '<p>Von jemand anderem, verbessert.</p>', body_hash: 'de-hash-c' }, 7),
    });
    assert.equal(await saver.save('button'), 'saved');
    assert.equal('title' in writes[1], false);
    assert.equal(writes[1].expected_body_hash, 'de-hash-other');
});
