/**
 * The plan save of a course as the server reads it. The editor's form values and save
 * body come from the real modules, and the real PHP contract, run through
 * tests/lms_course_plan_contract_cli.php, must accept that body. A read-only field in
 * the body fails here, not in a live save.
 */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import test from 'node:test';
import { build } from 'esbuild';

const frontendRoot = path.resolve(import.meta.dirname, '..');
const repoRoot = path.resolve(frontendRoot, '..');
const harness = path.join(repoRoot, 'tests/lms_course_plan_contract_cli.php');
const fixture = path.join(repoRoot, 'tests/fixtures/lms-course-authoring/course-read.json');
const wizard = path.join(frontendRoot, 'src/features/lms/pages/CourseWizard');

const loadEditor = async (directory) => {
    const outfile = path.join(directory, 'editor.mjs');
    await build({
        stdin: {
            contents:
                "export * from './courseSyllabusFormValues';\nexport * from './courseAuthoringPayloads';",
            resolveDir: wizard,
            loader: 'ts',
        },
        outfile,
        bundle: true,
        platform: 'node',
        format: 'esm',
        alias: { '@': path.join(frontendRoot, 'src') },
        logLevel: 'silent',
    });
    return import(pathToFileURL(outfile).href);
};

const runContract = (course, body) => {
    const run = spawnSync('php', [harness], {
        cwd: repoRoot,
        input: JSON.stringify({ course, body }),
        encoding: 'utf8',
    });
    let refusal = null;
    try {
        refusal = JSON.parse(run.stderr);
    } catch {
        refusal = null;
    }
    return { status: run.status, stderr: run.stderr, refusal };
};

const runResource = (operation, params) => {
    const run = spawnSync('php', [harness], {
        cwd: repoRoot,
        input: JSON.stringify({ resource: { operation, params } }),
        encoding: 'utf8',
    });
    return { status: run.status, stderr: run.stderr };
};

const everyMaterial = (body) => [
    ...body.course_materials,
    ...body.items.flatMap((item) => [
        ...(item.attachments ?? []),
        ...(item.occurrences ?? []).flatMap((occurrence) => occurrence.attachments ?? []),
    ]),
];

const withTemporaryEditor = async (use) => {
    const directory = await mkdtemp(path.join(tmpdir(), 'iarf-course-plan-'));
    try {
        const editor = await loadEditor(directory);
        return await use(editor);
    } finally {
        await rm(directory, { recursive: true, force: true });
    }
};

const readCourse = async () => JSON.parse(await readFile(fixture, 'utf8'));

test('the plan a course with every kind of material saves is accepted by the server contract', async () => {
    const course = await readCourse();
    await withTemporaryEditor(
        async ({ syllabusFormValuesFromCourse, syllabusReplacementPayload }) => {
            const body = syllabusReplacementPayload(
                syllabusFormValuesFromCourse(course),
                course.timezone,
            );
            const materials = everyMaterial(body);
            assert.equal(materials.length, 8, 'the fixture holds eight materials');
            for (const material of materials) {
                assert.equal(
                    'context' in material,
                    false,
                    `material ${material.id} sends context, which the contract refuses as read-only`,
                );
            }
            const sent = runContract(course, {
                ...body,
                expected_revision: course.content_revision,
            });
            assert.equal(
                sent.status,
                0,
                `the contract refused the plan the editor saves: ${sent.stderr}`,
            );
        },
    );
});

test('the contract still refuses a read-only context in a material', async () => {
    const course = await readCourse();
    await withTemporaryEditor(
        async ({ syllabusFormValuesFromCourse, syllabusReplacementPayload }) => {
            const body = syllabusReplacementPayload(
                syllabusFormValuesFromCourse(course),
                course.timezone,
            );
            // Only the one material under test carries a context, so the refusal is its own.
            for (const material of everyMaterial(body)) delete material.context;
            body.course_materials[0].context = 'reading';
            const refused = runContract(course, {
                ...body,
                expected_revision: course.content_revision,
            });
            assert.equal(refused.status, 2, 'a material with a context must be refused');
            assert.equal(refused.refusal?.code, 'read_only_attachment_field');
            assert.equal(refused.refusal?.path, '/course_materials/0/context');
        },
    );
});

