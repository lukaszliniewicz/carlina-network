import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdir, mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { compile } from 'sass';
import { connectedServices, isSettingsRead } from './helpers/connected-services.mjs';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin, controlCss;
const entryId = `toc_${'a'.repeat(24)}`;
const tocRevision = 'b'.repeat(64);
const fingerprint = 'c'.repeat(64);
const operationId = 'd'.repeat(64);
const resource = {
    id: 90,
    title: 'Public book',
    description: '',
    syllabus_id: 0,
    library_item_id: 11,
    library_sync_mode: 'linked',
    document_options: [],
    reading_starts: [],
};

// The REST projection deliberately differs from a full Library descriptor.
// See IARF_LMS_Course_Resource_Library_Controller::project_library_resource().
const candidate = {
    library_item_id: 11,
    title: 'Public book',
    description: '',
    language_code: 'en',
    content_access: 'public',
    versions: [
        {
            id: 701,
            file_type: 'application/pdf',
            version_role: 'original',
            language_code: 'en',
            readiness_status: 'ready',
        },
    ],
};
const navigation = {
    version_id: 701,
    availability: 'ready',
    source_kind: 'pdf_outline',
    toc_revision: tocRevision,
    source_fingerprint: fingerprint,
    entries: [
        {
            id: entryId,
            label: 'First chapter',
            children: [],
            target: { type: 'pdf', page: 3, page_label: '1' },
        },
    ],
    reader_path: '/library/reader/701',
};

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-resource-authoring-'));
    controlCss =
        (await readFile(
            path.join(root, '../wp-content/plugins/iarf-network/inc/appearance-v1/tokens.css'),
            'utf8',
        )) +
        compile(path.join(root, 'src/shared/appearance/content.scss')).css +
        compile(path.join(root, 'src/shared/components/ui/controls.scss')).css;
    await build({
        stdin: {
            contents: `
import React from 'react';import {createRoot} from 'react-dom/client';
import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
import ResourceComposer from './src/features/lms/pages/CourseWizard/components/ResourceComposer';
function App(){const[revision,setRevision]=React.useState(7);const[saved,setSaved]=React.useState([]);const[removed,setRemoved]=React.useState([]);const[busy,setBusy]=React.useState(false);const[submits,setSubmits]=React.useState(0);
return <form onSubmit={event=>{event.preventDefault();setSubmits(n=>n+1)}}><ResourceComposer courseId={5} syllabusId={0} revision={revision} accessMode={new URLSearchParams(location.search).get('access') || 'enrolled'} sourceLanguage='en'
onSaved={resource=>setSaved(current=>[...current,resource.id])} onRemoved={id=>setRemoved(current=>[...current,id])} onRevision={setRevision} onBusyChange={setBusy}/>
<output aria-label='Course busy'>{String(busy)}</output><output aria-label='Form submits'>{submits}</output><output aria-label='Draft revision'>{revision}</output><output aria-label='Saved resources'>{saved.join(',')}</output><output aria-label='Detached resources'>{removed.join(',')}</output></form>}
createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient()}><App/></QueryClientProvider>);`,
            resolveDir: root,
            sourcefile: 'resource-authoring-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    server = createServer(async (req, res) => {
        if (req.url === '/main.js' || req.url === '/main.css') {
            res.setHeader(
                'Content-Type',
                req.url.endsWith('.css') ? 'text/css' : 'text/javascript',
            );
            res.end(
                (req.url.endsWith('.css') ? controlCss : '') +
                    (await readFile(path.join(directory, req.url.slice(1)), 'utf8')),
            );
            return;
        }
        res.setHeader('Content-Type', 'text/html');
        res.end(
            `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width, initial-scale=1"><title>Resource authoring fixture</title><link rel="stylesheet" href="/main.css"><style>body{font-family:Arial,sans-serif;margin:0}#root{max-width:720px;padding:16px;margin:auto;box-sizing:border-box}*{box-sizing:border-box}output{display:none}</style></head><body class="iarf-network" data-iarf-appearance="v1" data-iarf-mode="light"><div id="root"></div><script>${wpI18nStubScript}</script><script>window.IARF_Settings={root:location.origin+'/wp-json/',nonce:'fixture',user_id:11};</script><script type="module" src="/main.js"></script></body></html>`,
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});

async function fixture(run, options = {}) {
    const page = await browser.newPage();
    page.setDefaultTimeout(15000);
    const state = {
        errors: [],
        writes: [],
        completions: [],
        requests: [],
        transfers: [],
        inspected: false,
        prepared: false,
    };
    page.on('pageerror', (error) => state.errors.push(error.message));
    const base = '/wp-json/iarf-lms/v1/courses/5';
    const operation = (phase) => ({
        operation_id: operationId,
        phase,
        resource_id: 90,
        library_version_id: 701,
        content_revision: phase === 'canceled' ? 9 : 8,
        readiness: 'processing',
        next_action: 'upload',
        can_retry: phase === 'uploading',
        can_cancel: phase === 'uploading' && !options.cannotCancel,
        idempotency_replay: false,
        file_name: 'reading.pdf',
        file_type: 'application/pdf',
        file_size: 13,
        language: 'en',
        resource: { ...resource, library_sync_mode: 'owned' },
        ...(phase === 'uploading' ? { upload_url: `${origin}/provider-session` } : {}),
    });
    await page.route('**/provider-session', async (route) => {
        state.transfers.push(route.request().postDataBuffer());
        if (options.failTransfer) return route.abort('failed');
        return route.fulfill({ status: 200, body: '' });
    });
    await page.route('**/wp-json/**', async (route) => {
        const req = route.request(),
            url = new URL(req.url()),
            method = req.method();
        const body = req.postData() ? req.postDataJSON() : null;
        state.requests.push({ path: url.pathname, query: url.search, method, body });
        const send = (value, status = 200) =>
            route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(value) });
        if (isSettingsRead(url.pathname)) return send(connectedServices);
        if (url.pathname === `${base}/resources/library`) {
            if (options.holdSearch)
                await new Promise((resolve) => {
                    state.releaseSearch = resolve;
                });
            return send(
                options.invalidSearch
                    ? { items: [] }
                    : {
                          course_id: 5,
                          search: url.searchParams.get('search'),
                          per_page: 12,
                          resources: options.emptySearch
                              ? []
                              : [
                                    {
                                        ...candidate,
                                        content_access:
                                            url.searchParams.get('scope') === 'private' &&
                                            !options.wrongScope
                                                ? 'private'
                                                : options.memberOnly
                                                  ? 'members_only'
                                                  : 'public',
                                        versions: options.epub
                                            ? [
                                                  {
                                                      ...candidate.versions[0],
                                                      file_type: 'application/epub+zip',
                                                  },
                                              ]
                                            : candidate.versions,
                                    },
                                ],
                      },
            );
        }
        if (url.pathname === `${base}/resources/navigation/701`) {
            if (method === 'POST') state.prepared = true;
            return send({
                course_id: 5,
                navigation: options.epub
                    ? {
                          ...navigation,
                          availability: state.prepared ? 'ready' : 'needs_preparation',
                          entries: state.prepared
                              ? [{ ...navigation.entries[0], target: { type: 'epub' } }]
                              : [],
                      }
                    : navigation,
            });
        }
        if (url.pathname === `${base}/resources/navigation/701/resolve`)
            return send({
                course_id: 5,
                selection: {
                    version_id: 701,
                    toc_entry_id: entryId,
                    toc_revision: tocRevision,
                    source_fingerprint: fingerprint,
                    label: 'First chapter',
                    target: options.epub ? { type: 'epub' } : { type: 'pdf', page: 3 },
                    reader_path: options.epub
                        ? '/library/reader/701?reader_href=Text%2Fchapter.xhtml%23section'
                        : '/library/reader/701?reader_page=3',
                },
            });
        if (url.pathname === `${base}/resources` && method === 'POST') {
            state.writes.push(body);
            return send(
                {
                    course_id: 5,
                    resource: { ...resource, reading_starts: body.reading_starts || [] },
                    resource_id: 90,
                    content_revision: 8,
                    effective_access_mode: 'enrolled',
                    syllabus_id: 0,
                },
                201,
            );
        }
        if (url.pathname === `${base}/resources/uploads` && method === 'POST') {
            state.writes.push(body);
            if (options.lostFirstPrepare && state.writes.length === 1)
                // The start never answers, or answers with a server failure; the server may still hold it.
                return options.lostFirstPrepare === 'abort'
                    ? route.abort('failed')
                    : send({ code: 'rest_unavailable', message: 'Unavailable.' }, 503);
            if (options.refuseFirstPrepare && state.writes.length === 1)
                return send(
                    {
                        code: 'resource_upload_invalid',
                        message: 'The description is too long.',
                        data: { status: 400 },
                    },
                    400,
                );
            return send(operation('uploading'), 201);
        }
        if (url.pathname === `${base}/resources/uploads/${operationId}` && method === 'GET') {
            state.inspected = true;
            return send(operation('uploading'));
        }
        if (url.pathname === `${base}/resources/uploads/${operationId}/complete`) {
            state.completions.push(body);
            if (options.conflictFirstComplete && state.completions.length === 1)
                return send(
                    {
                        code: 'course_revision_conflict',
                        message: 'The course changed.',
                        data: { status: 409, current_revision: 12 },
                    },
                    409,
                );
            return send({
                operation_id: operationId,
                phase: 'completed',
                resource_id: 90,
                library_version_id: 701,
                content_revision: 9,
                readiness: 'ready',
                track_ready: true,
                receipt: {
                    operation_id: operationId,
                    resource_id: 90,
                    library_version_id: 701,
                    content_revision: 9,
                    readiness: 'ready',
                    track_ready: true,
                },
                idempotency_replay: false,
            });
        }
        if (url.pathname === `${base}/resources/uploads/${operationId}/cancel`)
            return send({
                ...operation('canceled'),
                resource: null,
                receipt: { resource: null, resource_id: 90, content_revision: 9 },
            });
        state.errors.push(`Unexpected API request ${method} ${url.pathname}`);
        return send({ message: 'Unexpected fixture request' }, 500);
    });
    try {
        await page.goto(options.publicCourse ? `${origin}?access=public` : origin);
        await page.getByRole('button', { name: '+ Add resource', exact: true }).click();
        await run(page, state);
        assert.deepEqual(state.errors, []);
    } catch (error) {
        console.error(
            JSON.stringify({
                requests: state.requests,
                errors: state.errors,
                visible: (await page.locator('body').innerText()).slice(0, 2500),
            }),
        );
        throw error;
    } finally {
        state.releaseSearch?.();
        await page.close();
    }
}

