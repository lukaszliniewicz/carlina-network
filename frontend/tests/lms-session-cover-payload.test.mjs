import test from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

test('session covers round-trip while occurrences omit inherited image identities and crops', async () => {
    const directory = await mkdtemp(path.join(tmpdir(), 'iarf-cover-payload-'));
    try {
        const root = path.resolve(import.meta.dirname, '..');
        const outfile = path.join(directory, 'payload.mjs');
        await build({
            entryPoints: [
                path.join(root, 'src/features/lms/pages/CourseWizard/courseAuthoringPayloads.ts'),
            ],
            outfile,
            bundle: true,
            platform: 'node',
            format: 'esm',
            alias: { '@': path.join(root, 'src') },
            logLevel: 'silent',
        });
        const { normalizeSyllabusItemForWrite } = await import(pathToFileURL(outfile).href);
        const output = normalizeSyllabusItemForWrite(
            {
                id: 8,
                title: 'Session',
                is_repeated: true,
                image_attachment_id: 42,
                image_url: '/private-delivery',
                image_position: { x: 20, y: 80 },
                image_fit: 'cover',
                header_layout: 'split',
                occurrences: [
                    {
                        id: 9,
                        title: 'Occurrence',
                        image_attachment_id: 43,
                        image_url: '/another-delivery',
                        image_position: { x: 75, y: 25 },
                        image_fit: 'contain',
                        header_layout: 'immersive',
                    },
                ],
            },
            'UTC',
        );
        assert.equal(output.image_attachment_id, 42);
        assert.deepEqual(output.image_position, { x: 20, y: 80 });
        assert.equal(output.image_fit, 'cover');
        assert.equal('image_attachment_id' in output.occurrences[0], false);
        assert.equal('image_position' in output.occurrences[0], false);
        assert.equal('image_fit' in output.occurrences[0], false);
        // A session's own header layout (868) goes as the server reads it; a time slot follows
        // its session and never sends one.
        assert.equal(output.header_layout, 'split');
        assert.equal('header_layout' in output.occurrences[0], false);
        assert.equal('image_url' in output, false);
        assert.equal('image_url' in output.occurrences[0], false);
        const omitted = normalizeSyllabusItemForWrite({ title: 'Legacy session' }, 'UTC');
        assert.equal('image_attachment_id' in omitted, false);
        assert.equal('image_position' in omitted, false);
        assert.equal('image_fit' in omitted, false);
        assert.equal('header_layout' in omitted, false);
        const cleared = normalizeSyllabusItemForWrite(
            { title: 'Session', image_attachment_id: 0, image_fit: null, header_layout: null },
            'UTC',
        );
        assert.equal(cleared.image_attachment_id, 0);
        assert.equal(cleared.image_fit, null);
        assert.equal(cleared.header_layout, null);
        assert.equal(
            normalizeSyllabusItemForWrite({ title: 'Session', header_layout: 'banner' }, 'UTC')
                .header_layout,
            null,
        );
    } finally {
        await rm(directory, { recursive: true, force: true });
    }
});

test('a stored "0" does not list a session on the calendar', async () => {
    const directory = await mkdtemp(path.join(tmpdir(), 'iarf-calendar-flag-'));
    try {
        const root = path.resolve(import.meta.dirname, '..');
        const outfile = path.join(directory, 'payload.mjs');
        await build({
            entryPoints: [
                path.join(root, 'src/features/lms/pages/CourseWizard/courseAuthoringPayloads.ts'),
            ],
            outfile,
            bundle: true,
            platform: 'node',
            format: 'esm',
            alias: { '@': path.join(root, 'src') },
            logLevel: 'silent',
        });
        const { storedCalendarListing } = await import(pathToFileURL(outfile).href);
        // The course response sends both fields as strings, as GET /courses/{id} does.
        assert.equal(
            storedCalendarListing({ calendar_event_id: '0', publish_to_calendar: '0' }),
            false,
        );
        assert.equal(
            storedCalendarListing({ calendar_event_id: '0', publish_to_calendar: '1' }),
            true,
        );
        assert.equal(
            storedCalendarListing({ calendar_event_id: '1220', publish_to_calendar: '0' }),
            true,
        );
        assert.equal(storedCalendarListing({ publish_to_calendar: true }), true);
        assert.equal(storedCalendarListing({ publish_to_calendar: false }), false);
        assert.equal(storedCalendarListing({}), false);
        assert.equal(storedCalendarListing(undefined), false);
    } finally {
        await rm(directory, { recursive: true, force: true });
    }
});
