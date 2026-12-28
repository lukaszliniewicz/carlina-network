import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { pathToFileURL } from 'node:url';
import { build } from 'esbuild';

// The course plan's write payloads, bundled from source and called with the form values they are built from.

const frontendRoot = path.resolve(import.meta.dirname, '..');
let directory;
let payloads;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-payloads-'));
    const outfile = path.join(directory, 'courseAuthoringPayloads.mjs');
    await build({
        entryPoints: [
            path.join(
                frontendRoot,
                'src/features/lms/pages/CourseWizard/courseAuthoringPayloads.ts',
            ),
        ],
        bundle: true,
        format: 'esm',
        platform: 'node',
        outfile,
        alias: { '@': path.join(frontendRoot, 'src') },
        logLevel: 'silent',
    });
    payloads = await import(pathToFileURL(outfile).href);
});

after(async () => {
    if (directory) await rm(directory, { recursive: true, force: true });
});

const time = (id, title) => ({
    id,
    title,
    description: '',
    start_time: '2027-01-10T10:00',
    duration: 60,
    recording_plan: 'inherit',
    library_sync_mode: 'owned',
    generate_zoom: false,
    publish_to_calendar: false,
    notify_changes: false,
    zoom_meeting_id: '',
    manual_zoom_url: '',
    manual_zoom_passcode: '',
    attachments: [],
    contributors: [],
});

const session = (fields) => ({
    id: 11,
    title: 'Unit one',
    description: '',
    start_time: '2027-01-10T09:00',
    duration: 60,
    recording_plan: 'inherit',
    library_sync_mode: 'owned',
    generate_zoom: false,
    publish_to_calendar: false,
    notify_changes: false,
    zoom_meeting_id: '',
    manual_zoom_url: '',
    manual_zoom_passcode: '',
    attachments: [],
    contributors: [],
    occurrences: [],
    ...fields,
});

test('a repeated session sends its times with their ids', () => {
    const written = payloads.normalizeSyllabusItemForWrite(
        session({ is_repeated: true, occurrences: [time(21, 'Time one'), time(22, 'Time two')] }),
        'UTC',
    );
    assert.deepEqual(
        written.occurrences.map((occurrence) => [occurrence.id, occurrence.title]),
        [
            [21, 'Time one'],
            [22, 'Time two'],
        ],
    );
});

test('a session that is not repeated sends no times, even if the form still holds some', () => {
    const written = payloads.normalizeSyllabusItemForWrite(
        session({ is_repeated: false, occurrences: [time(21, 'Time one')] }),
        'UTC',
    );
    assert.deepEqual(written.occurrences, []);
});

test('a meeting created on save sends no pasted link or passcode, for the session and its times', () => {
    const written = payloads.normalizeSyllabusItemForWrite(
        session({
            is_repeated: true,
            generate_zoom: true,
            manual_zoom_url: 'https://zoom.us/j/111222333',
            manual_zoom_passcode: 'pass123',
            occurrences: [
                {
                    ...time(21, 'Time one'),
                    generate_zoom: true,
                    manual_zoom_url: 'https://zoom.us/j/444555666',
                    manual_zoom_passcode: 'pass456',
                },
            ],
        }),
        'UTC',
    );
    assert.equal(written.manual_zoom_url, '');
    assert.equal(written.manual_zoom_passcode, '');
    assert.equal(written.occurrences[0].manual_zoom_url, '');
    assert.equal(written.occurrences[0].manual_zoom_passcode, '');
});

test('the form knows every public role that the server gives a contributor', async () => {
    const outfile = path.join(directory, 'courseWizardTypes.mjs');
    await build({
        entryPoints: [
            path.join(frontendRoot, 'src/features/lms/pages/CourseWizard/courseWizardTypes.ts'),
        ],
        bundle: true,
        format: 'esm',
        platform: 'node',
        outfile,
        alias: { '@': path.join(frontendRoot, 'src') },
        logLevel: 'silent',
    });
    const { PUBLIC_COURSE_CONTRIBUTOR_ROLES } = await import(pathToFileURL(outfile).href);
    const service = path.resolve(
        frontendRoot,
        '../wp-content/plugins/iarf-network/inc/lms/services/class-contributor-service.php',
    );
    const roles = JSON.parse(
        execFileSync(
            'php',
            [
                '-r',
                'define("ABSPATH", "/"); require $argv[1]; echo json_encode(IARF_LMS_Contributor_Service::public_roles());',
                service,
            ],
            { encoding: 'utf8' },
        ),
    );
    assert.deepEqual([...PUBLIC_COURSE_CONTRIBUTOR_ROLES], roles);
});
