import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { expect } from '@playwright/test';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The Groups directory once showed the full-page loader for every keystroke,
// which unmounted the search field after the first letter (24 Nov 2026).

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let directory, server, browser, origin;
const entry = `
import React from 'react';import{createRoot}from'react-dom/client';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import{BrowserRouter}from'react-router';
import GroupsList from './src/features/groups/pages/GroupsList';
import{RouteLoadingSessionProvider}from'./src/shared/components/RouteLoadingSessionProvider';
const client=new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});
createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><BrowserRouter><RouteLoadingSessionProvider><GroupsList/></RouteLoadingSessionProvider></BrowserRouter></QueryClientProvider>);
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-groups-search-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'groups-search-entry.tsx',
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
        plugins: [
            {
                name: 'groups-search-boundaries',
                setup(b) {
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, () => ({
                        contents: `const notice=(level,message)=>window.fixture.notices.push({level,message});export const toast={error:m=>notice('error',m),success:m=>notice('success',m),warning:m=>notice('warning',m),info:m=>notice('info',m)};export const confirmDialog=async()=>false;export const promptDialog=async()=>null;`,
                        loader: 'js',
                    }));
                },
            },
        ],
    });
    server = createServer(async (req, res) => {
        if (req.url === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
        } else {
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Groups search fixture</title></head><body class="iarf-app-page"><main id="root" class="iarf-network iarf-app iarf-app--network" data-iarf-app="network"></main><script>${wpI18nStubScript}window.IARF_Settings={user_id:7,root:'/wp-json/',app_root:'/network',...window.fixtureSettings};window.fixture={notices:[]};</script><script type="module" src="/main.js"></script></body></html>`,
            );
        }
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

const group = (id, name) => ({
    id,
    name,
    slug: `group-${id}`,
    status: 'public',
    description: { rendered: '<p>A fixture group.</p>' },
    avatar_urls: { full: '', thumb: '' },
    user_status: { is_member: false, is_pending: false },
    total_member_count: 3,
    date_created: '2026-10-01T12:00:00',
});
const groups = [
    group(1, 'Interfaith Youth'),
    group(2, 'Chapter Leaders'),
    group(3, 'International Council'),
];
const matching = (search) =>
    groups.filter((item) => item.name.toLowerCase().includes(search.toLowerCase()));

function deferred() {
    let resolve;
    const promise = new Promise((done) => {
        resolve = done;
    });
    return { promise, resolve };
}

/** Open the directory; `respond` answers each groups request and may hold it. */
async function openDirectory(respond, { query = '', settings = {}, ...device } = {}) {
    const page = await browser.newPage(device);
    await page.addInitScript((extra) => {
        window.fixtureSettings = extra;
    }, settings);
    const searches = [];
    await page.route('**/wp-json/**', async (route) => {
        const url = new URL(route.request().url());
        if (url.pathname !== '/wp-json/buddypress/v1/groups') {
            return route.fulfill({ status: 404, json: { code: 'rest_no_route' } });
        }
        const search = url.searchParams.get('search') ?? '';
        if (search) searches.push(search);
        // A superseded search is aborted by the app, so its late answer may be refused.
        await respond(route, search).catch(() => {});
    });
    await page.goto(origin + query);
    await expect(page.getByText('Chapter Leaders').first()).toBeVisible();
    return { page, searches, field: page.getByPlaceholder('Search groups...') };
}

test('typing a groups search keeps the field focused and filled while results load', async () => {
    const held = [];
    const { page, searches, field } = await openDirectory(async (route, search) => {
        if (search) {
            const gate = deferred();
            held.push(gate);
            await gate.promise;
        }
        await route.fulfill({ json: matching(search) });
    });
    try {
        await field.click();
        await field.pressSequentially('Inter', { delay: 40 });
        await expect.poll(() => searches.at(-1)).toBe('Inter');

        // The request is still pending: the field and the previous results stay.
        await expect(field).toBeFocused();
        await expect(field).toHaveValue('Inter');
        await expect(page.getByText('Chapter Leaders').first()).toBeVisible();
        await expect(page.locator('[aria-busy="true"]')).toHaveCount(1);

        await field.pressSequentially('national', { delay: 40 });
        await expect.poll(() => searches.at(-1)).toBe('International');
        await expect(field).toBeFocused();
        await expect(field).toHaveValue('International');

        for (const gate of held) gate.resolve();
        await expect(page.getByText('Chapter Leaders')).toHaveCount(0);
        await expect(page.getByText('Interfaith Youth')).toHaveCount(0);
        await expect(page.getByText('International Council').first()).toBeVisible();
        await expect(page.locator('[aria-busy="true"]')).toHaveCount(0);
        await expect(field).toBeFocused();
        await expect(field).toHaveValue('International');

        // Requests follow pauses in typing, not letters.
        assert.ok(
            searches.length <= 4,
            `expected a request per pause, got ${JSON.stringify(searches)}`,
        );
        assert.ok(searches.every((search) => 'International'.startsWith(search)));
    } finally {
        await page.close();
    }
});

test('a failed groups search keeps the field and can be retried', async () => {
    let failing = true;
    const { page, field } = await openDirectory(async (route, search) => {
        if (search && failing) {
            await route.fulfill({
                status: 500,
                json: { code: 'fixture_failure', message: 'Search is unavailable.' },
            });
            return;
        }
        await route.fulfill({ json: matching(search) });
    });
    try {
        await field.click();
        await field.pressSequentially('Council', { delay: 40 });
        await expect(page.getByRole('alert')).toContainText('Search is unavailable.');
        await expect(field).toBeFocused();
        await expect(field).toHaveValue('Council');

        failing = false;
        await page.getByRole('button', { name: 'Try again' }).click();
        await expect(page.getByRole('alert')).toHaveCount(0);
        await expect(page.getByText('International Council').first()).toBeVisible();
        await expect(page.getByText('Chapter Leaders')).toHaveCount(0);
        await expect(field).toHaveValue('Council');
    } finally {
        await page.close();
    }
});

