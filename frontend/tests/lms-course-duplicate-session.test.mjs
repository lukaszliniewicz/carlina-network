/**
 * Duplicating a session in the plan. A copy never holds a material with nothing behind
 * it: an uploaded file has no address the copy could use and the server cannot copy the
 * file for the new row, so the copy leaves it out and counts it. Links and linked Library
 * items keep their references.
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

const withForm = async (use) => {
    const directory = await mkdtemp(path.join(tmpdir(), 'iarf-course-duplicate-'));
    try {
        const outfile = path.join(directory, 'form.mjs');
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
        return await use(await import(pathToFileURL(outfile).href));
    } finally {
        await rm(directory, { recursive: true, force: true });
    }
};

const everyCopiedMaterial = (item) => [
    ...item.attachments,
    ...item.occurrences.flatMap((occurrence) => occurrence.attachments),
];

test('a duplicate session keeps the materials it can point at and counts the rest', async () => {
    const course = JSON.parse(await readFile(fixture, 'utf8'));
    await withForm(async ({ syllabusFormValuesFromCourse, duplicateSyllabusItem }) => {
        const values = syllabusFormValuesFromCourse(course);
        // The course materials as the form holds them: 401 upload, 402 link, 404 linked
        // Library item with options and reading starts, 405 owned Library item.
        const [upload, link, libraryLinked, libraryOwned] = values.course_materials;
        const session = {
            ...values.items[0],
            attachments: [upload, link, libraryLinked, libraryOwned],
        };

        const { item, omitted } = duplicateSyllabusItem(session, 'copy-key');

        assert.equal(item.id, null);
        assert.equal(item.outline_key, 'copy-key');
        assert.equal(item.title, 'Session One (Copy)');
        assert.deepEqual(
            item.attachments.map((material) => material.title),
            ['Course page', 'Library work'],
            'uploads and owned Library files are not copied; links and linked items are',
        );
        for (const material of everyCopiedMaterial(item)) {
            assert.ok(
                material.url || material.library_item_id,
                `the copy holds material "${material.title}" with nothing behind it`,
            );
        }

        const copiedLink = item.attachments[0];
        assert.equal(copiedLink.url, 'https://example.org/course-page');
        assert.equal(copiedLink.id, null);

        const copiedLibrary = item.attachments[1];
        assert.equal(copiedLibrary.library_item_id, 77);
        assert.equal(copiedLibrary.library_sync_mode, 'linked');
        assert.deepEqual(copiedLibrary.document_options, libraryLinked.document_options);
        assert.deepEqual(copiedLibrary.reading_starts, libraryLinked.reading_starts);

        // The occurrence's only material is an upload, so the occurrence copy has none.
        assert.deepEqual(item.occurrences[0].attachments, []);

        // Three materials are left out: the upload and owned Library file above, and the
        // occurrence's upload.
        assert.equal(omitted, 3);
    });
});

test('the plan of a duplicated session is accepted by the server contract', async () => {
    const course = JSON.parse(await readFile(fixture, 'utf8'));
    await withForm(
        async ({
            syllabusFormValuesFromCourse,
            duplicateSyllabusItem,
            syllabusReplacementPayload,
        }) => {
            const values = syllabusFormValuesFromCourse(course);
            const { item } = duplicateSyllabusItem(values.items[1], 'copy-key');
            const body = syllabusReplacementPayload(
                { items: [item], course_materials: [] },
                course.timezone,
            );
            const sent = spawnSync('php', [harness], {
                cwd: repoRoot,
                input: JSON.stringify({
                    course,
                    body: { ...body, expected_revision: course.content_revision },
                }),
                encoding: 'utf8',
            });
            assert.equal(sent.status, 0, `the contract refused the copy: ${sent.stderr}`);
        },
    );
});
