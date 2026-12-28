import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, readdir, rm, mkdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import { connectedServices, isSettingsRead } from './helpers/connected-services.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const evidence = path.join(root, 'e2e/test-results/meeting-drafts');
let directory, server, browser, origin;
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-draft-browser-'));
    await mkdir(evidence, { recursive: true });
    await build({
        stdin: {
            contents: `import React,{useState}from'react';import{createRoot}from'react-dom/client';import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import{AppearanceProvider}from'./src/shared/appearance/AppearanceContext';import{MeetingDraftWorkspace}from'./src/features/groups/components/meetings/drafts/MeetingDraftWorkspace';import{MeetingDraftList}from'./src/features/groups/components/meetings/drafts/MeetingDraftList';function H(){const[open,S]=useState(true),[id,I]=useState();window.fixtureOpen=id=>{I(id);S(true)};if(location.search==='?drafts')return <MeetingDraftList groupId={42} refresh={0} onOpen={I}/>;return open&&<MeetingDraftWorkspace key={id||'new'} group={{id:42,name:'Council',slug:'council'}} types={[]} draftId={id} onClose={()=>S(false)} onPublished={id=>window.fixturePublished=id}/>};createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}><AppearanceProvider owner={document.getElementById('owner')}><H/></AppearanceProvider></QueryClientProvider>);`,
            sourcefile: 'draft-browser.tsx',
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    const css = (await readdir(path.join(root, 'dist/assets'))).filter((f) => f.endsWith('.css'));
    const styles = (
        await Promise.all(css.map((f) => readFile(path.join(root, 'dist/assets', f), 'utf8')))
    ).join('\n');
    server = createServer(async (req, res) => {
        if (req.url === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
        } else if (req.url === '/style.css') {
            res.setHeader('Content-Type', 'text/css');
            res.end(styles);
        } else {
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<html data-iarf-mode="light"><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/style.css"></head><body><div id="owner" class="iarf-network" data-iarf-appearance="v1"><div id="root"></div></div><script>${wpI18nStubScript}window.IARF_Settings={root:location.origin+'/wp-json/',nonce:'fixture',user_id:11};</script><script type="module" src="/main.js"></script></body></html>`,
            );
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    await new Promise((resolve) => server?.close(resolve));
    await rm(directory, { recursive: true, force: true });
});

async function fixture(list = false, withoutDrive = false) {
    const page = await browser.newPage({ viewport: { width: 390, height: 844 } });
    const state = {
        draft: null,
        calls: [],
        conflict: false,
        forbidden: false,
        errors: [],
        withoutDrive,
    };
    page.on('pageerror', (e) => state.errors.push(e.message));
    await page.route('**/wp-json/**', async (route) => {
        const req = route.request(),
            url = new URL(req.url()),
            method = req.method(),
            body = req.postDataJSON();
        state.calls.push({ path: url.pathname, method, body });
        const send = (data, status = 200, headers = {}) =>
            route.fulfill({
                status,
                contentType: 'application/json',
                headers,
                body: JSON.stringify(data),
            });
        const base = '/wp-json/iarf/v1/groups/42/meeting-drafts';
        if (url.pathname.startsWith(base)) {
            if (state.forbidden)
                return send(
                    {
                        code: 'meeting_draft_forbidden',
                        message: 'Only group admins and moderators can manage meeting drafts.',
                        data: { status: 403 },
                    },
                    403,
                );
            if (method === 'POST' && url.pathname.endsWith('/documents')) {
                if (!state.document) {
                    state.documentInput = body;
                    state.document = {
                        id: 'doc-fixture',
                        name: body.title,
                        kind: body.kind,
                        webViewLink: 'https://docs.google.com/document/d/doc-fixture/edit',
                    };
                    state.draft = {
                        ...state.draft,
                        revision: state.draft.revision + 1,
                        payload: {
                            ...state.draft.payload,
                            artifacts: [
                                ...state.draft.payload.artifacts,
                                {
                                    kind: body.kind,
                                    title: body.title,
                                    provider: 'gdrive',
                                    gdrive_file_id: state.document.id,
                                    url: state.document.webViewLink,
                                    link_existing: true,
                                    shared_with_calendar: false,
                                },
                            ],
                        },
                    };
                } else {
                    assert.deepEqual(body, state.documentInput);
                }
                if (state.dropDocumentResponse) {
                    state.dropDocumentResponse = false;
                    return route.abort('failed');
                }
                return send({ document: state.document, draft: state.draft }, 201);
            }
            if (method === 'GET' && url.pathname === base) {
                return send({
                    items: [
                        {
                            id: 5,
                            draft_id: 5,
                            group_id: 42,
                            title: 'Private saved meeting',
                            revision: 1,
                            state: 'draft',
                            schedule_mode: 'undecided',
                            updated_at: new Date().toISOString(),
                        },
                    ],
                    has_more: false,
                    page: 1,
                    per_page: 25,
                });
            }
            if (method === 'POST' && url.pathname === base) {
                if (state.holdSave)
                    await new Promise((resolve) => {
                        state.releaseSave = resolve;
                    });
                const { idempotency_key: _key, ...payload } = body;
                state.draft ||= {
                    id: 5,
                    draft_id: 5,
                    group_id: 42,
                    revision: 1,
                    state: 'draft',
                    payload,
                    publication_operation_id: null,
                    published_meeting_id: null,
                    updated_at: new Date().toISOString(),
                    updated_by: 11,
                };
                return send(state.draft, 201);
            }
            if (method === 'PATCH') {
                if (state.conflict) {
                    state.conflict = false;
                    return send(
                        {
                            code: 'meeting_draft_conflict',
                            message: 'This draft changed. Reload it before saving.',
                            data: { status: 409 },
                        },
                        409,
                    );
                }
                assert.equal(body.expected_revision, state.draft.revision);
                const { expected_revision: _revision, ...payload } = body;
                state.draft = { ...state.draft, revision: state.draft.revision + 1, payload };
                return send(state.draft);
            }
            if (url.pathname.endsWith('/publication-preview')) {
                const v = state.draft.payload,
                    errors = [];
                if (!v.title)
                    errors.push({
                        path: 'title',
                        code: 'missing_title',
                        message: 'Meeting title is required.',
                    });
                if (v.schedule_mode === 'undecided' || (v.schedule_mode === 'date' && !v.start_at))
                    errors.push({
                        path: 'start_at',
                        code: 'missing_start',
                        message: 'Choose a date or a scheduling poll.',
                    });
                return send({
                    ready: !errors.length,
                    errors,
                    warnings: [],
                    effects: { activity: true, notifications: true, storage: 'gdrive' },
                    effective_payload: v,
                    preview_hash: 'a'.repeat(64),
                });
            }
            if (url.pathname.endsWith('/publish'))
                return send(
                    {
                        draft_id: 5,
                        revision: state.draft.revision,
                        operation_id: 7,
                        state: 'queued',
                        meeting_id: null,
                    },
                    202,
                );
            if (url.pathname.endsWith('/publication'))
                return send({
                    draft_id: 5,
                    revision: state.draft.revision,
                    operation_id: 7,
                    state: 'completed',
                    meeting_id: 88,
                });
            return send(state.draft);
        }
        if (url.pathname.endsWith('/directory/schema'))
            return send({
                schema_version: 1,
                revision: 'r1',
                filters: [],
                details: [],
                member_types: [],
                defaults: { sort: 'active', view: 'grid' },
            });
        if (url.pathname.endsWith('/members')) {
            const people = [
                { id: 21, name: 'Group member', mention_name: 'member' },
                { id: 99, name: 'Outside guest', mention_name: 'guest' },
            ];
            // The picker reads the directory; the names of chosen people come from BuddyPress.
            return url.pathname.endsWith('/directory/members')
                ? send({ items: people, total: 2, page: 1, per_page: 20, total_pages: 1 })
                : send(people, 200, { 'x-wp-total': '2', 'x-wp-totalpages': '1' });
        }
        // A course settings answer without connections: the site has no Google Drive connection.
        if (isSettingsRead(url.pathname)) return send(state.withoutDrive ? {} : connectedServices);
        if (url.pathname.endsWith('/categories'))
            return send([{ id: 7, category_name: 'Council' }]);
        if (url.pathname.endsWith('/settings'))
            return send({
                gdrive_folders: [
                    { id: 'root', name: 'Council files' },
                    { id: 'materials', name: 'Working materials' },
                ],
                meeting_gdrive_parent: { id: 'root', name: 'Council files' },
            });
        return send({});
    });
    await page.goto(origin + (list ? '?drafts' : ''));
    if (list) await page.getByRole('heading', { name: 'Draft meetings' }).waitFor();
    else await page.getByRole('dialog', { name: 'New meeting draft' }).waitFor();
    return { page, state };
}

test('draft persistence, conflicts, members plus outsiders and reviewed publication', async () => {
    const { page, state } = await fixture();
    await page.getByRole('button', { name: 'Save draft', exact: true }).click();
    await page.getByText('Saved · Revision 1', { exact: false }).waitFor();
    assert.equal(state.draft.payload.schedule_mode, 'undecided');
    assert.ok(state.calls.every((c) => !/\/meetings(?:\/|$)|\/polls(?:\/|$)/.test(c.path)));
    await page.getByRole('button', { name: 'Review and publish' }).click();
    await page.getByRole('heading', { name: 'Review and publish' }).waitFor();
    assert.equal(
        await page.getByRole('button', { name: 'Publish meeting', exact: true }).isDisabled(),
        true,
    );
    await page.getByRole('button', { name: 'Back to draft' }).click();
    await page.getByLabel('Meeting title', { exact: true }).fill('Selected council discussion');
    state.conflict = true;
    await page.getByRole('button', { name: 'Save draft', exact: true }).click();
    await page.getByRole('alert').filter({ hasText: 'This draft changed.' }).waitFor();
    assert.equal(
        await page.getByLabel('Meeting title', { exact: true }).inputValue(),
        'Selected council discussion',
    );
    await page.getByLabel('Set a date and time', { exact: true }).check();
    await page.getByLabel('Meeting date and time', { exact: true }).fill('2027-01-15T12:30');
    await page.getByLabel('Selected people only', { exact: true }).check();
    await page.getByRole('button', { name: 'Add participants', exact: true }).click();
    const picker = page.getByRole('dialog', { name: 'Choose meeting participants' });
    await picker.getByRole('button', { name: /Group member.*@member/ }).click();
    await picker.getByRole('button', { name: /Outside guest.*@guest/ }).click();
    await picker.getByRole('button', { name: 'Continue', exact: true }).click();
    for (const mode of ['light', 'dark']) {
        await page.emulateMedia({ colorScheme: mode });
        await page.evaluate((mode) => {
            document.documentElement.setAttribute('data-iarf-mode', mode);
            const owner = document.getElementById('owner');
            const values =
                mode === 'dark'
                    ? {
                          surface: '#19212b',
                          sunken: '#111821',
                          elevated: '#242f3c',
                          text: '#edf2f7',
                          muted: '#a6b4c5',
                          border: '#3b495b',
                          link: '#71b7ff',
                          canvas: '#0c1219',
                      }
                    : {
                          surface: '#ffffff',
                          sunken: '#f7f9fb',
                          elevated: '#f1f4f8',
                          text: '#172031',
                          muted: '#64748b',
                          border: '#d2dbe7',
                          link: '#246fbd',
                          canvas: '#f7f9fb',
                      };
            for (const [name, value] of Object.entries(values))
                owner.style.setProperty('--iarf-appearance-' + name, value);
        }, mode);
        await page.waitForTimeout(50);
        assert.equal(
            await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
            true,
        );
        await page.screenshot({ path: path.join(evidence, `editor-390-${mode}.png`) });
    }
    await page.getByRole('button', { name: 'Close meeting draft' }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Keep editing' }).focus();
    await page.keyboard.press('Tab');
    assert.equal(await page.evaluate(() => document.activeElement.textContent), 'Save and close');
    await page.getByRole('alertdialog').getByRole('button', { name: 'Keep editing' }).click();
    await page.getByRole('button', { name: 'Review and publish' }).click();
    await page.getByRole('button', { name: 'Publish meeting', exact: true }).waitFor();
    assert.equal(state.draft.payload.notification_audience, 'selected');
    assert.deepEqual(state.draft.payload.participant_user_ids, [21, 99]);
    await page.getByRole('button', { name: 'Publish meeting', exact: true }).click();
    await page.getByRole('button', { name: 'Open meeting' }).waitFor();
    const calls = state.calls.filter((c) => c.path.endsWith('/publish'));
    assert.equal(calls.length, 1);
    assert.equal(calls[0].body.preview_hash, 'a'.repeat(64));
    assert.ok(calls[0].body.idempotency_key);
    await page.getByRole('button', { name: 'Open meeting' }).click();
    assert.equal(await page.evaluate(() => window.fixturePublished), 88);
    assert.deepEqual(state.errors, []);
    await page.close();
});

test('permission loss clears private editor contents', async () => {
    const { page, state } = await fixture();
    await page.getByLabel('Meeting title', { exact: true }).fill('Private draft contents');
    state.forbidden = true;
    await page.getByRole('button', { name: 'Save draft', exact: true }).click();
    await page.getByText('You no longer have access to this draft.', { exact: false }).waitFor();
    assert.equal(await page.getByText('Private draft contents', { exact: true }).count(), 0);
    assert.equal(await page.evaluate(() => localStorage.length), 0);
    assert.deepEqual(state.errors, []);
    await page.close();
});

test('Google Doc creation saves and attaches before publication, including lost-response recovery', async () => {
    const { page, state } = await fixture();
    await page.getByLabel('Meeting title', { exact: true }).fill('Draft with materials');
    await page.getByLabel('Document title', { exact: true }).fill('Working agenda');
    await page.getByLabel('Google Drive folder', { exact: true }).selectOption('materials');
    state.dropDocumentResponse = true;
    await page.getByRole('button', { name: 'Create Google Doc', exact: true }).click();
    await page.getByRole('button', { name: 'Retry document request' }).waitFor();
    assert.equal(
        await page.getByRole('button', { name: 'Review and publish', exact: true }).isDisabled(),
        true,
    );
    await page.getByRole('button', { name: 'Retry document request' }).click();
    const link = page.getByRole('link', {
        name: 'Open Working agenda in Google Docs',
        exact: true,
    });
    await link.waitFor();
    assert.equal(await link.getAttribute('href'), state.document.webViewLink);
    assert.equal(state.calls.filter((c) => c.path.endsWith('/documents')).length, 2);
    assert.equal(state.calls.filter((c) => c.path.endsWith('/publish')).length, 0);
    assert.equal(state.draft.payload.artifacts.length, 1);
    assert.equal(state.draft.payload.gdrive_parent_id, 'materials');
    assert.equal(state.draft.payload.artifacts[0].shared_with_calendar, false);
    assert.equal(state.draft.state, 'draft');
    assert.equal(await page.getByLabel('Document title', { exact: true }).inputValue(), '');
    await page.getByRole('region', { name: 'Create meeting material' }).scrollIntoViewIfNeeded();
    await page.screenshot({ path: path.join(evidence, 'created-document-390.png') });
    assert.deepEqual(state.errors, []);
    await page.close();
});

test('a site without a Google Drive connection offers no Google document', async () => {
    const { page, state } = await fixture(false, true);
    await page.getByText('Additional document creation requests', { exact: false }).waitFor();
    assert.equal(await page.getByRole('region', { name: 'Create meeting material' }).count(), 0);
    assert.deepEqual(state.errors, []);
    await page.close();
});

test('chosen lead times and channels persist, with participants unavailable until selected', async () => {
    const { page, state } = await fixture();
    await page.getByLabel('Automatic reminders before the meeting', { exact: true }).check();
    assert.equal(
        (await page
            .getByLabel('Reminder audience')
            .locator('option[value="selected"]')
            .getAttribute('disabled')) !== null,
        true,
    );
    await page.getByLabel('Push', { exact: true }).uncheck();
    await page.getByLabel('Another number of days', { exact: true }).fill('5');
    await page.getByRole('button', { name: 'Add reminder', exact: true }).click();
    await page.getByRole('button', { name: 'Save draft', exact: true }).click();
    await page.getByText('Saved · Revision 1', { exact: false }).waitFor();
    assert.deepEqual(state.draft.payload.reminders, {
        enabled: true,
        days_before: [5, 3, 1],
        audience: 'group',
        channels: ['email', 'in_app'],
    });
    for (const width of [390, 1280]) {
        await page.setViewportSize({ width, height: 960 });
        await page
            .getByRole('region', { name: 'Automatic meeting reminders' })
            .scrollIntoViewIfNeeded();
        assert.equal(
            await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
            true,
        );
        await page.screenshot({ path: path.join(evidence, `automatic-reminders-${width}.png`) });
    }
    await page.setViewportSize({ width: 390, height: 960 });
    await page.evaluate(() => {
        document.documentElement.setAttribute('data-iarf-mode', 'dark');
        const owner = document.getElementById('owner');
        for (const [name, value] of Object.entries({
            surface: '#19212b',
            sunken: '#111821',
            elevated: '#242f3c',
            text: '#edf2f7',
            muted: '#a6b4c5',
            border: '#3b495b',
            link: '#71b7ff',
            canvas: '#0c1219',
        }))
            owner.style.setProperty('--iarf-appearance-' + name, value);
    });
    await page.screenshot({ path: path.join(evidence, 'automatic-reminders-390-dark.png') });
    assert.deepEqual(state.errors, []);
    await page.close();
});

test('a late save acknowledgement cannot restore contents after another account signs in', async () => {
    const { page, state } = await fixture();
    state.holdSave = true;
    await page.getByLabel('Meeting title', { exact: true }).fill('Private pending save');
    await page.getByRole('button', { name: 'Save draft', exact: true }).click();
    while (!state.releaseSave) await new Promise((resolve) => setTimeout(resolve, 5));
    await page.evaluate(() =>
        window.dispatchEvent(
            new CustomEvent('iarf-api-failure', {
                detail: { kind: 'session', memberChanged: true },
            }),
        ),
    );
    state.releaseSave();
    await page.getByText('Another member is signed in on this browser', { exact: false }).waitFor();
    await page.waitForTimeout(100);
    assert.equal(await page.getByText('Private pending save', { exact: true }).count(), 0);
    assert.equal(
        await page.getByRole('button', { name: 'Close meeting draft' }).isDisabled(),
        false,
    );
    assert.deepEqual(state.errors, []);
    await page.close();
});

test('session loss hides an already cached private draft list', async () => {
    const { page, state } = await fixture(true);
    await page.getByText('Private saved meeting', { exact: true }).waitFor();
    await page.evaluate(() =>
        window.dispatchEvent(new CustomEvent('iarf-api-failure', { detail: { kind: 'session' } })),
    );
    await page.getByText('You no longer have access to meeting drafts.', { exact: true }).waitFor();
    assert.equal(await page.getByText('Private saved meeting', { exact: true }).count(), 0);
    assert.deepEqual(state.errors, []);
    await page.close();
});