async function chooseChapter(page) {
    const start = page.getByRole('combobox', { name: 'Start at', exact: true });
    await start.fill('First chapter');
    await start.press('ArrowDown');
    await start.press('Enter');
}

test('Library search, format and exact chapter pins use the manager REST envelopes', async () => {
    await fixture(async (page, state) => {
        await page.getByRole('button', { name: 'Library work', exact: true }).click();
        await page.getByRole('searchbox', { name: 'Find a Library work' }).fill('Public book');
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await page.getByRole('button', { name: /Public book/ }).click();
        assert.equal(await page.getByRole('combobox', { name: /^Format/ }).inputValue(), '701');
        await Promise.all([
            page.waitForResponse((response) =>
                new URL(response.url()).pathname.endsWith('/navigation/701/resolve'),
            ),
            chooseChapter(page),
        ]);
        assert.equal(
            await page.getByRole('link', { name: /Preview reading position/ }).getAttribute('href'),
            '/library/reader/701?reader_page=3',
        );
        assert.equal(state.writes.length, 0, 'Search and chapter review must not mutate the draft');
        await page.getByRole('button', { name: 'Add to draft', exact: true }).click();
        await page
            .getByRole('status')
            .filter({ hasText: 'Resource saved to the draft.' })
            .waitFor();
        assert.equal(state.writes.length, 1);
        assert.equal(state.writes[0].library_item_id, 11);
        assert.equal(state.writes[0].library_version_id, 701);
        assert.equal(state.writes[0].expected_revision, 7);
        assert.equal(state.writes[0].library_sync_mode, 'linked');
        assert.deepEqual(state.writes[0].reading_starts, [
            {
                version_id: 701,
                toc_entry_id: entryId,
                toc_revision: tocRevision,
                source_fingerprint: fingerprint,
            },
        ]);
        assert.equal(await page.getByLabel('Draft revision').textContent(), '8');
    });
});

