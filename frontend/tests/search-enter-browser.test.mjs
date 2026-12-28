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

// Pressing Enter in the search palette did nothing (27 Nov 2026): it should open the
// first result, waiting for the search when results have not arrived yet.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let directory, server, browser, origin;
const entry = `
import { openSearchDialog } from './src/search/search-dialog';
window.addEventListener('iarf-app-navigate', (event) => window.fixture.navigations.push(event.detail.path));
document.getElementById('open').addEventListener('click', () => void openSearchDialog({}));
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-search-enter-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'search-enter-entry.ts',
            resolveDir: root,
            loader: 'ts',
        },
        bundle: true,
        format: 'esm',
        outdir: directory,
        entryNames: 'main',
        alias: { '@': path.join(root, 'src') },
        loader: { '.css': 'css' },
        logLevel: 'silent',
    });
    server = createServer(async (req, res) => {
        if (req.url === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
        } else if (req.url === '/main.css') {
            res.setHeader('Content-Type', 'text/css');
            res.end(await readFile(path.join(directory, 'main.css')).catch(() => ''));
        } else {
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><link rel="stylesheet" href="/main.css"></head><body><div id="iarf-network-app-root"></div><button id="open" type="button">Search</button><script>${wpI18nStubScript}window.IARF_Settings={root:location.origin+'/wp-json/',app_root:'/network'};window.fixture={navigations:[],searches:[]};</script><script type="module" src="/main.js"></script></body></html>`,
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

const provider = {
    key: 'groups',
    label: 'Groups',
    result_noun: 'group',
    icon: 'users',
    owner: 'network',
    contract_version: 1,
    order: 1,
    default_enabled: true,
    scope: 'global',
    cache: 'no-store',
    execution: 'local',
};
const result = (id, title) => ({
    id: `groups:${id}`,
    resource_id: String(id),
    provider: 'groups',
    provider_label: 'Groups',
    type: 'group',
    title,
    excerpt: '',
    url: `${origin}/network/groups/group-${id}`,
    image: null,
    image_srcset: '',
    image_width: 0,
    image_height: 0,
    image_alt: '',
    image_shape: 'square',
    meta: '',
    badges: [],
});
const reply = (term) => ({
    results: term ? [result(1, 'Youth Network'), result(2, 'Youth Council')] : [],
    meta: {
        contract_version: 2,
        request_id: 'fixture',
        scope: 'global',
        group_id: null,
        group_name: '',
        actor_class: 'approved_member',
        minimum_length: 3,
        per_provider: 6,
        providers: [provider],
        provider_status: term
            ? [{ key: 'groups', status: 'complete', count: 2, duration_ms: 1 }]
            : [],
    },
});

async function openPalette(hold) {
    const page = await browser.newPage();
    await page.route('**/wp-json/iarf/v1/search**', async (route) => {
        const term = new URL(route.request().url()).searchParams.get('term') ?? '';
        if (term) await page.evaluate((t) => window.fixture.searches.push(t), term);
        if (term && hold) await hold.promise;
        await route.fulfill({ json: reply(term) });
    });
    await page.goto(origin);
    await page.click('#open');
    const field = page
        .getByRole('searchbox')
        .or(page.locator('.iarf-network-search input'))
        .first();
    await expect(field).toBeVisible();
    return { page, field };
}

test('Enter opens the first result once results for the typed text are shown', async () => {
    const { page, field } = await openPalette();
    try {
        await field.fill('youth');
        await expect(page.getByRole('link', { name: /Youth Network/ })).toBeVisible();
        await field.press('Enter');
        await expect
            .poll(() => page.evaluate(() => window.fixture.navigations))
            .toEqual(['/network/groups/group-1']);
    } finally {
        await page.close();
    }
});

test('Enter before results arrive searches now and opens the first result on arrival', async () => {
    let release;
    const hold = { promise: new Promise((resolve) => (release = resolve)) };
    const { page, field } = await openPalette(hold);
    try {
        await field.pressSequentially('youth', { delay: 10 });
        await field.press('Enter');
        await expect
            .poll(() => page.evaluate(() => window.fixture.searches.length))
            .toBeGreaterThan(0);
        assert.deepEqual(await page.evaluate(() => window.fixture.navigations), []);
        release();
        await expect
            .poll(() => page.evaluate(() => window.fixture.navigations))
            .toEqual(['/network/groups/group-1']);
    } finally {
        await page.close();
    }
});

test('a focused result still opens itself, and typing again cancels a pending Enter', async () => {
    let release;
    const hold = { promise: new Promise((resolve) => (release = resolve)) };
    const { page, field } = await openPalette(hold);
    try {
        await field.fill('youth');
        await field.press('Enter');
        await field.press('Backspace');
        release();
        await expect(page.getByRole('link', { name: /Youth Network/ })).toBeVisible();
        assert.deepEqual(await page.evaluate(() => window.fixture.navigations), []);

        await field.press('ArrowDown');
        await expect(page.getByRole('link', { name: /Youth Network/ })).toBeFocused();
        await page.getByRole('link', { name: /Youth Council/ }).focus();
        await page.keyboard.press('Enter');
        await expect
            .poll(() => page.evaluate(() => window.fixture.navigations))
            .toEqual(['/network/groups/group-2']);
    } finally {
        await page.close();
    }
});
