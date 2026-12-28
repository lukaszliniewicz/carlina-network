import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const dom = new JSDOM('<!doctype html><html><body></body></html>', {
    url: 'https://network.invalid/network/courses/',
});
let mod;
let rq;

before(async () => {
    Object.defineProperty(globalThis, 'window', {
        configurable: true,
        writable: true,
        value: dom.window,
    });
    Object.defineProperty(globalThis, 'document', {
        configurable: true,
        writable: true,
        value: dom.window.document,
    });
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    const built = await build({
        absWorkingDir: frontend,
        entryPoints: [
            path.join(
                frontend,
                'src/features/lms/pages/CourseWizard/components/translationWorkspace/savedTargetCache.ts',
            ),
        ],
        bundle: true,
        write: false,
        format: 'cjs',
        platform: 'node',
        external: ['react', 'react-dom', '@tanstack/react-query'],
        logLevel: 'silent',
        alias: { '@': path.join(frontend, 'src') },
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', built.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    mod = module.exports;
    rq = require('@tanstack/react-query');
});

after(() => {
    dom.window.close();
    delete globalThis.window;
    delete globalThis.document;
});

const UNITS_KEY = ['lms-course-translation-workspace', 5, 'de'];
const LOCALIZATIONS_KEY = ['lms-course-localizations', 5, 'de'];

/** A client that records every invalidation, so a test can see what a save would have re-read. */
function recordingClient() {
    const client = new rq.QueryClient({ defaultOptions: { queries: { retry: false } } });
    const invalidated = [];
    const invalidate = client.invalidateQueries.bind(client);
    client.invalidateQueries = (filters, ...rest) => {
        invalidated.push(filters);
        return invalidate(filters, ...rest);
    };
    return { client, invalidated };
}

const unit = (id, extra = {}) => ({
    entity_type: 'syllabus',
    entity_id: id,
    source: { language: 'en', title: `Source ${id}`, description: '' },
    source_hash: 'h1',
    target: {
        exists: true,
        language: 'de',
        title: 'Alt',
        description: '',
        status: 'ready',
        is_stale: false,
        revision: 2,
        review_notes: '',
    },
    ...extra,
});

const saved = (extra = {}) => ({
    held: { title: 'Leser', description: 'Neu', reviewNotes: 'Notiz' },
    revision: 4,
    status: 'draft',
    localRevision: 9,
    ...extra,
});

test("a saved translation lands in the translator's units, and nothing is read again", () => {
    const { client, invalidated } = recordingClient();
    const other = unit(12);
    client.setQueryData(UNITS_KEY, { content_revision: 3, units: [unit(11), other] });

    mod.cacheSavedTarget(client, 5, 'de', { type: 'syllabus', id: 11 }, saved());

    const data = client.getQueryData(UNITS_KEY);
    assert.equal(data.content_revision, 4, 'the course revision moves to the saved one');
    assert.equal(data.units[0].target.title, 'Leser');
    assert.equal(data.units[0].target.description, 'Neu');
    assert.equal(data.units[0].target.review_notes, 'Notiz');
    assert.equal(data.units[0].target.status, 'draft');
    assert.equal(data.units[0].target.revision, 9);
    assert.equal(data.units[1], other, 'the other units keep their identity');
    assert.deepEqual(invalidated, [], 'a saved field triggers no read of the units or the course');
    client.clear();
});

test('a missing unit status becomes draft once it is saved, when the response gives none', () => {
    const { client } = recordingClient();
    client.setQueryData(UNITS_KEY, {
        content_revision: 3,
        units: [unit(11, { target: { ...unit(11).target, exists: false, status: 'missing' } })],
    });
    mod.cacheSavedTarget(client, 5, 'de', { type: 'syllabus', id: 11 }, saved({ status: null }));
    assert.equal(client.getQueryData(UNITS_KEY).units[0].target.status, 'draft');
    client.clear();
});

test("a manager's list takes the saved row, and a first save there is read again", () => {
    const { client, invalidated } = recordingClient();
    client.setQueryData(LOCALIZATIONS_KEY, {
        content_revision: 3,
        localizations: [
            {
                entity_type: 'syllabus',
                entity_id: 11,
                title: 'Alt',
                is_stale: true,
                status: 'ready',
                revision: 2,
            },
        ],
    });
    mod.cacheSavedTarget(client, 5, 'de', { type: 'syllabus', id: 11 }, saved());
    const row = client.getQueryData(LOCALIZATIONS_KEY).localizations[0];
    assert.equal(row.title, 'Leser');
    assert.equal(row.is_stale, false);
    assert.equal(row.status, 'draft');
    assert.deepEqual(invalidated, [], 'an existing row is patched, not read again');

    mod.cacheSavedTarget(client, 5, 'de', { type: 'syllabus', id: 12 }, saved());
    assert.equal(invalidated.length, 1, 'a row the list does not hold yet is read again once');
    client.clear();
});

test('leaving the workspace reads the course and its languages once', async () => {
    const { client, invalidated } = recordingClient();
    const host = dom.window.document.createElement('div');
    dom.window.document.body.append(host);
    const root = createRoot(host);
    function Probe() {
        mod.useCourseRefreshOnLeave(5, 'course-five');
        return null;
    }
    await act(async () =>
        root.render(
            React.createElement(rq.QueryClientProvider, { client }, React.createElement(Probe)),
        ),
    );
    assert.deepEqual(invalidated, [], 'nothing is read while the workspace is open');
    await act(async () => root.unmount());
    host.remove();
    assert.equal(invalidated.length, 2, 'the course detail and the languages are read on leaving');
    client.clear();
});