test('Member-only Library works explain their access and save a link without an access override', async () => {
    await fixture(
        async (page, state) => {
            await page.getByRole('button', { name: 'Library work', exact: true }).click();
            await page.getByRole('searchbox', { name: 'Find a Library work' }).fill('Public book');
            await page.getByRole('button', { name: 'Search', exact: true }).click();
            await page.getByRole('button', { name: /Library members only/ }).waitFor();
            await page.getByRole('button', { name: /Public book/ }).click();
            await page
                .getByRole('status')
                .filter({ hasText: 'including from a public course' })
                .waitFor();
            await page.getByRole('button', { name: 'Add to draft', exact: true }).click();
            await page
                .getByRole('status')
                .filter({ hasText: 'Resource saved to the draft.' })
                .waitFor();
            assert.equal(state.writes.length, 1);
            assert.equal(state.writes[0].library_item_id, 11);
            assert.equal(state.writes[0].library_version_id, 701);
            assert.equal(state.writes[0].library_sync_mode, 'linked');
            assert.equal('content_access' in state.writes[0], false);
        },
        { memberOnly: true },
    );
});

for (const publicCourse of [false, true]) {
    test(`Private Library reuse requires an explicit course copy (${publicCourse ? 'public' : 'enrolled'} course)`, async () => {
        await fixture(
            async (page, state) => {
                await page.setViewportSize({ width: 390, height: 844 });
                await page.getByRole('button', { name: 'Library work', exact: true }).click();
                await page.getByRole('button', { name: 'My private works', exact: true }).click();
                await page.getByRole('button', { name: /Your private work/ }).waitFor();
                assert.ok(
                    state.requests.some(
                        (request) => new URLSearchParams(request.query).get('scope') === 'private',
                    ),
                    'Private works can be browsed without a search term',
                );
                await page.getByRole('button', { name: /Public book/ }).click();
                const notice = page
                    .getByRole('status')
                    .filter({ hasText: 'Audience after publication' });
                assert.match(
                    await notice.textContent(),
                    /Your original Library work stays private/,
                );
                assert.match(
                    await notice.textContent(),
                    publicCourse
                        ? /Anyone will be able to read/
                        : /Enrolled participants and course staff/,
                );
                assert.equal(
                    await page.getByRole('button', { name: 'Add to draft', exact: true }).count(),
                    0,
                );
                await Promise.all([
                    page.waitForResponse((response) =>
                        new URL(response.url()).pathname.endsWith('/navigation/701/resolve'),
                    ),
                    chooseChapter(page),
                ]);
                assert.equal(
                    state.writes.length,
                    0,
                    'Selecting and reviewing a private file must not share it',
                );
                assert.equal(await page.getByLabel('Course busy').textContent(), 'false');
                assert.equal(
                    await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
                    true,
                    'The private-copy form fits a phone viewport',
                );
                if (process.env.IARF_RESOURCE_UI_OUTPUT_DIR) {
                    await mkdir(process.env.IARF_RESOURCE_UI_OUTPUT_DIR, { recursive: true });
                    const audience = publicCourse ? 'public' : 'enrolled';
                    await page.screenshot({
                        path: path.join(
                            process.env.IARF_RESOURCE_UI_OUTPUT_DIR,
                            `${audience}-phone.png`,
                        ),
                        fullPage: true,
                    });
                    await page.setViewportSize({ width: 1440, height: 1000 });
                    await page.screenshot({
                        path: path.join(
                            process.env.IARF_RESOURCE_UI_OUTPUT_DIR,
                            `${audience}-desktop.png`,
                        ),
                        fullPage: true,
                    });
                }
                await page
                    .getByRole('button', { name: 'Add course copy to draft', exact: true })
                    .click();
                await page
                    .getByRole('status')
                    .filter({ hasText: 'Course copy saved to the draft.' })
                    .waitFor();
                assert.equal(state.writes.length, 1);
                assert.equal(state.writes[0].private_library_item_id, 11);
                assert.equal(state.writes[0].library_version_id, 701);
                assert.equal(state.writes[0].library_item_id, 0);
                assert.equal(state.writes[0].library_sync_mode, 'owned');
                assert.equal(state.writes[0].reading_starts[0].toc_entry_id, entryId);
                assert.equal('content_access' in state.writes[0], false);
                assert.equal(state.transfers.length, 0, 'Reusing a file must not upload it again');
            },
            { publicCourse },
        );
    });
}

