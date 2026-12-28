import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { build } from 'esbuild';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
let upload, forgetStartedUploads, hasStartedUpload;
before(async () => {
    const result = await build({
        stdin: {
            contents: `export { uploadCourseMedia } from './courseMediaUpload.ts';
                export { forgetStartedUploads, hasStartedUpload } from './courseMediaTransfer.ts';`,
            resolveDir: path.join(root, 'src/features/lms/pages/CourseWizard'),
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'esm',
        alias: { '@': path.join(root, 'src') },
        logLevel: 'silent',
        plugins: [
            {
                name: 'inert-media-providers',
                setup(b) {
                    b.onResolve({ filter: /^(@\/api|axios)$/ }, ({ path: p }) => ({
                        path: p,
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, ({ path: p }) => ({
                        loader: 'js',
                        contents:
                            p === 'axios'
                                ? 'export default {put:(...args)=>globalThis.mediaFixture.put(...args),isAxiosError:(error)=>Boolean(error&&error.isAxiosError),isCancel:(error)=>Boolean(error&&error.canceled)};'
                                : [
                                      'uploadCourseMediaFile',
                                      'startCourseMediaDriveUpload',
                                      'completeCourseMediaDriveUpload',
                                      'startCourseMediaYoutubeUpload',
                                      'claimCourseMediaYoutubeUpload',
                                      'getCourseMediaTracks',
                                      'preflightSessionDelivery',
                                  ]
                                      .map(
                                          (name) =>
                                              `export const ${name}=(...args)=>globalThis.mediaFixture.api('${name}',...args);`,
                                      )
                                      .join('\n'),
                    }));
                },
            },
        ],
    });
    ({
        uploadCourseMedia: upload,
        forgetStartedUploads,
        hasStartedUpload,
    } = await import(
        'data:text/javascript;base64,' +
            Buffer.from(result.outputFiles[0].contents).toString('base64')
    ));
});
after(() => {
    delete globalThis.mediaFixture;
    delete globalThis.window;
    delete globalThis.localStorage;
});
const file = { name: 'recording.mp4', type: 'video/mp4', size: 1024 };
const input = {
    file,
    isVideo: false,
    entityType: 'syllabus',
    entityId: 11,
    announceOnPublish: false,
};
const context = {
    entity_type: 'syllabus',
    entity_id: 11,
    role: 'main',
    language: 'pl',
    timeline_group: 'original',
    expected_revision: 7,
    announce_on_publish: false,
};
function fixture(controls = {}) {
    if (!controls.goesOn) forgetStartedUploads(42);
    const calls = [],
        revisions = [],
        progress = [],
        preflights = [];
    const receipts = new Map();
    globalThis.window = { IARF_Settings: { user_id: 7 } };
    installWpI18nStub();
    globalThis.localStorage = {
        getItem: (key) => receipts.get(key) ?? null,
        setItem: (key, value) => receipts.set(key, value),
        removeItem: (key) => receipts.delete(key),
    };
    globalThis.mediaFixture = {
        api: async (name, id, payload, context, onProgress) => {
            // The session preflight is recorded apart: the provider calls stay as they were.
            if (name === 'preflightSessionDelivery') {
                preflights.push([id, structuredClone(payload)]);
                return controls.preflight ?? { ready_to_upload: true, blockers: [] };
            }
            calls.push([
                name,
                id,
                name === 'uploadCourseMediaFile'
                    ? { file: structuredClone(payload), context: structuredClone(context) }
                    : structuredClone(payload),
            ]);
            if (controls.reject?.[name]) throw controls.reject[name];
            if (controls.fail === name) throw Error('provider rejected');
            onProgress?.(100);
            const defaults = {
                uploadCourseMediaFile: {
                    content_revision: 8,
                    library_version_id: 501,
                    library_version: { original_filename: 'saved.mp4' },
                    media_track: { id: 55 },
                },
                startCourseMediaDriveUpload: {
                    content_revision: 8,
                    library_version_id: 501,
                    upload_url: 'https://drive.example.test/upload',
                    gdrive_id: 'drive-id',
                    media_track: { id: 55 },
                },
                completeCourseMediaDriveUpload: {
                    content_revision: 9,
                    library_version_id: 501,
                    media_track: { id: 55 },
                },
                getCourseMediaTracks: { content_revision: 10 },
                startCourseMediaYoutubeUpload: {
                    content_revision: 9,
                    library_version_id: 502,
                    upload_url: 'https://youtube.example.test/upload',
                    media_track: { id: 55 },
                },
                claimCourseMediaYoutubeUpload: {
                    content_revision: 10,
                    media_track: {
                        id: 55,
                        sources: [
                            {
                                is_default: 1,
                                provider: 'youtube',
                                provider_ref: 'abcdefghijk',
                                library_version_id: 502,
                            },
                        ],
                    },
                },
            };
            return { ...defaults[name], ...controls[name] };
        },
        put: async (url, data, options) => {
            if (controls.provider) {
                calls.push(['put', url, options.headers['Content-Range'] || 'whole file']);
                return controls.provider(options, data);
            }
            calls.push(['put', url, { file: structuredClone(data), headers: options.headers }]);
            options.onUploadProgress?.({ loaded: data.size / 2 });
            if (controls.fail === 'put') throw Error('transport rejected');
            return {
                data:
                    controls.providerResult === undefined
                        ? { id: 'abcdefghijk' }
                        : controls.providerResult,
            };
        },
    };
    return {
        calls,
        receipts,
        revisions,
        progress,
        preflights,
        options: {
            courseId: 42,
            contentRevision: 7,
            sourceLanguage: 'pl',
            onRevision: (r) => revisions.push(r),
            onProgress: (p) => progress.push(p),
        },
    };
}
test('small upload preserves target/context, monotonic revision, progress and canonical result', async () => {
    const f = fixture();
    const result = await upload(input, f.options);
    assert.deepEqual(f.calls, [['uploadCourseMediaFile', 42, { file, context }]]);
    assert.deepEqual(f.revisions, [8]);
    assert.deepEqual(f.progress, [{ gdrive: 0, youtube: 0 }, { gdrive: 100 }]);
    assert.equal(result.library_version_id, 501);
    assert.equal(result.media_track.id, 55);
    assert.equal(result.library_version.original_filename, 'saved.mp4');
    assert.equal(Object.hasOwn(result, 'compatibility_file_version_id'), false);
    assert.equal(Object.hasOwn(result, 'compatibility_youtube_id'), false);
});
test('a session recording is checked by the delivery preflight before any bytes move', async () => {
    const f = fixture();
    await upload(input, f.options);
    assert.deepEqual(f.preflights, [
        [
            42,
            {
                expected_revision: 7,
                syllabus_id: 11,
                files: [
                    {
                        key: 'selected-file',
                        file_name: 'recording.mp4',
                        file_type: 'video/mp4',
                        file_size: 1024,
                        role: 'main',
                        language: 'pl',
                        timeline_group: 'original',
                    },
                ],
            },
        ],
    ]);
    const refused = fixture({
        preflight: {
            ready_to_upload: false,
            blockers: [
                {
                    code: 'unsafe_file_name',
                    stage: 'upload',
                    suggested_file_name: 'recording-1.mp4',
                },
            ],
        },
    });
    await assert.rejects(upload(input, refused.options), /Rename this file to recording-1\.mp4/);
    assert.deepEqual(refused.calls, [], 'nothing is sent when the preflight refuses');
});
test('100MiB boundary and larger subtitle files use direct upload', async () => {
    for (const [size, role] of [
        [100 * 1024 * 1024, 'main'],
        [101 * 1024 * 1024, 'subtitle'],
    ]) {
        const f = fixture();
        await upload({ ...input, file: { ...file, size }, role, isVideo: false }, f.options);
        assert.deepEqual(
            f.calls.map((c) => c[0]),
            ['uploadCourseMediaFile'],
        );
    }
});
test('large Drive upload chains staged identity, track and revision before completion', async () => {
    const f = fixture();
    const large = { ...file, size: 101 * 1024 * 1024 };
    await upload({ ...input, file: large }, f.options);
    assert.deepEqual(
        f.calls.map((c) => c[0]),
        ['startCourseMediaDriveUpload', 'put', 'completeCourseMediaDriveUpload'],
    );
    assert.deepEqual(f.calls[0][2], {
        ...context,
        file_name: file.name,
        file_type: file.type,
        file_size: large.size,
    });
    assert.deepEqual(f.calls[2][2], {
        ...context,
        expected_revision: 8,
        track_id: 55,
        library_version_id: 501,
        gdrive_id: 'drive-id',
    });
    assert.deepEqual(f.revisions, [8, 9]);
    assert.deepEqual(f.progress, [{ gdrive: 0, youtube: 0 }, { gdrive: 50 }]);
});
test('video upload normalizes metadata, chains revision/track and claims provider identity', async () => {
    const f = fixture();
    const result = await upload(
        {
            ...input,
            isVideo: true,
            youtubeTitle: '  Title  ',
            youtubeDescription: 'x'.repeat(5001),
        },
        f.options,
    );
    assert.deepEqual(
        f.calls.map((c) => c[0]),
        [
            'uploadCourseMediaFile',
            'startCourseMediaYoutubeUpload',
            'put',
            'claimCourseMediaYoutubeUpload',
        ],
    );
    assert.deepEqual(f.calls[1][2], {
        ...context,
        expected_revision: 8,
        track_id: 55,
        title: 'Title',
        description: 'x'.repeat(5000),
        privacy_status: 'unlisted',
        file_name: file.name,
        file_type: file.type,
        file_size: file.size,
    });
    assert.deepEqual(f.calls[3][2], {
        ...context,
        expected_revision: 9,
        track_id: 55,
        library_version_id: 502,
        provider_ref: 'abcdefghijk',
    });
    assert.equal(f.receipts.size, 0, 'successful verification clears the pending receipt');
    assert.deepEqual(f.revisions, [8, 9, 10]);
    assert.equal(result.media_track.sources[0].library_version_id, 502);
    assert.equal(result.media_track.sources[0].provider_ref, 'abcdefghijk');
    assert.deepEqual(f.progress.at(-1), { youtube: 50 });
});
test('a site known to have no YouTube connection keeps the video without trying YouTube', async () => {
    const f = fixture();
    await upload({ ...input, isVideo: true, publishToYoutube: false }, f.options);
    assert.deepEqual(
        f.calls.map((c) => c[0]),
        ['uploadCourseMediaFile'],
    );
});
test('a failed YouTube verification retains the exact actor-scoped claim for recovery', async () => {
    const f = fixture({ fail: 'claimCourseMediaYoutubeUpload' });
    await assert.rejects(upload({ ...input, isVideo: true }, f.options), /provider rejected/);
    assert.equal(f.receipts.size, 1);
    const receipt = JSON.parse(f.receipts.get('iarf:lms:youtube-pending:7:42:syllabus:11'));
    assert.equal(receipt.course_id, 42);
    assert.equal(receipt.entity_id, 11);
    assert.equal(receipt.library_version_id, 502);
    assert.equal(receipt.provider_ref, 'abcdefghijk');
    assert.equal(receipt.track_id, 55);
    assert.equal(Object.hasOwn(receipt, 'upload_url'), false);
});
test('a YouTube video still being prepared leaves the recording saved and its receipt kept to check again', async () => {
    const processing = Object.assign(Error('still processing'), {
        isAxiosError: true,
        response: { status: 409, data: { code: 'youtube_upload_processing' } },
    });
    const f = fixture({ reject: { claimCourseMediaYoutubeUpload: processing } });
    const result = await upload({ ...input, isVideo: true }, f.options);
    assert.equal(result.media_track.id, 55);
    assert.deepEqual(f.revisions, [8, 9]);
    const receipt = JSON.parse(f.receipts.get('iarf:lms:youtube-pending:7:42:syllabus:11'));
    assert.equal(receipt.provider_ref, 'abcdefghijk');
    assert.equal(receipt.library_version_id, 502);
});

test('a YouTube video the Library refuses fails the upload and keeps its receipt, marked refused, until it is discarded', async () => {
    const refused = Object.assign(Error('evidence mismatch'), {
        isAxiosError: true,
        response: { status: 422, data: { code: 'youtube_upload_evidence_mismatch' } },
    });
    const f = fixture({ reject: { claimCourseMediaYoutubeUpload: refused } });
    await assert.rejects(
        upload({ ...input, isVideo: true }, f.options),
        /YouTube did not accept this video/,
    );
    assert.equal(f.receipts.size, 1);
    const receipt = JSON.parse(f.receipts.get('iarf:lms:youtube-pending:7:42:syllabus:11'));
    assert.equal(receipt.refused, true);
    assert.equal(receipt.provider_ref, 'abcdefghijk');
});

test('invalid course, entity and revision stop before provider requests', async () => {
    for (const overrides of [{ courseId: 0 }, { contentRevision: 0 }, { entityId: 0 }]) {
        const f = fixture();
        await assert.rejects(
            upload(
                { ...input, entityId: overrides.entityId ?? 11 },
                { ...f.options, ...overrides },
            ),
        );
        assert.deepEqual(f.calls, []);
        assert.deepEqual(f.revisions, []);
        assert.deepEqual(f.progress, [{ gdrive: 0, youtube: 0 }]);
    }
});
test('missing Drive upload identity stops after its acknowledged staged revision', async () => {
    for (const bad of [{ upload_url: '' }, { gdrive_id: '' }]) {
        const f = fixture({ startCourseMediaDriveUpload: bad });
        await assert.rejects(
            upload({ ...input, file: { ...file, size: 101 * 1024 * 1024 } }, f.options),
            /resumable upload identity/,
        );
        assert.deepEqual(
            f.calls.map((c) => c[0]),
            ['startCourseMediaDriveUpload'],
        );
        assert.deepEqual(f.revisions, [8]);
    }
});
test('missing YouTube URL and malformed returned identity prevent claim', async () => {
    for (const controls of [
        { startCourseMediaYoutubeUpload: { upload_url: '' } },
        { providerResult: { id: 'bad' } },
    ]) {
        const f = fixture(controls);
        await assert.rejects(
            upload({ ...input, isVideo: true }, f.options),
            /YouTube did not return/,
        );
        assert.equal(
            f.calls.some((c) => c[0] === 'claimCourseMediaYoutubeUpload'),
            false,
        );
        assert.deepEqual(f.revisions, [8, 9]);
    }
});
test('provider or transport errors stop the sequence while retaining earlier acknowledgements', async () => {
    for (const fail of ['uploadCourseMediaFile', 'put', 'claimCourseMediaYoutubeUpload']) {
        const f = fixture({ fail });
        await assert.rejects(upload({ ...input, isVideo: true }, f.options), /rejected/);
        assert.deepEqual(f.revisions, fail === 'uploadCourseMediaFile' ? [] : [8, 9]);
        assert.equal(f.calls.at(-1)[0], fail);
    }
});
test('lower server revisions never reduce the next expected revision', async () => {
    const f = fixture({
        uploadCourseMediaFile: { content_revision: 3 },
        startCourseMediaYoutubeUpload: { content_revision: 4 },
        claimCourseMediaYoutubeUpload: { content_revision: 2 },
    });
    await upload(
        { ...input, isVideo: true, trackId: 66, language: 'de', timelineGroup: 'translated' },
        f.options,
    );
    assert.deepEqual(f.revisions, [7, 7, 7]);
    assert.equal(f.calls[1][2].expected_revision, 7);
    assert.equal(f.calls[3][2].expected_revision, 7);
    assert.equal(f.calls[1][2].track_id, 55);
    assert.equal(f.calls[1][2].language, 'de');
    assert.equal(f.calls[1][2].timeline_group, 'translated');
});
test('canonical source acknowledgement is preserved without synthesizing mirrors', async () => {
    const sources = [
        { provider: 'gdrive', library_version_id: 700, readiness_status: 'ready' },
        {
            provider: 'youtube',
            provider_ref: 'abcdefghijk',
            library_version_id: 701,
            is_default: 1,
        },
    ];
    const f = fixture({
        providerResult: 'abcdefghijk',
        claimCourseMediaYoutubeUpload: { media_track: { id: 55, sources } },
    });
    const result = await upload({ ...input, isVideo: true }, f.options);
    assert.deepEqual(result.media_track.sources, sources);
    assert.equal(Object.hasOwn(result, 'compatibility_file_version_id'), false);
    assert.equal(Object.hasOwn(result, 'compatibility_youtube_id'), false);
    const g = fixture({
        uploadCourseMediaFile: {
            media_track: {
                id: 55,
                sources: [
                    { library_version_id: 701 },
                    { provider: 'gdrive', library_version_id: 700, readiness_status: 'ready' },
                ],
            },
        },
    });
    const ready = await upload(input, g.options);
    assert.deepEqual(ready.media_track.sources, [
        { library_version_id: 701 },
        { provider: 'gdrive', library_version_id: 700, readiness_status: 'ready' },
    ]);
    assert.equal(Object.hasOwn(ready, 'compatibility_file_version_id'), false);
});

/** Google's side of a resumable upload: answers in turn, and says how much it holds when asked. */
const lost = () => Object.assign(Error('Network Error'), { isAxiosError: true });
const holds = (bytes) => ({
    status: 308,
    headers: bytes ? { range: `bytes=0-${bytes - 1}` } : {},
    data: '',
});
const answers = (...list) => {
    return async () => {
        const next = list.shift();
        if (next instanceof Error) throw next;
        return next;
    };
};
const MB = 1024 * 1024;
const large = {
    ...file,
    size: 200 * MB,
    lastModified: 1,
    slice: (from) => ({ rest: from }),
};
const puts = (f) => f.calls.filter(([name]) => name === 'put').map(([, , range]) => range);
const names = (f) => f.calls.map(([name]) => name);

test('a broken connection goes on by itself from the last byte that arrived', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const f = fixture({ provider: answers(lost(), holds(150 * MB), { status: 200, data: {} }) });
    const sending = upload({ ...input, file: large }, f.options);
    while (!puts(f).length) await new Promise((resolve) => setImmediate(resolve));
    await new Promise((resolve) => setImmediate(resolve));
    t.mock.timers.tick(2_000);
    await sending;
    assert.deepEqual(puts(f), [
        'whole file',
        `bytes */${200 * MB}`,
        `bytes ${150 * MB}-${200 * MB - 1}/${200 * MB}`,
    ]);
    assert.equal(names(f).filter((name) => name === 'startCourseMediaDriveUpload').length, 1);
    assert.equal(hasStartedUpload(42, large), false, 'nothing is kept once the file is stored');
});

test('after a stop, the same file goes on in the same upload', async () => {
    const stopped = Object.assign(Error('canceled'), { canceled: true, isAxiosError: true });
    const first = fixture({ provider: answers(stopped) });
    await assert.rejects(upload({ ...input, file: large }, first.options), /canceled/);
    assert.equal(hasStartedUpload(42, large), true);
    // The first attempt has created the track, so the editor now names it.
    const second = fixture({
        goesOn: true,
        provider: answers(holds(90 * MB), { status: 200, data: {} }),
    });
    await upload(
        { ...input, file: large, trackId: 55 },
        { ...second.options, contentRevision: 12 },
    );
    assert.deepEqual(names(second), ['put', 'put', 'completeCourseMediaDriveUpload']);
    assert.equal(second.calls.at(-1)[2].expected_revision, 12);
    assert.equal(second.calls.at(-1)[2].gdrive_id, 'drive-id');
});

test('when only YouTube fails, the recording is not stored a second time', async () => {
    const refused = Object.assign(Error('quota'), {
        isAxiosError: true,
        response: { status: 403 },
    });
    const first = fixture({ reject: { startCourseMediaYoutubeUpload: refused } });
    await assert.rejects(upload({ ...input, isVideo: true }, first.options), /quota/);
    const inCourse = { media_tracks: [{ id: 55, sources: [{ library_version_id: 501 }] }] };
    const second = fixture({ goesOn: true, getCourseMediaTracks: inCourse });
    await upload({ ...input, isVideo: true }, second.options);
    assert.deepEqual(names(second), [
        'getCourseMediaTracks',
        'startCourseMediaYoutubeUpload',
        'put',
        'claimCourseMediaYoutubeUpload',
    ]);
});

test('a recording that was replaced in the meantime is stored again, not reported as saved', async () => {
    const refused = Object.assign(Error('quota'), {
        isAxiosError: true,
        response: { status: 403 },
    });
    const first = fixture({ reject: { startCourseMediaYoutubeUpload: refused } });
    await assert.rejects(upload({ ...input, isVideo: true }, first.options), /quota/);
    const replaced = { media_tracks: [{ id: 55, sources: [{ library_version_id: 777 }] }] };
    const second = fixture({ goesOn: true, getCourseMediaTracks: replaced });
    await upload({ ...input, isVideo: true, publishToYoutube: false }, second.options);
    assert.deepEqual(names(second), ['getCourseMediaTracks', 'uploadCourseMediaFile']);
});

test('while a video waits for its confirmation, no second one is published', async () => {
    const down = Object.assign(Error('server error'), {
        isAxiosError: true,
        response: { status: 500 },
    });
    const first = fixture({ reject: { claimCourseMediaYoutubeUpload: down } });
    await assert.rejects(upload({ ...input, isVideo: true }, first.options), /server error/);
    assert.equal(hasStartedUpload(42, file), false, 'nobody is told to send the file again');
    first.calls.length = 0;
    await assert.rejects(
        upload({ ...input, isVideo: true }, first.options),
        /Check or discard the pending YouTube upload/,
    );
    assert.deepEqual(first.calls, []);
});

test('a video YouTube already holds is claimed, and not sent again', async () => {
    const stopped = Object.assign(Error('canceled'), { canceled: true, isAxiosError: true });
    const first = fixture({ provider: answers(stopped) });
    await assert.rejects(upload({ ...input, isVideo: true }, first.options), /canceled/);
    const second = fixture({
        goesOn: true,
        getCourseMediaTracks: {
            media_tracks: [{ id: 55, sources: [{ library_version_id: 501 }] }],
        },
        provider: answers({ status: 200, headers: {}, data: { id: 'abcdefghijk' } }),
    });
    await upload({ ...input, isVideo: true }, second.options);
    assert.deepEqual(names(second), [
        'getCourseMediaTracks',
        'put',
        'claimCourseMediaYoutubeUpload',
    ]);
});

test('an upload the provider or the site no longer knows is started anew', async () => {
    const gone = Object.assign(Error('gone'), { isAxiosError: true, response: { status: 404 } });
    const f = fixture({ provider: answers(gone) });
    await assert.rejects(upload({ ...input, file: large }, f.options), /gone/);
    assert.equal(hasStartedUpload(42, large), false);
    // Somebody else changed the course: the bytes are there, only the last step is repeated.
    const conflict = Object.assign(Error('conflict'), {
        isAxiosError: true,
        response: { status: 409, data: { code: 'course_revision_conflict' } },
    });
    const kept = fixture({
        reject: { completeCourseMediaDriveUpload: conflict },
        provider: answers({ status: 200, data: {} }),
    });
    await assert.rejects(upload({ ...input, file: large }, kept.options), /conflict/);
    assert.equal(hasStartedUpload(42, large), true);
});

test('a connection that stays away ends with an error, and the upload is kept', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const f = fixture({ provider: async () => Promise.reject(lost()) });
    let problem = null;
    const sending = upload({ ...input, file: large }, f.options).catch((error) => {
        problem = error;
    });
    for (let turn = 0; turn < 200 && !problem; turn += 1) {
        await new Promise((resolve) => setImmediate(resolve));
        t.mock.timers.tick(30_000);
    }
    await sending;
    assert.match(problem.message, /Network Error/);
    assert.equal(puts(f).length, 5, 'the first attempt and four more');
    assert.equal(hasStartedUpload(42, large), true);
});
