import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdir, mkdtemp, readdir, readFile, rm } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { expect } from '@playwright/test';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// Admin > Contacts > an official group, against fixtures shaped like ContactOfficialView and
// ContactProvider in src/api/groupContacts.ts. Requests go through the real API client and are
// answered by Playwright. IARF_CONTACTS_SCREENS=<dir> also saves review screenshots.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const screensDir = process.env.IARF_CONTACTS_SCREENS || '';
let directory, server, browser, origin, cssNames;

const entry = `
import React from 'react';import{createRoot}from'react-dom/client';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import{createMemoryRouter,RouterProvider}from'react-router';
import{mountFeedbackSystem}from'./src/shared/feedback';mountFeedbackSystem();
import AdminContactsPage from './src/features/groups/contacts/AdminContactsPage';
const client=new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});
function Shell(){return <div className="iarf-app-content min-h-screen" data-iarf-appearance="v1"><AdminContactsPage/></div>}
const start=new URLSearchParams(location.search).get('at')||'/network/admin/contacts/groups/11';
const router=createMemoryRouter([{path:'/network/admin/contacts',element:<Shell/>},{path:'/network/admin/contacts/groups/:groupId',element:<Shell/>},{path:'*',element:<p>Elsewhere</p>}],{initialEntries:[start]});
window.fixtureRouter=router;
createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><RouterProvider router={router}/></QueryClientProvider>);
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-official-contacts-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'official-contacts-entry.tsx',
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        loader: { '.css': 'empty', '.scss': 'empty' },
        logLevel: 'silent',
    });
    const assets = path.join(root, 'dist/assets');
    cssNames = existsSync(assets)
        ? (await readdir(assets)).filter(
              (name) => name.endsWith('.css') && !name.startsWith('shell-'),
          )
        : [];
    if (screensDir)
        assert.ok(cssNames.length, 'build Network CSS (npm run build) before taking screenshots');
    server = createServer(async (req, res) => {
        const url = new URL(req.url, 'http://fixture');
        if (url.pathname === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        if (url.pathname.startsWith('/css/') && cssNames.includes(path.basename(url.pathname))) {
            res.setHeader('Content-Type', 'text/css');
            res.end(await readFile(path.join(assets, path.basename(url.pathname))));
            return;
        }
        const mode = url.searchParams.get('mode') === 'dark' ? 'dark' : 'light';
        const css = url.searchParams.get('css') === '1' ? cssNames : [];
        res.setHeader('Content-Type', 'text/html');
        res.end(
            `<!doctype html><html lang="en-GB" data-iarf-mode="${mode}"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Official group fixture</title>${css.map((name) => `<link rel="stylesheet" href="/css/${name}">`).join('')}<style>body{margin:0;background:var(--iarf-appearance-canvas,#fff)}</style></head><body class="iarf-app-page"><div id="root" class="iarf-app iarf-app--network iarf-network" data-iarf-app="network" data-iarf-product="network" data-iarf-product-kind="react" data-iarf-appearance="v1" data-iarf-mode="${mode}"></div><script>${wpI18nStubScript}window.IARF_Settings={user_id:1,root:'/wp-json/',app_root:'/network',nonce:'fixture'};</script><script type="module" src="/main.js"></script></body></html>`,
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

const providers = () => [
    {
        key: 'registry',
        name: 'Example Registry',
        badge: 'Example Registry',
        scopes: [
            { id: '4', label: 'Member groups', description: 'Member groups and their chapters.' },
            { id: '7', label: 'Partners', description: '' },
        ],
        error: '',
    },
];

// What the page is given when the source cannot answer: no categories, and the error the server sends.
const providersWithoutSource = () =>
    providers().map((item) => ({ ...item, scopes: [], error: 'contacts_provider_unavailable' }));

const members = [
    { id: 9, name: 'Amara Osei', role: 'member' },
    { id: 5, name: 'Kofi Brandt', role: 'mod' },
    { id: 1, name: 'Ines Varga', role: 'admin' },
];

const plain = (patch = {}) => ({
    group: { id: 11, name: 'Riverside Dialogue Working Group', status: 'private' },
    official: null,
    stewards: [],
    sharing: [],
    mirrors: { linked: 0, departed: 0, remembered: 0 },
    conditions: [],
    members,
    ...patch,
});

const official = (patch = {}, reconcile = {}) =>
    plain({
        official: {
            provider: 'registry',
            provider_name: 'Example Registry',
            scopes: [
                { id: '4', label: 'Member groups', known: true },
                { id: '99', label: 'Old category', known: false },
            ],
            revision: 3,
            official_by: { id: 1, name: 'Ines Varga' },
            official_at: '2026-12-01T09:00:00Z',
            reconcile: {
                status: 'unknown_scopes',
                due: false,
                reconciled_at: '2026-12-06T08:00:00Z',
                unknown_scopes: ['99'],
                suppressed: 1,
                counts: { held: 42 },
                ...reconcile,
            },
        },
        stewards: [{ id: 1, name: 'Ines Varga' }],
        sharing: [
            {
                id: 31,
                mode: 'include',
                type: 'organisation',
                external_id: '120',
                display_name: 'Lakeside Fellowship',
                linked: true,
            },
            {
                id: 32,
                mode: 'exclude',
                type: 'person',
                external_id: '77',
                display_name: 'Jon Hale',
                linked: false,
            },
        ],
        mirrors: { linked: 40, departed: 2, remembered: 1 },
        ...patch,
    });

const hits = [
    {
        type: 'person',
        id: '81',
        kind: 'person',
        display_name: 'Maria Rossi',
        organisation_name: 'Geneva Riverstone Interfaith Circle',
        country: 'CH',
        admin_only: false,
        emails: ['maria@example.org'],
        group: { held: true, sharing: '', sharing_id: null },
    },
    {
        type: 'organisation',
        id: '140',
        kind: 'organisation',
        display_name: 'Harbour Light Trust',
        organisation_name: '',
        country: 'GB',
        admin_only: true,
        emails: [],
        group: { held: false, sharing: '', sharing_id: null },
    },
    {
        type: 'person',
        id: '77',
        kind: 'person',
        display_name: 'Jon Hale',
        organisation_name: '',
        country: '',
        admin_only: false,
        emails: [],
        group: { held: false, sharing: 'exclude', sharing_id: 32 },
    },
];

// A steward of group 11 asked for a member organisation, which only site administrators share.
const requestRow = {
    id: 33,
    mode: 'request',
    type: 'organisation',
    external_id: '140',
    display_name: 'Harbour Light Trust',
    linked: false,
    admin_only: true,
    created_by: { id: 9, name: 'Amara Osei' },
    created_at: '2026-12-07T10:00:00Z',
    decided_by: null,
    decided_at: null,
    contact_id: null,
};
const openRequests = () => [
    {
        id: 33,
        group: { id: 11, name: 'Riverside Dialogue Working Group' },
        type: 'organisation',
        external_id: '140',
        display_name: 'Harbour Light Trust',
        requested_by: { id: 9, name: 'Amara Osei' },
        requested_at: '2026-12-07T10:00:00Z',
    },
];

// A steward of group 11, which lets its stewards share, included a member record themselves.
const stewardShared = () => [
    {
        id: 34,
        group: { id: 11, name: 'Riverside Dialogue Working Group' },
        type: 'person',
        external_id: '88',
        display_name: 'Leila Haddad',
        shared_by: { id: 9, name: 'Amara Osei' },
        shared_at: '2026-12-07T11:00:00Z',
        contact_id: 501,
    },
];

// Writes to the source through the site, newest first, in two pages.
const historyPages = () => [
    {
        items: [
            {
                id: 42,
                group: { id: 11, name: 'Riverside Dialogue Working Group' },
                contact_id: 410,
                provider: 'registry',
                type: 'organisation',
                external_id: '120',
                display_name: 'Lakeside Fellowship',
                fields: ['emails', 'country'],
                before: { emails: ['office@lakeside.example'], country: 'GB' },
                after: {
                    emails: ['hello@lakeside.example', 'office@lakeside.example'],
                    country: 'IE',
                },
                by: { id: 9, name: 'Amara Osei' },
                role: 'steward',
                via: 'agent',
                at: '2026-12-07T12:00:00Z',
                undo_of: null,
                undone: null,
                can_undo: true,
            },
            {
                id: 41,
                group: null,
                contact_id: null,
                provider: 'registry',
                type: 'organisation',
                external_id: '140',
                display_name: 'Harbour Light Trust',
                fields: ['phones'],
                before: { phones: [{ number: '+44 20 7946 0000', label: 'Office' }] },
                after: { phones: [] },
                by: { id: 1, name: 'Ines Varga' },
                role: 'site_admin',
                via: 'app',
                at: '2026-12-06T09:30:00Z',
                undo_of: null,
                undone: { by: { id: 1, name: 'Ines Varga' }, at: '2026-12-06T10:00:00Z' },
                can_undo: false,
            },
        ],
        next_before_id: 41,
    },
    {
        items: [
            {
                id: 39,
                group: { id: 11, name: 'Riverside Dialogue Working Group' },
                contact_id: 412,
                provider: 'registry',
                type: 'person',
                external_id: '77',
                display_name: 'Jon Hale',
                fields: ['verified_month'],
                before: { verified_month: '' },
                after: { verified_month: '2026-11' },
                by: { id: 1, name: 'Ines Varga' },
                role: 'site_admin',
                via: 'app',
                at: '2026-12-05T15:00:00Z',
                undo_of: 38,
                undone: null,
                can_undo: false,
            },
        ],
        next_before_id: null,
    },
];

const siteSettings = () => ({
    revision: 4,
    available: true,
    schema_current: true,
    schema_missing: [],
    suppression: {
        enabled: true,
        available: true,
        key: 'dedicated',
        dedicated_key_rejected: false,
        kept_out: { site: 0, groups: 0 },
    },
    groups: [
        {
            id: 11,
            name: 'Riverside Dialogue Working Group',
            slug: 'riverside-dialogue',
            enabled: true,
            records: 42,
            trashed: 2,
            admins: [{ id: 1, name: 'Ines Varga' }],
            official: { provider: 'registry', status: 'unknown_scopes', due: false, requests: 1 },
        },
        {
            id: 12,
            name: 'Advocacy',
            slug: 'advocacy',
            enabled: true,
            records: 3,
            trashed: 0,
            admins: [{ id: 1, name: 'Ines Varga' }],
            official: null,
        },
        {
            id: 13,
            name: 'Old Working Group',
            slug: 'old-working-group',
            enabled: false,
            records: 1,
            trashed: 0,
            admins: [],
            official: null,
        },
    ],
    totals: { groups_enabled: 2, records: 46, trashed: 2 },
    updated_by: null,
    updated_at: null,
    agents_site_routes: false,
    providers: [{ key: 'registry', name: 'Example Registry' }],
});

async function open({
    start = plain(),
    at = '/network/admin/contacts/groups/11',
    width = 1280,
    height = 900,
    dark = false,
    css = false,
    undoConflict = false,
    busy = false,
    sourceDown = false,
    failing: failingNow = [],
} = {}) {
    const page = await browser.newPage({ viewport: { width, height }, locale: 'en-GB' });
    const errors = [];
    const requests = [];
    // Names of the endpoints that answer 503 until a test clears them.
    const failing = new Set(failingNow);
    page.on('pageerror', (error) => errors.push(error.message));
    let current = start;
    let settings = siteSettings();
    let requestsLeft = openRequests();
    let shared = stewardShared();
    const pages = historyPages();
    await page.route('**/wp-json/**', async (route) => {
        const request = route.request();
        const url = new URL(request.url());
        const where = url.pathname.replace(/^\/wp-json\//, '');
        const method = request.method();
        const body = request.postData() ? JSON.parse(request.postData()) : null;
        requests.push({ method, at: where, body });
        const json = (data, status = 200) =>
            route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(data) });
        const outage = {
            code: 'rest_unavailable',
            message: 'The server did not answer.',
            data: { status: 503 },
        };
        const group = 'iarf/v1/admin/contacts/groups/11';
        if (where === 'iarf/v1/admin/contacts/settings') {
            if (method === 'PATCH') {
                settings = {
                    ...settings,
                    revision: settings.revision + 1,
                    agents_site_routes: body.agents_site_routes ?? settings.agents_site_routes,
                };
            }
            return json(settings);
        }
        if (where === 'iarf/v1/admin/contacts/requests')
            return failing.has('requests') ? json(outage, 503) : json(requestsLeft);
        if (where === 'iarf/v1/admin/contacts/shared')
            return failing.has('shared') ? json(outage, 503) : json({ items: shared });
        if (/\/sharing\/34\/keep$/.test(where) && method === 'POST') {
            shared = [];
            return json(current);
        }
        if (where === 'iarf/v1/admin/contacts/history')
            return json(url.searchParams.get('before_id') === '41' ? pages[1] : pages[0]);
        if (/^iarf\/v1\/admin\/contacts\/history\/\d+\/undo$/.test(where)) {
            if (undoConflict)
                return json(
                    {
                        code: 'contacts_history_changed_since',
                        message: 'Changed since.',
                        data: { status: 409, current_revision: 9 },
                    },
                    409,
                );
            const undone = pages[0].items[0];
            const marked = {
                ...undone,
                undone: { by: { id: 1, name: 'Ines Varga' }, at: '2026-12-07T13:00:00Z' },
                can_undo: false,
            };
            const undo = {
                ...undone,
                id: 43,
                before: undone.after,
                after: undone.before,
                by: { id: 1, name: 'Ines Varga' },
                role: 'site_admin',
                via: 'app',
                at: '2026-12-07T13:00:00Z',
                undo_of: 42,
                can_undo: true,
            };
            pages[0] = { ...pages[0], items: [undo, marked, ...pages[0].items.slice(1)] };
            return json({ undone: marked, undo });
        }
        if (/\/sharing\/\d+\/decision$/.test(where) && method === 'POST') {
            requestsLeft = [];
            current = {
                ...current,
                sharing: current.sharing.filter((row) => row.mode !== 'request'),
            };
            return json(current);
        }
        if (where === 'iarf/v1/admin/contacts/providers')
            return json(sourceDown ? providersWithoutSource() : providers());
        if (where === 'iarf/v1/admin/contacts/providers/registry/search') return json(hits);
        if (where === `${group}/official` && method === 'GET') return json(current);
        if (where === `${group}/official` && method === 'PUT') {
            if (busy)
                return json(
                    {
                        code: 'contacts_official_busy',
                        message:
                            'This group’s official records are being brought up to date. Try again in a minute.',
                        data: { status: 409 },
                    },
                    409,
                );
            current = official(
                {
                    stewards: members
                        .filter((member) => body.stewards.includes(member.id))
                        .map(({ id, name }) => ({ id, name })),
                    sharing: [],
                    mirrors: { linked: 0, departed: 0, remembered: 0 },
                },
                { status: '', reconciled_at: null, unknown_scopes: [], suppressed: 0 },
            );
            current.official.revision = (body.expected_revision || 0) + 1;
            current.official.scopes = body.scopes.map((id) => ({
                id,
                label: providers()[0].scopes.find((scope) => scope.id === id)?.label ?? id,
                known: true,
            }));
            return json(current);
        }
        if (where === `${group}/official` && method === 'DELETE') {
            current = plain({ mirrors: { linked: 0, departed: 42, remembered: 1 } });
            return json(current);
        }
        if (where === `${group}/reconcile`)
            return json({
                result: { status: 'incomplete', remaining: true, counts: { refreshed: 10 } },
                view: current,
            });
        if (where === `${group}/sharing` && method === 'POST') return json(current);
        if (where.startsWith(`${group}/sharing/`) && method === 'DELETE') {
            shared = shared.filter((item) => !where.endsWith(`/sharing/${item.id}`));
            return json(current);
        }
        return json({ code: 'rest_no_route', message: 'No route.', data: { status: 404 } }, 404);
    });
    await page.goto(
        `${origin}/?mode=${dark ? 'dark' : 'light'}&css=${css ? 1 : 0}&at=${encodeURIComponent(at)}`,
    );
    return { page, errors, requests, failing };
}

test('Admin > Contacts: official rows, links to each group and the agents switch', async () => {
    const { page, errors, requests } = await open({ at: '/network/admin/contacts' });
    try {
        const row = (name) =>
            page.getByRole('listitem').filter({ has: page.getByRole('link', { name }) });
        const riverside = row('Riverside Dialogue Working Group');
        await expect(riverside.getByText('official · needs attention')).toBeVisible();
        await expect(riverside.getByRole('link', { name: 'Official records' })).toHaveAttribute(
            'href',
            '/network/admin/contacts/groups/11',
        );
        await expect(
            row('Advocacy').getByRole('link', { name: 'Make official', exact: true }),
        ).toHaveAttribute('href', '/network/admin/contacts/groups/12');
        // A group that has turned contacts off is not offered.
        await expect(
            row('Old Working Group').getByRole('link', { name: 'Make official' }),
        ).toHaveCount(0);

        const agents = page.getByRole('group', { name: 'Official groups and records' });
        await expect(agents.getByRole('radio', { name: /^In the app only/ })).toBeChecked();
        await agents.getByText('Agents may change them').click();
        await page.getByRole('button', { name: 'Save settings' }).click();
        await expect(page.getByRole('button', { name: 'Save settings' })).toBeDisabled();
        const patch = requests.find((request) => request.method === 'PATCH');
        assert.deepEqual(patch.body, { agents_site_routes: true, expected_revision: 4 });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a group that does not meet the conditions cannot be made official yet', async () => {
    const { page, errors } = await open({
        start: plain({
            conditions: [
                { code: 'group_public', blocking: true },
                { code: 'group_contacts_off', blocking: false },
            ],
        }),
    });
    try {
        await expect(
            page.getByRole('heading', { name: 'Riverside Dialogue Working Group', level: 1 }),
        ).toBeVisible();
        const alert = page.getByRole('alert');
        await expect(alert.getByText('Before this group can be made official:')).toBeVisible();
        await expect(alert.getByText(/^The group is public\./)).toBeVisible();
        await expect(page.getByText(/^The group has not turned contacts on\./)).toBeVisible();
        await expect(page.getByRole('button', { name: 'Make official' })).toBeDisabled();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('making a group official sends the source, categories and stewards with revision 0', async () => {
    const { page, errors, requests } = await open();
    try {
        await expect(page.getByRole('heading', { name: 'Make this group official' })).toBeVisible();
        // Admins first, then moderators, then members.
        const stewards = page.getByRole('group', { name: 'Stewards' });
        await expect(stewards.getByRole('checkbox')).toHaveCount(3);
        const names = await stewards.locator('label').allInnerTexts();
        assert.deepEqual(
            names.map((name) =>
                name
                    .split('\n')[0]
                    .replace(/group admin|moderator/, '')
                    .trim(),
            ),
            ['Ines Varga', 'Kofi Brandt', 'Amara Osei'],
        );
        await page.getByRole('checkbox', { name: /^Member groups/ }).check();
        await page.getByRole('checkbox', { name: /^Ines Varga/ }).check();
        await page
            .getByRole('checkbox', {
                name: /^Stewards may share members’ and individuals’ records/,
            })
            .check();
        await page.getByRole('button', { name: 'Make official' }).click();
        await expect(page.getByText('The group is now official.', { exact: false })).toBeAttached();
        const put = requests.find((request) => request.method === 'PUT');
        assert.deepEqual(put.body, {
            provider: 'registry',
            scopes: ['4'],
            stewards: [1],
            stewards_share_admin_only: true,
            expected_revision: 0,
        });
        await expect(page.getByText(/^Official since /)).toBeVisible();
        await expect(page.getByRole('heading', { name: 'What the group holds' })).toBeVisible();
        await expect(
            page.getByText('The group is being filled in the background.', { exact: false }),
        ).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a group whose records are being brought up to date says so, not that someone else changed it', async () => {
    const { page, errors, requests } = await open({ busy: true });
    try {
        await page.getByRole('checkbox', { name: /^Member groups/ }).check();
        await page.getByRole('checkbox', { name: /^Ines Varga/ }).check();
        await page
            .getByRole('checkbox', {
                name: /^Stewards may share members’ and individuals’ records/,
            })
            .check();
        await page.getByRole('button', { name: 'Make official' }).click();
        await expect(
            page.getByText('are being brought up to date. Try again in a minute.', {
                exact: false,
            }),
        ).toBeVisible();
        await expect(
            page.getByText('Another administrator changed this group', { exact: false }),
        ).toHaveCount(0);
        assert.equal(requests.filter((request) => request.method === 'PUT').length, 1);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('taking a category out of an official group asks first, and Cancel sends nothing', async () => {
    const { page, errors, requests } = await open({ start: official() });
    try {
        await page.getByRole('checkbox', { name: /^Old category/ }).uncheck();
        await page.getByRole('button', { name: 'Save changes' }).click();
        const dialog = page.getByRole('dialog');
        await expect(
            dialog.getByText(/^Records that came in only under Old category leave the group/),
        ).toBeVisible();
        await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
        await expect(dialog).toHaveCount(0);
        assert.equal(requests.filter((request) => request.method === 'PUT').length, 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('categories are kept as they are while the source cannot answer', async () => {
    const start = official();
    start.official.scopes = start.official.scopes.map((scope) => ({ ...scope, known: true }));
    const { page, errors } = await open({ start, sourceDown: true });
    try {
        await expect(page.getByText('could not be read just now', { exact: false })).toBeVisible();
        await expect(page.getByRole('checkbox', { name: /^Member groups/ })).toBeChecked();
        await expect(page.getByRole('checkbox', { name: /^Member groups/ })).toBeDisabled();
        await expect(page.getByRole('checkbox', { name: /^Old category/ })).toBeChecked();
        await expect(page.getByRole('checkbox', { name: /^Old category/ })).toBeDisabled();
        await expect(page.getByText('No longer exists in the source. Untick it.')).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a steward who is no longer a member is shown ticked, and unticking them saves', async () => {
    const { page, errors, requests } = await open({
        start: official({
            stewards: [
                { id: 1, name: 'Ines Varga' },
                { id: 77, name: 'Former Steward' },
            ],
        }),
    });
    try {
        const former = page.getByRole('checkbox', { name: /^Former Steward/ });
        await expect(former).toBeChecked();
        await expect(page.getByText('No longer eligible', { exact: true })).toBeVisible();
        await former.uncheck();
        await page.getByRole('button', { name: 'Save changes' }).click();
        await expect(page.getByText('Changes saved.', { exact: false })).toBeAttached();
        const put = requests.find((request) => request.method === 'PUT');
        assert.deepEqual(put.body, {
            provider: 'registry',
            scopes: ['4', '99'],
            stewards: [1],
            stewards_share_admin_only: false,
            expected_revision: 3,
        });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('an official group: a category gone from the source, counts and a check now', async () => {
    const { page, errors, requests } = await open({ start: official() });
    try {
        await expect(
            page.getByText(
                'Official since 1 December 2026: records from Example Registry are kept in step with this group. Made official by Ines Varga.',
            ),
        ).toBeVisible();
        await expect(page.getByRole('checkbox', { name: /^Old category/ })).toBeChecked();
        await expect(page.getByText('No longer exists in the source. Untick it.')).toBeVisible();
        await expect(
            page.getByText(/^Some of the chosen categories no longer exist in Example Registry\./),
        ).toBeVisible();
        await expect(
            page.getByText('No longer in Example Registry: Old category.', { exact: true }),
        ).toBeVisible();
        await expect(page.getByText('40 records are kept in step with the source.')).toBeVisible();
        await expect(page.getByText(/^2 records are in the group’s trash/)).toBeVisible();
        await expect(page.getByText(/^1 record is not shared because an address/)).toBeVisible();
        await expect(page.getByRole('button', { name: 'Save changes' })).toBeDisabled();

        await page.getByRole('button', { name: 'Check now' }).click();
        await expect(
            page.getByText('Checked part of the records; the rest follows in the background.'),
        ).toBeVisible();
        assert.ok(requests.some((request) => request.at.endsWith('/reconcile')));

        // Unticking the vanished category is a change that can be saved with the revision.
        await page.getByRole('checkbox', { name: /^Old category/ }).uncheck();
        await page.getByRole('button', { name: 'Save changes' }).click();
        const dialog = page.getByRole('dialog');
        await expect(
            dialog.getByText('Remove these categories from this group?', { exact: true }),
        ).toBeVisible();
        await dialog.getByRole('button', { name: 'Remove', exact: true }).click();
        await expect(page.getByText('Changes saved.', { exact: false })).toBeAttached();
        const put = requests.find((request) => request.method === 'PUT');
        assert.deepEqual(put.body, {
            provider: 'registry',
            scopes: ['4'],
            stewards: [1],
            stewards_share_admin_only: false,
            expected_revision: 3,
        });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('single records: search names the group, and each hit offers the right change', async () => {
    const { page, errors, requests } = await open({ start: official() });
    try {
        const included = page.getByRole('list', { name: 'Also included' });
        await expect(included.getByRole('listitem')).toHaveText([/Lakeside Fellowship/]);
        await expect(included.getByRole('button', { name: 'Stop including' })).toBeVisible();
        const excluded = page.getByRole('list', { name: 'Kept out of this group' });
        await expect(excluded.getByRole('listitem')).toHaveText([/Jon Hale/]);

        const search = page.getByRole('searchbox', {
            name: 'Find a record by name or email address',
        });
        await search.fill('r');
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await expect(page.getByText('Type at least two characters.')).toBeVisible();

        await search.fill('ri');
        await page
            .getByRole('combobox', { name: 'People or organisations' })
            .selectOption('person');
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        const maria = page.getByRole('listitem').filter({ hasText: 'Maria Rossi' });
        await expect(maria.getByText('held by this group')).toBeVisible();
        await expect(
            maria.getByText(
                'Geneva Riverstone Interfaith Circle · Switzerland · maria@example.org',
            ),
        ).toBeVisible();
        const searchCall = requests.find((request) => request.at.endsWith('/search'));
        assert.deepEqual(searchCall.body, { text: 'ri', kind: 'person', limit: 20, group_id: 11 });

        const harbour = page.getByRole('listitem').filter({ hasText: 'Harbour Light Trust' });
        await expect(
            harbour.getByText('Only site administrators may share this record.'),
        ).toBeVisible();

        await maria.getByRole('button', { name: 'Keep out of this group' }).click();
        await expect
            .poll(
                () =>
                    requests.find(
                        (request) => request.method === 'POST' && request.at.endsWith('/sharing'),
                    )?.body,
            )
            .toEqual({ type: 'person', external_id: '81', mode: 'exclude' });

        await harbour.getByRole('button', { name: 'Include' }).click();
        await page
            .getByRole('dialog')
            .getByRole('button', { name: 'Include', exact: true })
            .click();
        await expect
            .poll(() =>
                requests
                    .filter(
                        (request) => request.method === 'POST' && request.at.endsWith('/sharing'),
                    )
                    .map((request) => request.body.mode),
            )
            .toEqual(['exclude', 'include']);

        await excluded.getByRole('button', { name: 'Share again' }).click();
        await page
            .getByRole('dialog')
            .getByRole('button', { name: 'Include', exact: true })
            .click();
        await expect
            .poll(
                () =>
                    requests.find(
                        (request) =>
                            request.method === 'DELETE' && request.at.includes('/sharing/'),
                    )?.at,
            )
            .toBe('iarf/v1/admin/contacts/groups/11/sharing/32');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a steward’s request is approved on the group’s page', async () => {
    const base = official();
    const { page, errors, requests } = await open({
        start: { ...base, sharing: [...base.sharing, requestRow] },
    });
    try {
        const asked = page.getByRole('list', { name: 'Asked for by stewards' });
        const row = asked.getByRole('listitem').filter({ hasText: 'Harbour Light Trust' });
        await expect(row.getByText(/Asked by Amara Osei on/)).toBeVisible();
        await expect(row.getByRole('button', { name: 'Decline' })).toBeVisible();
        await row.getByRole('button', { name: 'Approve' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Cancel', exact: true }).click();
        await expect(asked).toBeVisible();
        assert.equal(requests.filter((request) => request.at.endsWith('/decision')).length, 0);
        await row.getByRole('button', { name: 'Approve' }).click();
        await page
            .getByRole('dialog')
            .getByRole('button', { name: 'Approve', exact: true })
            .click();
        await expect(asked).toHaveCount(0);
        const decision = requests.find((request) => request.at.endsWith('/decision'));
        assert.equal(decision.at, 'iarf/v1/admin/contacts/groups/11/sharing/33/decision');
        assert.deepEqual(decision.body, { decision: 'approve' });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('Admin > Contacts: a list that cannot be loaded says so, and Try again loads it', async () => {
    const { page, errors, failing } = await open({
        at: '/network/admin/contacts',
        failing: ['requests', 'shared'],
    });
    try {
        const requests = page.getByRole('region', { name: 'Requests from stewards' });
        const included = page.getByRole('region', { name: 'Included by stewards' });
        await expect(
            requests.getByText('The requests from stewards could not be loaded.'),
        ).toBeVisible();
        await expect(
            included.getByText('The records stewards included could not be loaded.'),
        ).toBeVisible();
        failing.clear();
        await requests.getByRole('button', { name: 'Try again' }).click();
        await expect(
            requests.getByRole('listitem').filter({ hasText: 'Harbour Light Trust' }),
        ).toBeVisible();
        await included.getByRole('button', { name: 'Try again' }).click();
        await expect(page.getByText('1 request waiting')).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('Admin > Contacts lists stewards’ requests from every group, and declines one', async () => {
    const { page, errors, requests } = await open({ at: '/network/admin/contacts' });
    try {
        const part = page.getByRole('region', { name: 'Requests from stewards' });
        const row = part.getByRole('listitem').filter({ hasText: 'Harbour Light Trust' });
        await expect(
            row.getByRole('link', { name: 'Riverside Dialogue Working Group' }),
        ).toHaveAttribute('href', '/network/admin/contacts/groups/11');
        await expect(page.getByText('1 request waiting')).toBeVisible();
        await row.getByRole('button', { name: 'Decline' }).click();
        await expect(part).toHaveCount(0);
        const decision = requests.find((request) => request.at.endsWith('/decision'));
        assert.equal(decision.at, 'iarf/v1/admin/contacts/groups/11/sharing/33/decision');
        assert.deepEqual(decision.body, { decision: 'decline' });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('Admin > Contacts: records stewards included themselves are kept or removed', async () => {
    const { page, errors, requests } = await open({ at: '/network/admin/contacts' });
    try {
        const part = page.getByRole('region', { name: 'Included by stewards' });
        const row = part.getByRole('listitem').filter({ hasText: 'Leila Haddad' });
        await expect(row.getByText(/Included by Amara Osei on 7 December 2026/)).toBeVisible();
        await row.getByRole('button', { name: 'Keep' }).click();
        await expect(part).toHaveCount(0);
        const keep = requests.find((request) => request.at.endsWith('/keep'));
        assert.equal(keep.at, 'iarf/v1/admin/contacts/groups/11/sharing/34/keep');
        assert.equal(keep.method, 'POST');
        assert.equal(keep.body, null);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
    const second = await open({ at: '/network/admin/contacts' });
    try {
        const part = second.page.getByRole('region', { name: 'Included by stewards' });
        await part.getByRole('button', { name: 'Remove from this group' }).click();
        await second.page
            .getByRole('dialog')
            .getByRole('button', { name: 'Remove', exact: true })
            .click();
        await expect(part).toHaveCount(0);
        const removal = second.requests.find((request) => request.method === 'DELETE');
        assert.equal(removal.at, 'iarf/v1/admin/contacts/groups/11/sharing/34');
        assert.deepEqual(second.errors, []);
    } finally {
        await second.page.close();
    }
});

// The before and after values of one field in a change: the row under the field's name.
const changeValues = (item, field) =>
    item
        .getByRole('rowgroup')
        .filter({ has: item.page().getByRole('rowheader', { name: field }) })
        .getByRole('cell');

test('Admin > Contacts: changes to official records, older pages and undo', async () => {
    const { page, errors, requests } = await open({ at: '/network/admin/contacts' });
    try {
        const part = page.getByRole('region', { name: 'Changes to official records' });
        const lakeside = part.getByRole('listitem').filter({ hasText: 'Lakeside Fellowship' });
        await expect(
            lakeside.getByText(/Changed by Amara Osei, a steward, on .* · By an agent$/),
        ).toBeVisible();
        assert.deepEqual(await changeValues(lakeside, 'Email addresses').allInnerTexts(), [
            'office@lakeside.example',
            'hello@lakeside.example, office@lakeside.example',
        ]);
        assert.deepEqual(await changeValues(lakeside, 'Country').allInnerTexts(), [
            'United Kingdom',
            'Ireland',
        ]);

        const harbour = part.getByRole('listitem').filter({ hasText: 'Harbour Light Trust' });
        await expect(
            harbour.getByText(/^Outside any group · Changed by Ines Varga on /),
        ).toBeVisible();
        assert.deepEqual(await changeValues(harbour, 'Phone numbers').allInnerTexts(), [
            '+44 20 7946 0000 (Office)',
            'None',
        ]);
        await expect(harbour.getByText(/^Undone by Ines Varga on /)).toBeVisible();
        await expect(harbour.getByRole('button', { name: 'Undo' })).toHaveCount(0);

        await part.getByRole('button', { name: 'Show older changes' }).click();
        const jon = part.getByRole('listitem').filter({ hasText: 'Jon Hale' });
        await expect(jon.getByText('This put back an earlier change.')).toBeVisible();
        assert.deepEqual(await changeValues(jon, 'Details last checked').allInnerTexts(), [
            'None',
            'November 2026',
        ]);
        await expect(part.getByRole('button', { name: 'Show older changes' })).toHaveCount(0);
        const older = requests.filter((request) => request.at === 'iarf/v1/admin/contacts/history');
        assert.equal(older.length, 2);

        await lakeside.getByRole('button', { name: 'Undo' }).click();
        await expect(
            part.getByText('The change to Lakeside Fellowship was undone.'),
        ).toBeAttached();
        const undo = requests.find((request) => request.at.endsWith('/undo'));
        assert.equal(undo.at, 'iarf/v1/admin/contacts/history/42/undo');
        assert.equal(undo.method, 'POST');
        await expect(
            part
                .getByRole('listitem')
                .filter({ hasText: 'This put back an earlier change.' })
                .filter({ hasText: 'Lakeside Fellowship' }),
        ).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('undoing a change the record has moved on from says so', async () => {
    const { page, errors } = await open({ at: '/network/admin/contacts', undoConflict: true });
    try {
        const part = page.getByRole('region', { name: 'Changes to official records' });
        await part
            .getByRole('listitem')
            .filter({ hasText: 'Lakeside Fellowship' })
            .getByRole('button', { name: 'Undo' })
            .click();
        await expect(
            part.getByText(
                /^The record has changed since, so this change can no longer be undone\./,
            ),
        ).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('ending official status asks first, then sends the revision', async () => {
    const { page, errors, requests } = await open({ start: official() });
    try {
        await page.getByRole('button', { name: 'End official status' }).click();
        await page.getByRole('button', { name: 'Cancel' }).click();
        assert.equal(
            requests.filter((request) => request.method === 'DELETE').length,
            0,
            'nothing is sent before the confirmation',
        );
        await page.getByRole('button', { name: 'End official status' }).click();
        await page.getByRole('button', { name: 'Yes, end official status' }).click();
        await expect(page.getByRole('heading', { name: 'Make this group official' })).toBeVisible();
        const end = requests.find(
            (request) => request.method === 'DELETE' && request.at.endsWith('/official'),
        );
        assert.deepEqual(end.body, { expected_revision: 3 });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test(
    'review screenshots',
    { skip: !screensDir && 'set IARF_CONTACTS_SCREENS to save them' },
    async () => {
        await mkdir(screensDir, { recursive: true });
        for (const view of [
            { mode: 'light', device: 'desktop', width: 1280, height: 1400, dark: false },
            { mode: 'dark', device: 'desktop', width: 1280, height: 1400, dark: true },
            { mode: 'light', device: 'phone', width: 390, height: 844, dark: false },
            { mode: 'dark', device: 'phone', width: 390, height: 844, dark: true },
        ]) {
            const { page, errors } = await open({ ...view, start: official(), css: true });
            await page.waitForLoadState('networkidle');
            await page.waitForTimeout(250);
            await page.screenshot({
                path: path.join(screensDir, `official-${view.mode}-${view.device}.png`),
                fullPage: view.device === 'phone',
            });
            assert.deepEqual(errors, []);
            await page.close();
            const site = await open({ ...view, at: '/network/admin/contacts', css: true });
            await site.page.waitForLoadState('networkidle');
            await site.page.waitForTimeout(250);
            await site.page.screenshot({
                path: path.join(screensDir, `site-${view.mode}-${view.device}.png`),
                fullPage: true,
            });
            assert.deepEqual(site.errors, []);
            await site.page.close();
        }
    },
);