test('A mismatched private-search audience is rejected before it can be selected', async () => {
    await fixture(
        async (page, state) => {
            await page.getByRole('button', { name: 'Library work', exact: true }).click();
            await page.getByRole('button', { name: 'My private works', exact: true }).click();
            await page.getByRole('alert').waitFor();
            assert.equal(await page.getByRole('button', { name: /Public book/ }).count(), 0);
            assert.equal(state.writes.length, 0);
        },
        { wrongScope: true },
    );
});

test('An empty Library search explains the result without crashing the editor', async () => {
    await fixture(
        async (page, state) => {
            await page.getByRole('button', { name: 'Library work', exact: true }).click();
            await page.getByRole('searchbox', { name: 'Find a Library work' }).fill('Missing book');
            await page.getByRole('button', { name: 'Search', exact: true }).click();
            await page
                .getByRole('status')
                .filter({ hasText: 'No matching Library works are available to link.' })
                .waitFor();
            assert.equal(state.writes.length, 0);
        },
        { emptySearch: true },
    );
});

test('An invalid search response stays an inline error without crashing the editor', async () => {
    await fixture(
        async (page) => {
            await page.getByRole('button', { name: 'Library work', exact: true }).click();
            await page.getByRole('searchbox', { name: 'Find a Library work' }).fill('Public book');
            await page.getByRole('button', { name: 'Search', exact: true }).click();
            await page.getByRole('alert').waitFor();
            assert.equal(
                await page.getByRole('button', { name: 'Search', exact: true }).isEnabled(),
                true,
            );
        },
        { invalidSearch: true },
    );
});

