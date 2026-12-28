import test from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

// The session page's sections (P11), the reading place a row reports, and a session's own
// header layout (Pandatask 868). Invented data throughout.

const root = path.resolve(import.meta.dirname, '..');

async function load(entry) {
    const directory = await mkdtemp(path.join(tmpdir(), 'iarf-unit-page-'));
    try {
        const outfile = path.join(directory, 'module.mjs');
        await build({
            entryPoints: [path.join(root, entry)],
            outfile,
            bundle: true,
            platform: 'node',
            format: 'esm',
            alias: { '@': path.join(root, 'src') },
            logLevel: 'silent',
        });
        return await import(pathToFileURL(outfile).href);
    } finally {
        await rm(directory, { recursive: true, force: true });
    }
}

const HOUR = 60 * 60 * 1000;
const at = (offsetHours) => new Date(Date.now() + offsetHours * HOUR).toISOString();
const isSessionPast = (row) =>
    row.occurrences?.length
        ? row.occurrences.every(isSessionPast)
        : Boolean(row.start_date) && Date.parse(row.start_date) + HOUR < Date.now();
const isSessionUpcoming = (row) =>
    row.occurrences?.length
        ? row.occurrences.every(isSessionUpcoming)
        : Boolean(row.start_date) && Date.parse(row.start_date) > Date.now();

test('a unit page lists the sections it has, in the order it shows them', async () => {
    const { unitPageModel } = await load('src/features/lms/pages/CourseView/unitPageModel.ts');
    const model = (course, session, hasPeople = false) =>
        unitPageModel({ course, session, isSessionPast, isSessionUpcoming, hasPeople });

    // One meeting ahead, with a text and a file: Meeting, Readings, Resources, About.
    const ahead = {
        id: 1,
        title: 'Session one',
        start_date: at(48),
        zoom_mode: 'auto',
        zoom_join_url: 'https://zoom.example/j/1',
        description: '<p>What it is about.</p>',
        attachments: [{ id: 5 }],
    };
    const course = {
        id: 7,
        type: 'series',
        syllabus: [ahead],
        structure: { pages: [{ id: 11, syllabus_id: 1, title: 'Reader', reading_minutes: 6 }] },
    };
    const first = model(course, ahead);
    assert.equal(first.meeting, true);
    assert.equal(first.recording, false);
    assert.equal(first.live, true);
    assert.deepEqual(
        first.texts.map((text) => text.id),
        [11],
    );
    assert.equal(first.resources, 1);
    assert.equal(first.about, true);
    assert.equal(first.times, false);

    // An empty description and nobody to show: no About.
    assert.equal(model(course, { ...ahead, description: '<p>&nbsp;</p>' }).about, false);
    assert.equal(model(course, { ...ahead, description: '' }, true).about, true);

    // Held at two times, both over: no Meeting, and the times at the end.
    const slots = [
        { id: 21, title: 'Session two — Morning', start_date: at(-50), description: '<p>A</p>' },
        { id: 22, title: 'Session two — Evening', start_date: at(-40), description: '<p>B</p>' },
    ];
    const held = { id: 2, title: 'Session two', description: '<p>Shared</p>', occurrences: slots };
    const heldModel = model({ ...course, syllabus: [held] }, held);
    assert.equal(heldModel.meeting, false);
    assert.equal(heldModel.times, true);
    assert.equal(heldModel.slots.length, 2);

    // A time slot's page always leads with its own meeting and note, and counts its session's
    // files with its own.
    const slot = {
        ...slots[0],
        attachments: [{ id: 8 }],
        parent: { ...held, attachments: [{ id: 9 }, { id: 10 }] },
    };
    const slotModel = model({ ...course, syllabus: [held] }, slot);
    assert.equal(slotModel.meeting, true);
    assert.equal(slotModel.times, false);
    assert.equal(slotModel.slot?.id, 21);
    assert.equal(slotModel.unit.id, 2);
    assert.equal(slotModel.note, '<p>A</p>');
    assert.equal(slotModel.resources, 3);
    // A note that repeats the session's description is not the slot's own.
    assert.equal(
        model({ ...course, syllabus: [held] }, { ...slot, description: '<p>Shared</p>' }).note,
        '',
    );

    // A lesson in a self-paced course: no meeting, and it does not meet live.
    const lesson = { id: 3, title: 'Lesson', zoom_mode: 'none', description: '<p>Read.</p>' };
    const lessonModel = model({ id: 8, type: 'self-paced', syllabus: [lesson] }, lesson);
    assert.equal(lessonModel.live, false);
    assert.equal(lessonModel.meeting, false);
});

