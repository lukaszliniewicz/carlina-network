import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium, firefox } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const FAKE_FEED_URL = 'https://example.test/feeds/fake-token-123/basic.ics';
let directory, server, origin;

const calendarPayload = () => {
    const now = new Date().toISOString();
    return {
        items: [],
        meta: {
            from: now,
            to: now,
            timezone: 'UTC',
            preferences: {
                schema_version: 1,
                revision: 7,
                timezone: 'UTC',
                conflict_warnings: false,
                reminder_defaults: { lead_minutes: 15, channels: ['in_app'] },
                default_view_id: '',
                views: [],
                updated_at: now,
            },
            counts: {
                total: 0,
                group_event: 0,
                meeting: 0,
                course: 0,
                task: 0,
                saved: 0,
            },
            saved_event_ids: [],
            deduplication: 'calendar_event_id_or_source_reference',
            conflicts: { items: 0, pairs: 0, all_day_excluded: true },
            notification_deduplication: 'canonical_source_start_lead_channel',
        },
    };
};

const feedPayload = () => ({
    active: true,
    feed_url: FAKE_FEED_URL,
    webcal_url: FAKE_FEED_URL.replace('https://', 'webcal://'),
    created_at: new Date().toISOString(),
});

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-calendar-sync-'));
    await build({
        stdin: {
            contents: `
        import React from 'react';
        import {createRoot} from 'react-dom/client';
        import {MemoryRouter, useLocation, useNavigate} from 'react-router';
        import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
        import PersonalCalendar from './src/features/calendar/pages/PersonalCalendar.tsx';
        const params = new URLSearchParams(location.search);
        const scenario = params.get('scenario') || 'sync-direct';
        const entries = {
          'sync-direct': ['/members/test-user/calendar?sync=1&foo=bar#section'],
          manual: ['/members/test-user/calendar?foo=bar'],
          'sync-zero': ['/members/test-user/calendar?sync=0&foo=bar'],
          nav: ['/members/test-user/calendar?foo=bar#section'],
        };
        function LocationProbe() {
          const location = useLocation();
          return <div data-testid="location" data-search={location.search} data-hash={location.hash} />;
        }
        function GoSync() {
          const location = useLocation();
          const navigate = useNavigate();
          return (
            <button
              data-testid="go-sync"
              type="button"
              onClick={() => {
                const next = new URLSearchParams(location.search);
                next.set('sync', '1');
                navigate({ search: next.toString() ? \`?\${next.toString()}\` : '', hash: location.hash }, { replace: false });
              }}
            >
              Go sync
            </button>
          );
        }
        function App() {
          const [client] = React.useState(() => new QueryClient({ defaultOptions: { queries: { retry: false } } }));
          return (
            <MemoryRouter initialEntries={entries[scenario] || entries['sync-direct']}>
              <QueryClientProvider client={client}>
                <LocationProbe />
                <GoSync />
                <PersonalCalendar />
              </QueryClientProvider>
            </MemoryRouter>
          );
        }
        createRoot(document.getElementById('root')).render(<App />);
      `,
            resolveDir: root,
            sourcefile: 'calendar-sync-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        loader: { '.css': 'empty' },
        logLevel: 'silent',
    });
    server = createServer(async (req, res) => {
        try {
            const pathname = new URL(req.url, 'http://localhost').pathname;
            if (pathname === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><main style="max-width:1000px;margin:auto;padding:16px"><div id="root"></div></main><script>${wpI18nStubScript}window.IARF_Settings={nonce:'fixture',user_id:1,user_slug:'test-user',app_root:'/network',base_path:'/',root:location.origin+'/wp-json/',approval_status:'approved'};</script><script type="module" src="/main.js"></script></body></html>`,
            );
        } catch (error) {
            res.statusCode = 500;
            res.end(String(error));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
});
after(async () => {
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});

async function fixture(browser, { scenario = 'sync-direct' } = {}) {
    const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
    const page = await context.newPage();
    const errors = [];
    const requests = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.route('**/*', async (route) => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname === '/main.js' || url.pathname === '/') return route.continue();
        if (!url.pathname.startsWith('/wp-json/')) return route.continue();
        const method = route.request().method();
        requests.push({ method, pathname: url.pathname, search: url.search });
        if (url.pathname === '/wp-json/iarf/v1/members/me/calendar/feed') {
            if (method === 'GET') return route.fulfill({ json: feedPayload() });
            return route.fulfill({ status: 500, json: { message: 'writes are disabled.' } });
        }
        if (url.pathname === '/wp-json/iarf/v1/members/me/calendar') {
            if (method === 'GET') return route.fulfill({ json: calendarPayload() });
            return route.fulfill({ status: 500, json: { message: 'writes are disabled.' } });
        }
        if (url.pathname.startsWith('/wp-json/iarf/v1/members/me/calendar/')) {
            return route.fulfill({ status: 500, json: { message: 'writes are disabled.' } });
        }
        if (method === 'GET') return route.fulfill({ json: {} });
        return route.fulfill({ status: 500, json: { message: 'writes are disabled.' } });
    });
    await page.goto(`${origin}/?scenario=${scenario}`, { waitUntil: 'domcontentloaded' });
    return { context, page, errors, requests };
}

const probe = (page) =>
    page.evaluate(() => {
        const el = document.querySelector('[data-testid="location"]');
        return { search: el?.getAttribute('data-search'), hash: el?.getAttribute('data-hash') };
    });

const writes = (requests) =>
    requests.filter(
        (entry) =>
            entry.method !== 'GET' ||
            entry.pathname === '/wp-json/iarf/v1/members/me/calendar/export',
    );

for (const [name, engine] of Object.entries({ chromium, firefox })) {
    test(`${name}: direct ?sync=1 opens Sync tab over GETs only; close clears sync and keeps query plus hash`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const { context, page, errors, requests } = await fixture(browser, {
                scenario: 'sync-direct',
            });
            await page.getByRole('heading', { name: 'Calendar', exact: true }).waitFor();
            const dialog = page.getByRole('dialog', { name: 'Export & sync' });
            await dialog.waitFor();
            const syncTab = dialog.getByRole('tab', { name: 'Sync all' });
            assert.equal(await syncTab.getAttribute('aria-selected'), 'true');
            await dialog.locator('#personal-calendar-feed-url').waitFor();
            assert.equal(
                await dialog.locator('#personal-calendar-feed-url').inputValue(),
                FAKE_FEED_URL,
            );
            assert.ok(
                requests.some(
                    (entry) =>
                        entry.method === 'GET' &&
                        entry.pathname === '/wp-json/iarf/v1/members/me/calendar/feed',
                ),
                'opening sync must load the feed over GET',
            );
            assert.deepEqual(
                writes(requests),
                [],
                'opening sync must not create, revoke, or export',
            );
            await dialog.getByRole('button', { name: 'Close calendar export' }).click();
            await dialog.waitFor({ state: 'hidden' });
            assert.deepEqual(await probe(page), { search: '?foo=bar', hash: '#section' });
            await page.waitForTimeout(500);
            assert.equal(await page.getByRole('dialog', { name: 'Export & sync' }).count(), 0);
            assert.deepEqual(writes(requests), [], 'closing sync must not write');
            assert.deepEqual(errors, []);
            await context.close();
        } finally {
            await browser.close();
        }
    });

    test(`${name}: manual export still opens; ?sync=0 stays closed; in-mounted navigation to ?sync=1 opens`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const manual = await fixture(browser, { scenario: 'manual' });
            await manual.page.getByRole('heading', { name: 'Calendar', exact: true }).waitFor();
            assert.equal(
                await manual.page.getByRole('dialog', { name: 'Export & sync' }).count(),
                0,
            );
            await manual.page.getByRole('button', { name: 'Export & sync' }).click();
            const manualDialog = manual.page.getByRole('dialog', { name: 'Export & sync' });
            await manualDialog.waitFor();
            assert.equal(
                await manualDialog.locator('#personal-calendar-feed-url').inputValue(),
                FAKE_FEED_URL,
            );
            await manualDialog.getByRole('button', { name: 'Close calendar export' }).click();
            await manualDialog.waitFor({ state: 'hidden' });
            assert.deepEqual(await probe(manual.page), { search: '?foo=bar', hash: '' });
            assert.deepEqual(writes(manual.requests), []);
            assert.deepEqual(manual.errors, []);
            await manual.context.close();

            const zero = await fixture(browser, { scenario: 'sync-zero' });
            await zero.page.getByRole('heading', { name: 'Calendar', exact: true }).waitFor();
            await zero.page.waitForTimeout(500);
            assert.equal(
                await zero.page.getByRole('dialog', { name: 'Export & sync' }).count(),
                0,
                '?sync=0 must not auto-open',
            );
            assert.deepEqual(zero.errors, []);
            await zero.context.close();

            const nav = await fixture(browser, { scenario: 'nav' });
            await nav.page.getByRole('heading', { name: 'Calendar', exact: true }).waitFor();
            assert.equal(await nav.page.getByRole('dialog', { name: 'Export & sync' }).count(), 0);
            await nav.page.getByTestId('go-sync').click();
            const navDialog = nav.page.getByRole('dialog', { name: 'Export & sync' });
            await navDialog.waitFor();
            assert.equal(
                await navDialog.locator('#personal-calendar-feed-url').inputValue(),
                FAKE_FEED_URL,
            );
            assert.deepEqual(await probe(nav.page), {
                search: '?foo=bar&sync=1',
                hash: '#section',
            });
            assert.deepEqual(writes(nav.requests), []);
            assert.deepEqual(nav.errors, []);
            await nav.context.close();
        } finally {
            await browser.close();
        }
    });
}