test('EPUB chapter preparation and preview work without exposing raw archive targets', async () => {
    await fixture(
        async (page, state) => {
            await page.getByRole('button', { name: 'Library work', exact: true }).click();
            await page.getByRole('searchbox', { name: 'Find a Library work' }).fill('Public book');
            await page.getByRole('button', { name: 'Search', exact: true }).click();
            await page.getByRole('button', { name: /Public book/ }).click();
            await page.getByRole('button', { name: 'Load document contents', exact: true }).click();
            await Promise.all([
                page.waitForResponse((response) =>
                    new URL(response.url()).pathname.endsWith('/navigation/701/resolve'),
                ),
                chooseChapter(page),
            ]);
            assert.equal(state.prepared, true);
            assert.equal(
                await page
                    .getByRole('link', { name: /Preview reading position/ })
                    .getAttribute('href'),
                '/library/reader/701?reader_href=Text%2Fchapter.xhtml%23section',
            );
            assert.equal(state.writes.length, 0);
        },
        { epub: true },
    );
});

test('Upload preparation, byte transfer and completion retain their actual operation projection', async () => {
    await fixture(async (page, state) => {
        assert.equal(
            await page
                .getByRole('button', { name: 'Resume interrupted upload', exact: true })
                .count(),
            0,
        );
        await page.getByLabel('PDF or EPUB, up to 100 MB').setInputFiles({
            name: 'reading.pdf',
            mimeType: 'application/pdf',
            buffer: Buffer.from('%PDF-1.7\nTEST'),
        });
        await page.getByRole('button', { name: 'Add to draft', exact: true }).click();
        await page.getByRole('status').filter({ hasText: 'File ready in the draft.' }).waitFor();
        assert.equal(state.transfers.length, 1);
        assert.deepEqual(state.transfers[0], Buffer.from('%PDF-1.7\nTEST'));
        assert.equal(state.writes.length, 1);
        assert.equal(await page.getByLabel('Draft revision').textContent(), '9');
        assert.equal(await page.getByLabel('Saved resources').textContent(), '90,90');
    });
});

/** A broken transfer is tried again after 2, 5, 15 and 30 seconds; the clock goes past them. */
async function skipRetries(page) {
    const error = page.locator('.lms-resource-error');
    for (let tries = 0; tries < 60 && !(await error.isVisible()); tries += 1) {
        await page.clock.fastForward(30_000);
        await page.waitForTimeout(100);
    }
    await error.waitFor();
}

test('A failed transfer can be inspected and detached using the same operation identity', async () => {
    await fixture(
        async (page, state) => {
            await page.getByLabel('PDF or EPUB, up to 100 MB').setInputFiles({
                name: 'reading.pdf',
                mimeType: 'application/pdf',
                buffer: Buffer.from('%PDF-1.7\nTEST'),
            });
            await page.clock.install();
            await page.getByRole('button', { name: 'Add to draft', exact: true }).click();
            await skipRetries(page);
            assert.ok(state.transfers.length > 1, 'A broken transfer is tried again first');
            await page.reload();
            await page.getByRole('button', { name: '+ Add resource', exact: true }).click();
            await page
                .getByRole('button', { name: 'Resume interrupted upload', exact: true })
                .click();
            await page.getByRole('status').filter({ hasText: 'Upload checked.' }).waitFor();
            assert.equal(state.inspected, true);
            await page.getByRole('button', { name: 'Cancel upload', exact: true }).click();
            await page.getByRole('status').filter({ hasText: 'Draft resource removed.' }).waitFor();
            assert.equal(state.writes.length, 1, 'Recovery must not allocate another upload');
            assert.equal(await page.getByLabel('Detached resources').textContent(), '90');
        },
        { failTransfer: true },
    );
});

