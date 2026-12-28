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

// Admin > Contacts against fixtures shaped like ContactsSiteSettings in src/api/groupContacts.ts.
// Requests go through the real API client and are answered by Playwright.
// IARF_CONTACTS_SCREENS=<dir> also saves review screenshots, styled with the built CSS in dist/.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const screensDir = process.env.IARF_CONTACTS_SCREENS || '';
let directory, server, browser, origin, cssNames;

const entry = `
import React from 'react';import{createRoot}from'react-dom/client';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import{createMemoryRouter,RouterProvider}from'react-router';
import AdminContactsPage from './src/features/groups/contacts/AdminContactsPage';
const client=new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});
function Shell(){return <div className="iarf-app-content min-h-screen" data-iarf-appearance="v1"><AdminContactsPage/></div>}
const router=createMemoryRouter([{path:'/network/admin/contacts',element:<Shell/>},{path:'*',element:<p>Elsewhere</p>}],{initialEntries:['/network/admin/contacts']});
window.fixtureRouter=router;
createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><RouterProvider router={router}/></QueryClientProvider>);
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-admin-contacts-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'admin-contacts-entry.tsx',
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
            `<!doctype html><html lang="en-GB" data-iarf-mode="${mode}"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Admin contacts fixture</title>${css.map((name) => `<link rel="stylesheet" href="/css/${name}">`).join('')}<style>body{margin:0;background:var(--iarf-appearance-canvas,#fff)}</style></head><body class="iarf-app-page"><div id="root" class="iarf-app iarf-app--network iarf-network" data-iarf-app="network" data-iarf-product="network" data-iarf-product-kind="react" data-iarf-appearance="v1" data-iarf-mode="${mode}"></div><script>${wpI18nStubScript}window.IARF_Settings={user_id:1,root:'/wp-json/',app_root:'/network',nonce:'fixture'};</script><script type="module" src="/main.js"></script></body></html>`,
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

// An hour ahead, so the row shows an end that has not come yet.
const FULL_UNTIL = new Date(Date.now() + 3600e3).toISOString().replace(/\.\d+Z$/, 'Z');
const settings = (patch = {}) => ({
    revision: 4,
    available: true,
    schema_current: true,
    schema_missing: [],
    suppression: {
        enabled: true,
        available: true,
        key: 'derived',
        dedicated_key_rejected: false,
        kept_out: { site: 1, groups: 2 },
    },
    groups: [
        {
            id: 11,
            name: 'Riverside Dialogue Working Group',
            slug: 'riverside-dialogue',
            enabled: true,
            records: 42,
            trashed: 3,
            viewers: 12,
            levels: [
                { rank: 1, name: 'Restricted', records: 3 },
                { rank: 2, name: 'Confidential', records: 1 },
            ],
            general_records: 38,
            admins: [
                { id: 1, name: 'Ines Varga' },
                { id: 5, name: 'Kofi Brandt' },
            ],
            api_access: 'full',
            api_full_until: FULL_UNTIL,
            statement_required: true,
        },
        {
            id: 12,
            name: 'Advocacy',
            slug: 'advocacy',
            enabled: true,
            records: 0,
            trashed: 0,
            viewers: 1,
            levels: [],
            general_records: 0,
            admins: [{ id: 1, name: 'Ines Varga' }],
            api_access: 'read_write',
            api_full_until: null,
            statement_required: false,
        },
        {
            id: 13,
            name: 'Old Working Group',
            slug: 'old-working-group',
            enabled: false,
            records: 1,
            trashed: 0,
            viewers: 0,
            levels: [],
            general_records: 1,
            admins: [],
            api_access: 'off',
            api_full_until: null,
            statement_required: false,
        },
    ],
    totals: { groups_enabled: 2, records: 43, trashed: 3 },
    updated_by: { id: 1, name: 'Ines Varga' },
    updated_at: '2026-12-03T09:30:00Z',
    ...patch,
});

async function open({
    scenario = '',
    start = settings(),
    width = 1280,
    height = 900,
    dark = false,
    css = false,
} = {}) {
    const page = await browser.newPage({ viewport: { width, height }, locale: 'en-GB' });
    const errors = [];
    const requests = [];
    page.on('pageerror', (error) => errors.push(error.message));
    let current = start;
    await page.route('**/wp-json/**', async (route) => {
        const request = route.request();
        const url = new URL(request.url());
        const at = url.pathname.replace(/^\/wp-json\//, '');
        const method = request.method();
        const body = request.postData() ? JSON.parse(request.postData()) : null;
        requests.push({ method, at, url: request.url(), body });
        const json = (data, status = 200) =>
            route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(data) });
        if (at !== 'iarf/v1/admin/contacts/settings')
            return json(
                { code: 'rest_no_route', message: 'No route.', data: { status: 404 } },
                404,
            );
        if (scenario === 'forbidden')
            return json(
                {
                    code: 'contacts_admin_forbidden',
                    message:
                        'Only site administrators can see or change the contacts settings of the site.',
                    data: { status: 403 },
                },
                403,
            );
        if (method === 'GET') return json(current);
        if (method === 'PATCH') {
            if (scenario === 'conflict')
                return json(
                    {
                        code: 'contacts_conflict',
                        message: 'Someone else changed this in the meantime.',
                        data: { status: 409, current_revision: 5 },
                    },
                    409,
                );
            current = {
                ...current,
                revision: current.revision + 1,
                available: body.available ?? current.available,
                suppression: {
                    ...current.suppression,
                    enabled: body.suppression ?? current.suppression.enabled,
                    available:
                        (body.suppression ?? current.suppression.enabled) &&
                        current.suppression.key !== 'missing',
                },
            };
            return json(current);
        }
        return json({ code: 'rest_no_route', message: 'No route.', data: { status: 404 } }, 404);
    });
    await page.goto(`${origin}/?mode=${dark ? 'dark' : 'light'}&css=${css ? 1 : 0}`);
    return { page, errors, requests };
}

test('the page shows the switches, usage and key status', async () => {
    const { page, errors } = await open();
    try {
        await expect(page.getByRole('heading', { name: 'Contacts', level: 1 })).toBeVisible();
        const offer = page.getByRole('group', { name: 'Offer contacts to groups' });
        await expect(offer.getByRole('radio', { name: /^On/ })).toBeChecked();
        await expect(
            page.getByText('2 groups have turned contacts on.', { exact: false }),
        ).toBeVisible();
        await expect(
            page.getByText('hold 43 records, and 3 in the trash', { exact: false }),
        ).toBeVisible();
        const link = page.getByRole('link', { name: 'Riverside Dialogue Working Group' });
        await expect(link).toHaveAttribute(
            'href',
            '/network/groups/riverside-dialogue/address-book',
        );
        await expect(page.getByText('contacts turned off, records kept')).toBeVisible();
        await expect(
            page.getByText('derived from the site’s security salts', { exact: false }),
        ).toBeVisible();
        await expect(
            page.getByText('3 addresses are kept out: 1 from every group, 2 from a single group.'),
        ).toBeVisible();
        await expect(
            page.getByText('Last changed here by Ines Varga on', { exact: false }),
        ).toBeVisible();
        await expect(page.getByRole('button', { name: 'Save settings' })).toBeDisabled();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('each group row says who can open contacts, records by level, agents and the statement', async () => {
    const { page, errors } = await open();
    try {
        const row = page.getByRole('listitem').filter({
            has: page.getByRole('link', { name: 'Riverside Dialogue Working Group' }),
        });
        await expect(row.getByText('12 members can open contacts', { exact: true })).toBeVisible();
        await expect(
            row.getByText('38 General, 3 Restricted, 1 Confidential', { exact: true }),
        ).toBeVisible();
        await expect(
            row.getByText(/^Agents: Everything the member may do, until .+\d/),
        ).toBeVisible();
        await expect(row.getByText('Statement required', { exact: true })).toBeVisible();
        await expect(
            row.getByText('Admins: Ines Varga and Kofi Brandt', { exact: true }),
        ).toBeVisible();
        const quiet = page.getByRole('listitem').filter({
            has: page.getByRole('link', { name: 'Advocacy' }),
        });
        await expect(quiet.getByText('1 member can open contacts', { exact: true })).toBeVisible();
        await expect(quiet.getByText('Agents: Add and edit', { exact: true })).toBeVisible();
        await expect(quiet.getByText('Statement required')).toHaveCount(0);
        await expect(quiet.getByText(/General,/)).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

// As the server answers while the contacts tables lack what this version needs.
const outdated = () => {
    const current = settings();
    return {
        ...current,
        schema_current: false,
        schema_missing: ['wp_iarf_contact_labels.rank', 'wp_iarf_contact_acknowledgements'],
        // Only what the server still sends without the figures.
        groups: current.groups.map(({ id, name, slug, enabled, records, trashed, admins }) => ({
            id,
            name,
            slug,
            enabled,
            records,
            trashed,
            admins,
        })),
    };
};

test('tables that are not up to date: a warning above the groups, and rows without figures', async () => {
    const { page, errors } = await open({ start: outdated() });
    try {
        const notice = page.getByText(
            'The contacts tables are not up to date, so groups’ contacts are switched off until they are. Missing: wp_iarf_contact_labels.rank and wp_iarf_contact_acknowledgements.',
            { exact: true },
        );
        await expect(notice).toBeVisible();
        const row = page.getByRole('listitem').filter({
            has: page.getByRole('link', { name: 'Riverside Dialogue Working Group' }),
        });
        await expect(row.getByText('42 records', { exact: false })).toBeVisible();
        await expect(
            row.getByText('Admins: Ines Varga and Kofi Brandt', { exact: true }),
        ).toBeVisible();
        await expect(row.getByText(/can open contacts/)).toHaveCount(0);
        await expect(row.getByText(/^Agents:/)).toHaveCount(0);
        await expect(row.getByText('Statement required')).toHaveCount(0);
        await expect(row.getByText(/General,/)).toHaveCount(0);
        // The notice sits above the groups.
        const noticeBox = await notice.boundingBox();
        const rowBox = await row.boundingBox();
        assert.ok(noticeBox && rowBox && noticeBox.y < rowBox.y);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }

    const current = await open();
    try {
        await expect(current.page.getByText('12 members can open contacts')).toBeVisible();
        await expect(current.page.getByText(/contacts tables are not up to date/)).toHaveCount(0);
        assert.deepEqual(current.errors, []);
    } finally {
        await current.page.close();
    }
});

test('saving sends only the changed switch with the revision', async () => {
    const { page, errors, requests } = await open();
    try {
        await page
            .getByRole('group', { name: 'Offer contacts to groups' })
            .getByRole('radio', { name: /^Off/ })
            .check();
        await page.getByRole('button', { name: 'Save settings' }).click();
        await expect(page.getByText('Settings saved.')).toBeVisible();
        const patch = requests.find((request) => request.method === 'PATCH');
        assert.deepEqual(patch.body, { available: false, expected_revision: 4 });
        await expect(
            page
                .getByRole('group', { name: 'Offer contacts to groups' })
                .getByRole('radio', { name: /^Off/ }),
        ).toBeChecked();
        await expect(page.getByRole('button', { name: 'Save settings' })).toBeDisabled();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('undo puts the switches back without saving', async () => {
    const { page, requests } = await open();
    try {
        await page
            .getByRole('group', { name: 'Keep them out' })
            .getByRole('radio', { name: /^Off/ })
            .check();
        await page.getByRole('button', { name: 'Undo changes' }).click();
        await expect(
            page.getByRole('group', { name: 'Keep them out' }).getByRole('radio', { name: /^On/ }),
        ).toBeChecked();
        assert.equal(requests.filter((request) => request.method === 'PATCH').length, 0);
    } finally {
        await page.close();
    }
});

test('a conflict says another administrator changed the settings', async () => {
    const { page, errors } = await open({ scenario: 'conflict' });
    try {
        await page
            .getByRole('group', { name: 'Keep them out' })
            .getByRole('radio', { name: /^Off/ })
            .check();
        await page.getByRole('button', { name: 'Save settings' }).click();
        await expect(
            page
                .getByRole('alert')
                .filter({ hasText: 'Another administrator changed these settings' }),
        ).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a missing key and a rejected constant are both shown', async () => {
    const start = settings({
        groups: [],
        totals: { groups_enabled: 0, records: 0, trashed: 0 },
        updated_by: null,
        updated_at: null,
        suppression: {
            enabled: true,
            available: false,
            key: 'missing',
            dedicated_key_rejected: true,
            kept_out: { site: 0, groups: 0 },
        },
    });
    const { page, errors } = await open({ start });
    try {
        await expect(page.getByText('No group has turned contacts on yet.')).toBeVisible();
        await expect(
            page.getByText('There is no key, so nobody can be kept out.', { exact: false }),
        ).toBeVisible();
        await expect(
            page.getByText(
                'IARF_GROUP_CONTACTS_HMAC_KEY is defined but shorter than 32 characters',
                { exact: false },
            ),
        ).toBeVisible();
        await expect(page.getByText('No address is kept out yet.')).toBeVisible();
        await expect(page.getByText('Last changed here by', { exact: false })).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a refusal is shown instead of the form', async () => {
    const { page, errors } = await open({ scenario: 'forbidden' });
    try {
        await expect(
            page.getByText('Only site administrators can see or change', { exact: false }),
        ).toBeVisible();
        await expect(page.getByRole('button', { name: 'Save settings' })).toHaveCount(0);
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
        // Named <screen>-<light|dark>-<desktop|phone>.png, like the Contacts tab's screens.
        for (const view of [
            { mode: 'light', device: 'desktop', width: 1280, height: 1000, dark: false },
            { mode: 'dark', device: 'desktop', width: 1280, height: 1000, dark: true },
            { mode: 'light', device: 'phone', width: 390, height: 844, dark: false },
            { mode: 'dark', device: 'phone', width: 390, height: 844, dark: true },
        ]) {
            const { page, errors } = await open({ ...view, css: true });
            await page.waitForLoadState('networkidle');
            await page
                .getByRole('link', { name: 'Riverside Dialogue Working Group' })
                .evaluate((element) => element.scrollIntoView({ block: 'start' }));
            await page.waitForTimeout(250);
            await page.screenshot({
                path: path.join(screensDir, `admin-rows-${view.mode}-${view.device}.png`),
                fullPage: false,
            });
            assert.deepEqual(errors, []);
            await page.close();
        }
        for (const view of [
            { mode: 'light', width: 1280, height: 1000, dark: false },
            { mode: 'dark', width: 1280, height: 1000, dark: true },
        ]) {
            const { page, errors } = await open({ ...view, start: outdated(), css: true });
            await page.waitForLoadState('networkidle');
            await page
                .getByText(/contacts tables are not up to date/)
                .evaluate((element) => element.scrollIntoView({ block: 'center' }));
            await page.waitForTimeout(250);
            await page.screenshot({
                path: path.join(screensDir, `admin-schema-${view.mode}-desktop.png`),
                fullPage: false,
            });
            assert.deepEqual(errors, []);
            await page.close();
        }
    },
);