test('the save keeps what the author typed for each kind of material and session', async () => {
    const course = await readCourse();
    await withTemporaryEditor(
        async ({ syllabusFormValuesFromCourse, syllabusReplacementPayload }) => {
            const body = syllabusReplacementPayload(
                syllabusFormValuesFromCourse(course),
                course.timezone,
            );
            const byId = (list, id) => list.find((entry) => entry.id === id);

            // A file's delivery address is not typed text, so it is not sent back.
            const upload = byId(body.course_materials, 401);
            assert.equal(upload.title, 'Course reading');
            assert.equal(upload.description, 'Course-wide reading');
            assert.equal(upload.url, '');
            assert.equal(upload.library_sync_mode, 'owned');

            const link = byId(body.course_materials, 402);
            assert.equal(link.url, 'https://example.org/course-page');
            assert.equal(link.title, 'Course page');

            const libraryWork = byId(body.course_materials, 404);
            assert.equal(libraryWork.library_item_id, 77);
            assert.equal(libraryWork.library_sync_mode, 'linked');
            assert.deepEqual(
                libraryWork.document_options,
                course.course_materials[2].document_options,
            );
            const [start] = libraryWork.reading_starts;
            assert.deepEqual(Object.keys(start).sort(), [
                'source_fingerprint',
                'toc_entry_id',
                'toc_revision',
                'version_id',
            ]);
            assert.equal(start.version_id, 5);
            assert.equal(start.toc_entry_id, 'toc_0123456789abcdef01234567');

            const session = body.items[0];
            assert.equal(session.title, 'Session One');
            assert.equal(session.description, 'Opening session');
            assert.equal(session.duration, 90);
            assert.equal(Date.parse(session.start_time), Date.parse('2027-01-12T16:00:00Z'));
            assert.equal(session.manual_zoom_url, 'https://zoom.example.org/j/123456789');
            assert.equal(session.manual_zoom_passcode, 'reading');
            assert.equal(session.publish_to_calendar, true);
            assert.deepEqual(session.contributors, [
                { library_author_id: 141, role: 'leader', display_name: '' },
            ]);

            const occurrence = session.occurrences[0];
            assert.equal(occurrence.id, 21);
            assert.equal(occurrence.title, 'Week one');
            assert.equal(occurrence.duration, 60);
            assert.equal(Date.parse(occurrence.start_time), Date.parse('2027-01-19T16:00:00Z'));
            assert.equal(occurrence.attachments[0].title, 'Week one reading');
        },
    );
});

test('the resource bodies the composer sends are accepted by the resource route', async () => {
    const course = await readCourse();
    const [libraryStart] = course.course_materials[2].reading_starts;
    const base = {
        title: 'Resource',
        description: 'Note for learners',
        syllabusId: 10,
        expectedRevision: course.content_revision,
        idempotencyKey: 'resource:0b8f0e52-0d4e-4f4a-9a40-3f1f2c6a7b10',
        libraryItemId: 0,
        versionId: 0,
        privateCopy: false,
        url: '',
        readingStart: null,
    };
    const drafts = {
        link: { ...base, source: 'link', url: 'https://example.org/article' },
        libraryLinked: {
            ...base,
            source: 'library',
            title: 'Library work',
            libraryItemId: 77,
            versionId: 5,
            readingStart: libraryStart,
        },
        privateCopy: {
            ...base,
            source: 'library',
            title: 'Private copy',
            privateCopy: true,
            libraryItemId: 91,
            versionId: 12,
        },
    };
    await withTemporaryEditor(async ({ resourceCreatePayload }) => {
        for (const [name, draft] of Object.entries(drafts)) {
            const sent = runResource('create', resourceCreatePayload(draft));
            assert.equal(
                sent.status,
                0,
                `${name}: the resource route refused the body the composer sends: ${sent.stderr}`,
            );
        }

        const link = resourceCreatePayload(drafts.link);
        assert.equal(link.url, 'https://example.org/article');
        assert.equal('library_version_id' in link, false);

        const linked = resourceCreatePayload(drafts.libraryLinked);
        assert.equal(linked.library_item_id, 77);
        assert.equal(linked.library_sync_mode, 'linked');
        assert.deepEqual(linked.reading_starts, [
            {
                version_id: libraryStart.version_id,
                toc_entry_id: libraryStart.toc_entry_id,
                toc_revision: libraryStart.toc_revision,
                source_fingerprint: libraryStart.source_fingerprint,
            },
        ]);

        const privateCopy = resourceCreatePayload(drafts.privateCopy);
        assert.equal(privateCopy.private_library_item_id, 91);
        assert.equal(privateCopy.library_item_id, 0);
        assert.equal(privateCopy.library_sync_mode, 'owned');
    });
});