test('A refused upload start is sent again with the corrected details under a new key', async () => {
    await fixture(
        async (page, state) => {
            await page.getByLabel('PDF or EPUB, up to 100 MB').setInputFiles({
                name: 'reading.pdf',
                mimeType: 'application/pdf',
                buffer: Buffer.from('%PDF-1.7\nTEST'),
            });
            await page.getByRole('button', { name: 'Add to draft', exact: true }).click();
            await page.locator('.lms-resource-error').waitFor();
            await page.getByText('Custom title and instructions').click();
            await page.getByLabel('Custom title', { exact: true }).fill('Corrected reading');
            await page.getByRole('button', { name: 'Add to draft', exact: true }).click();
            await page
                .getByRole('status')
                .filter({ hasText: 'File ready in the draft.' })
                .waitFor();
            assert.equal(state.writes.length, 2);
            assert.equal(state.writes[1].title, 'Corrected reading');
            assert.notEqual(state.writes[1].idempotency_key, state.writes[0].idempotency_key);
        },
        { refuseFirstPrepare: true },
    );
});

test('a start whose answer was lost is sent again under the same key', async () => {
    for (const lostFirstPrepare of ['abort', 'unavailable']) {
        await fixture(
            async (page, state) => {
                await page.getByLabel('PDF or EPUB, up to 100 MB').setInputFiles({
                    name: 'reading.pdf',
                    mimeType: 'application/pdf',
                    buffer: Buffer.from('%PDF-1.7\nTEST'),
                });
                await page.getByRole('button', { name: 'Add to draft', exact: true }).click();
                await page.locator('.lms-resource-error').waitFor();
                await page.getByRole('button', { name: 'Add to draft', exact: true }).click();
                await page
                    .getByRole('status')
                    .filter({ hasText: 'File ready in the draft.' })
                    .waitFor();
                assert.equal(state.writes.length, 2, lostFirstPrepare);
                assert.equal(
                    state.writes[1].idempotency_key,
                    state.writes[0].idempotency_key,
                    lostFirstPrepare,
                );
            },
            { lostFirstPrepare },
        );
    }
});

test('a refused start is sent again under a new key, even with the same details', async () => {
    await fixture(
        async (page, state) => {
            await page.getByLabel('PDF or EPUB, up to 100 MB').setInputFiles({
                name: 'reading.pdf',
                mimeType: 'application/pdf',
                buffer: Buffer.from('%PDF-1.7\nTEST'),
            });
            await page.getByRole('button', { name: 'Add to draft', exact: true }).click();
            await page.locator('.lms-resource-error').waitFor();
            await page.getByRole('button', { name: 'Add to draft', exact: true }).click();
            await page
                .getByRole('status')
                .filter({ hasText: 'File ready in the draft.' })
                .waitFor();
            assert.equal(state.writes.length, 2);
            assert.equal(state.writes[1].title, state.writes[0].title);
            assert.notEqual(state.writes[1].idempotency_key, state.writes[0].idempotency_key);
        },
        { refuseFirstPrepare: true },
    );
});

test('A completion refused because the course moved on is sent again on the current revision', async () => {
    await fixture(
        async (page, state) => {
            await page.getByLabel('PDF or EPUB, up to 100 MB').setInputFiles({
                name: 'reading.pdf',
                mimeType: 'application/pdf',
                buffer: Buffer.from('%PDF-1.7\nTEST'),
            });
            await page.getByRole('button', { name: 'Add to draft', exact: true }).click();
            await page
                .getByRole('status')
                .filter({ hasText: 'File ready in the draft.' })
                .waitFor();
            assert.equal(state.completions.length, 2);
            assert.equal(state.completions[1].expected_revision, 12);
            assert.equal(
                state.completions[1].idempotency_key,
                state.completions[0].idempotency_key,
            );
        },
        { conflictFirstComplete: true },
    );
});