test('a search with no groups says so, says how to widen it and can be cleared', async () => {
    const { page, field } = await openDirectory(async (route, search) => {
        await route.fulfill({ json: matching(search) });
    });
    try {
        await field.click();
        await field.pressSequentially('zzz', { delay: 40 });
        const status = page.getByRole('status');
        await expect(status).toContainText('No groups match “zzz”.');
        await expect(status).toContainText('Try fewer or shorter words');
        // One message, outside the card grid, for either view.
        await expect(page.locator('.grid')).toHaveCount(0);

        await status.getByRole('button', { name: 'Clear search' }).click();
        await expect(field).toHaveValue('');
        await expect(page.getByText('Chapter Leaders').first()).toBeVisible();
    } finally {
        await page.close();
    }
});

test('a long parent group name stays on one line inside its chip', async () => {
    const parentName = 'International Association for Religious Freedom council of member groups';
    const { page } = await openDirectory(async (route, search) => {
        const rows = matching(search).map((item) =>
            item.id === 1
                ? { ...item, parent_groups: [{ id: 9, name: parentName, slug: 'council' }] }
                : item,
        );
        await route.fulfill({ json: rows });
    });
    try {
        await page.setViewportSize({ width: 390, height: 844 });
        const chip = page.getByTitle(`Parent group: ${parentName}`).first();
        await expect(chip).toBeVisible();
        const fits = await chip.evaluate((node) => {
            const chipBox = node.getBoundingClientRect();
            const holder = node.parentElement.getBoundingClientRect();
            return {
                oneLine: chipBox.height < 40,
                inside: chipBox.left >= holder.left - 1 && chipBox.right <= holder.right + 1,
            };
        });
        assert.deepEqual(fits, { oneLine: true, inside: true });
    } finally {
        await page.close();
    }
});

test('your own groups come first when you have any, and the address keeps the other choice', async () => {
    const asked = [];
    const answer = async (route) => {
        const params = new URL(route.request().url()).searchParams;
        asked.push(params.get('user_id'));
        await route.fulfill({ json: params.get('user_id') ? [groups[1]] : groups });
    };
    const settings = { initial_groups: [{ id: 2 }] };
    const { page } = await openDirectory(answer, { settings });
    try {
        await expect(page.getByRole('button', { name: 'My groups' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
        await expect(page.getByText('Interfaith Youth')).toHaveCount(0);
        await page.getByRole('button', { name: 'All groups' }).click();
        await expect(page.getByText('Interfaith Youth').first()).toBeVisible();
        assert.deepEqual(asked, ['7', null]);
        assert.equal(new URL(page.url()).searchParams.get('show'), 'all');
        await page.reload();
        await expect(page.getByText('Interfaith Youth').first()).toBeVisible();
    } finally {
        await page.close();
    }
});

test('a search that finds nothing among your groups offers all of them', async () => {
    const answer = async (route, search) => {
        const mine = new URL(route.request().url()).searchParams.get('user_id');
        const rows = matching(search);
        await route.fulfill({ json: mine ? rows.filter(({ id }) => id === 2) : rows });
    };
    const { page, field } = await openDirectory(answer, {
        settings: { initial_groups: [{ id: 2 }] },
    });
    try {
        await field.fill('Youth');
        await page.getByRole('button', { name: 'Search all groups' }).click();
        await expect(page.getByText('Interfaith Youth').first()).toBeVisible();
        await expect(field).toHaveValue('Youth');
    } finally {
        await page.close();
    }
});

test('more groups than one page holds can all be reached', async () => {
    const pages = [];
    const { page } = await openDirectory(async (route) => {
        const number = Number(new URL(route.request().url()).searchParams.get('page'));
        pages.push(number);
        await route.fulfill({
            headers: { 'X-WP-TotalPages': '2' },
            json: number === 1 ? groups.slice(0, 2) : groups.slice(2),
        });
    });
    try {
        await page.getByRole('button', { name: 'Load More' }).click();
        await expect(page.getByText('International Council').first()).toBeVisible();
        await expect(page.getByText('Chapter Leaders').first()).toBeVisible();
        await expect(page.getByRole('button', { name: 'Load More' })).toHaveCount(0);
        assert.deepEqual(pages, [1, 2]);
    } finally {
        await page.close();
    }
});

test('a phone starts with the short list, and joining happens in the row', async () => {
    let joined = false;
    const { page } = await openDirectory(
        async (route) => {
            await route.fulfill({
                json: groups.map((item) =>
                    item.id === 2 ? { ...item, user_status: { is_member: joined } } : item,
                ),
            });
        },
        { viewport: { width: 390, height: 844 } },
    );
    try {
        await expect(page.getByRole('button', { name: 'List View' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
        await page.route('**/groups/2/members?*', async (route) => {
            joined = true;
            await route.fulfill({ json: {} });
        });
        await expect(page.getByRole('button', { name: 'Join Group' })).toHaveCount(3);
        await page.getByRole('button', { name: 'Join Group' }).nth(1).click();
        await expect(page.getByRole('button', { name: 'Join Group' })).toHaveCount(2);
        // Not only while the button says "Joining...".
        await expect(page.getByRole('button', { name: 'Joining...' })).toHaveCount(0);
        assert.equal(joined, true);
        assert.deepEqual(await page.evaluate(() => window.fixture.notices), []);
    } finally {
        await page.close();
    }
});