test('a reading row says how far the learner got in the language it was read in', async () => {
    const store = new Map();
    globalThis.window = {
        localStorage: {
            getItem: (key) => (store.has(key) ? store.get(key) : null),
            setItem: (key, value) => store.set(key, String(value)),
            removeItem: (key) => store.delete(key),
            key: (index) => [...store.keys()][index] ?? null,
            get length() {
                return store.size;
            },
        },
    };
    try {
        const { findTextPlace, readTextProgress, writePlace } = await load(
            'src/features/lms/pages/CourseView/learnerPlace.ts',
        );
        assert.equal(readTextProgress(7, 11, ['de', 'en']), null);
        // Read in the original because the translation was missing: found under its language,
        // which Continue hands to the reader so a translation read now starts near there.
        writePlace('text:7:11:en', 10, 20);
        assert.equal(readTextProgress(7, 11, ['de', 'en']), 0.5);
        assert.deepEqual(findTextPlace(7, 11, ['de', 'en']), { language: 'en', progress: 0.5 });
        // The chosen language wins when both have a place.
        writePlace('text:7:11:de', 3, 30);
        assert.equal(readTextProgress(7, 11, ['de', 'en']), 0.1);
        // A place kept before the count was stored says only that there is one.
        store.set('iarf-learner-place:text:7:12:en', JSON.stringify({ value: 4, at: Date.now() }));
        assert.equal(readTextProgress(7, 12, ['en']), 0);
        writePlace('text:7:11:de', null);
        assert.equal(readTextProgress(7, 11, ['de']), null);
    } finally {
        delete globalThis.window;
    }
});

test('a session’s own header layout wins over the course’s, and a time slot follows it', async () => {
    const { resolveCourseHeaderLayout } = await load('src/features/lms/utils/sessionCoverImage.ts');
    const course = { header_layout: 'immersive' };
    const session = { id: 1, title: 'Poster', header_layout: 'split' };
    assert.equal(resolveCourseHeaderLayout(course, null), 'immersive');
    assert.equal(resolveCourseHeaderLayout(course, session), 'split');
    assert.equal(
        resolveCourseHeaderLayout(course, { ...session, header_layout: null }),
        'immersive',
    );
    assert.equal(
        resolveCourseHeaderLayout({ header_layout: 'split' }, { ...session, header_layout: null }),
        'split',
    );
    // A time slot reads its session's, even if a stale value of its own came along.
    assert.equal(
        resolveCourseHeaderLayout(course, { id: 2, header_layout: 'immersive', parent: session }),
        'split',
    );
    // Without a session open the course's own setting decides, even when the banner shows a
    // session's cover, so changing it is never silently overruled.
    const hero = { source: 'session', header_layout: 'split' };
    assert.equal(resolveCourseHeaderLayout({ ...course, hero_image: hero }, null), 'immersive');
});

test('a time without a name of its own is numbered where only its name is shown', async (t) => {
    const { timeLabel } = await load('src/features/lms/pages/CourseView/timeLabel.ts');
    // The words are looked up in the page's translations; without any, they stay as written.
    const sprintf = (format, ...values) => format.replace('%d', String(values[0]));
    globalThis.window = { wp: { i18n: { __: (text) => text, sprintf } } };
    t.after(() => delete globalThis.window);
    const session = {
        id: 10,
        title: 'Week 3: Listening',
        occurrences: [
            { id: 11, title: 'Week 3: Listening' },
            { id: 12, title: '' },
            { id: 13, title: 'Week 3: Listening — Asia-Pacific' },
            { id: 14, title: 'Morning' },
        ],
    };
    const [same, empty, region, morning] = session.occurrences;
    assert.equal(timeLabel(session, same), 'Time 1');
    assert.equal(timeLabel(session, empty), 'Time 2');
    assert.equal(timeLabel(session, region), 'Asia-Pacific');
    assert.equal(timeLabel(session, morning), 'Morning');
    // A row that is not one of the session's times keeps the session's title.
    assert.equal(timeLabel(session, { id: 99, title: '' }), 'Week 3: Listening');
});