test('Cancel is offered only when the server says the upload can be cancelled', async () => {
    await fixture(
        async (page, state) => {
            await page.getByLabel('PDF or EPUB, up to 100 MB').setInputFiles({
                name: 'reading.pdf',
                mimeType: 'application/pdf',
                buffer: Buffer.from('%PDF-1.7\nTEST'),
            });
            await page.clock.install();
            await page.getByRole('button', { name: 'Add to draft', exact: true }).click();
            await skipRetries(page);
            assert.ok(state.transfers.length > 1, 'A broken transfer is tried again first');
            await page.getByRole('button', { name: 'Resume upload', exact: true }).waitFor();
            assert.equal(
                await page.getByRole('button', { name: 'Cancel upload', exact: true }).count(),
                0,
            );
        },
        { failTransfer: true, cannotCancel: true },
    );
});

test('Library search stays local, supports Enter and resets native card list spacing', async () => {
    await fixture(
        async (page, state) => {
            await page.setViewportSize({ width: 390, height: 844 });
            await page.getByRole('button', { name: 'Library work', exact: true }).click();
            const search = page.getByRole('searchbox', { name: 'Find a Library work' });
            await search.fill('Public book');
            await search.press('Enter');
            await page.getByRole('button', { name: 'Searching…', exact: true }).waitFor();
            assert.equal(await page.getByLabel('Course busy').textContent(), 'false');
            assert.equal(await page.getByLabel('Form submits').textContent(), '0');
            assert.equal(state.writes.length, 0);
            // The button says it is searching a moment before the request arrives here.
            while (!state.releaseSearch) await page.waitForTimeout(20);
            state.releaseSearch();
            const list = page.getByRole('list', { name: 'Library search results' });
            await list.waitFor();
            const layout = await list.evaluate((element) => {
                const style = getComputedStyle(element);
                return {
                    marker: style.listStyleType,
                    padding: style.paddingInlineStart,
                    listLeft: element.getBoundingClientRect().left,
                    fieldLeft: document
                        .querySelector('input[type="search"]')
                        .getBoundingClientRect().left,
                    overflow: document.documentElement.scrollWidth > window.innerWidth,
                };
            });
            assert.deepEqual(layout, {
                marker: 'none',
                padding: '0px',
                listLeft: layout.fieldLeft,
                fieldLeft: layout.fieldLeft,
                overflow: false,
            });
            await page.getByRole('button', { name: /Public book/ }).click();
            await page.getByRole('status').filter({ hasText: 'Selected work' }).waitFor();
            assert.equal(await list.count(), 0);
            assert.equal(
                await page.getByRole('combobox', { name: 'Format', exact: true }).innerText(),
                'PDF · English · Original',
            );
            await page.getByRole('button', { name: 'Change work', exact: true }).click();
            assert.equal(await search.inputValue(), 'Public book');
            assert.equal(await page.getByLabel('Draft revision').textContent(), '7');
        },
        { holdSearch: true },
    );
});

test('Filtering a reading position preserves the pin until a choice is confirmed', async () => {
    await fixture(async (page, state) => {
        await page.getByRole('button', { name: 'Library work', exact: true }).click();
        await page.getByRole('searchbox', { name: 'Find a Library work' }).fill('Public book');
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await page.getByRole('button', { name: /Public book/ }).click();
        const start = page.getByRole('combobox', { name: 'Start at', exact: true });
        await chooseChapter(page);
        assert.equal(await start.inputValue(), 'First chapter');
        await start.press('Enter');
        await start.press('Enter');
        assert.equal(
            await start.inputValue(),
            'First chapter',
            'Reopening keeps the current chapter active',
        );
        await start.pressSequentially('Unlisted chapter');
        await page.getByText('No matching chapters or sections.', { exact: true }).waitFor();
        await start.press('Escape');
        assert.equal(await start.inputValue(), 'First chapter');
        await start.press('Enter');
        await start.press('Home');
        await start.press('Enter');
        assert.equal(await start.inputValue(), 'Beginning of document');
        assert.equal(await page.getByLabel('Form submits').textContent(), '0');
        await page.getByRole('button', { name: 'Add to draft', exact: true }).click();
        await page
            .getByRole('status')
            .filter({ hasText: 'Resource saved to the draft.' })
            .waitFor();
        assert.equal(state.writes.length, 1);
        assert.equal('reading_starts' in state.writes[0], false);
    });
});
