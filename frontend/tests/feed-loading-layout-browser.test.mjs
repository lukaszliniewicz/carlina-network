import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { chromium } from 'playwright';
import { collectStaticAssets } from '../scripts/bundle-report.mjs';

const dist = process.env.IARF_BUILD_DIR || path.resolve(import.meta.dirname, '../dist');
const avatar =
    'data:image/svg+xml,' +
    encodeURIComponent(
        '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"><rect width="64" height="64" fill="#ddd"/></svg>',
    );
const group = {
    id: 10,
    slug: 'fixture-group',
    name: 'Fixture group',
    status: 'public',
    description: { rendered: '<p>Neutral fixture group.</p>' },
    avatar_urls: { full: avatar, thumb: avatar },
    user_status: { is_member: true, is_admin: false, is_mod: false },
    total_member_count: 1,
    nav_items: [],
};
const activity = (id, text) => ({
    id,
    user_id: 7,
    type: 'activity_update',
    component: 'activity',
    user_name: 'Fixture member',
    name: 'Fixture member',
    user_avatar: { full: avatar, thumb: avatar },
    content: { rendered: `<p>${text}</p>` },
    action: '',
    date: '2026-10-01T12:00:00',
    comments: [],
    comment_count: 0,
    iarf_activity_tags: [],
    attachments: [],
    can_delete: false,
    can_edit: false,
});
const pinned = activity(9001, 'Pinned fixture post');
const regular = activity(9002, 'Regular fixture post');
const settings = {
    root: '/wp-json/',
    rest_url: '/wp-json/',
    base_path: '/',
    app_root: '/network',
    user_id: 7,
    user_slug: 'fixture',
    user_name: 'Fixture member',
    user_avatar: avatar,
    approval_status: 'approved',
    is_site_admin: false,
    locale: 'en',
    initial_groups: [],
    capabilities: { actions: {} },
};
let browser, server, origin, current;
const violations = [];

function deferred() {
    let resolve;
    const promise = new Promise((done) => {
        resolve = done;
    });
    return { promise, resolve };
}

before(async () => {
    const manifest = JSON.parse(await readFile(path.join(dist, '.vite/manifest.json'), 'utf8'));
    const styles = collectStaticAssets(manifest, 'index.html').css;
    server = createServer(async (request, response) => {
        try {
            const url = new URL(request.url, 'http://fixture');
            response.setHeader(
                'Content-Security-Policy',
                "default-src 'self' data: blob:; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; connect-src 'self'; frame-src 'none'",
            );
            if (url.pathname.startsWith('/assets/')) {
                const filename = path.basename(url.pathname);
                response.setHeader(
                    'Content-Type',
                    filename.endsWith('.css')
                        ? 'text/css'
                        : filename.endsWith('.js')
                          ? 'text/javascript'
                          : 'application/octet-stream',
                );
                response.end(await readFile(path.join(dist, 'assets', filename)));
                return;
            }
            if (url.pathname.startsWith('/wp-json/')) {
                response.setHeader('Content-Type', 'application/json');
                if (request.method === 'POST' && url.pathname.endsWith('/analytics/visit')) {
                    response.end('{"success":true}');
                    return;
                }
                if (request.method !== 'GET') {
                    violations.push(`${request.method} ${url.pathname}`);
                    response.writeHead(405).end('{}');
                    return;
                }
                let data = [];
                if (url.pathname === '/wp-json/iarf/v1/activity/pinned') {
                    const scenario = current;
                    await scenario.pin.promise;
                    data = pinned;
                } else if (url.pathname === '/wp-json/buddypress/v1/activity') {
                    const scenario = current;
                    scenario.feedRequested = true;
                    await scenario.feed.promise;
                    data = scenario.empty ? [] : [regular];
                    response.setHeader('X-WP-TotalPages', '1');
                } else if (url.pathname === '/wp-json/buddypress/v1/groups') data = [group];
                else if (url.pathname.endsWith('/settings'))
                    data = { themes: [], global_themes: [] };
                else if (url.pathname.endsWith('/unread-count')) data = { count: 0 };
                else if (url.pathname.endsWith('/capabilities')) data = { actions: {} };
                response.end(JSON.stringify(data));
                return;
            }
            if (!url.pathname.startsWith('/network/')) {
                response.writeHead(404).end();
                return;
            }
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${styles.map((file) => `<link rel="stylesheet" href="/${file}">`).join('')}</head><body class="iarf-app-page"><div id="iarf-network-app-root"></div><script>${wpI18nStubScript}window.IARF_Settings=${JSON.stringify(settings)};</script><script type="module" src="/${manifest['index.html'].file}"></script></body></html>`,
            );
        } catch (error) {
            violations.push(String(error));
            response.writeHead(500).end('{}');
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    current?.feed.resolve();
    current?.pin.resolve();
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
});

// The hub opens on the Feed (a full card); a group discussion opens on Topics (a heading).
const regularPost = (page) =>
    page
        .locator('#activity-9002')
        .or(page.getByRole('heading', { name: 'Regular fixture post', exact: true }))
        .first();

async function open(scope, width, { query = '', ...options } = {}) {
    current = { feed: deferred(), pin: deferred(), ...options };
    const context = await browser.newContext({
        viewport: { width, height: 1000 },
        serviceWorkers: 'block',
    });
    await context.addInitScript(() => {
        window.__feedLoadingShifts = [];
        new PerformanceObserver((list) => {
            for (const entry of list.getEntries())
                if (!entry.hadRecentInput) window.__feedLoadingShifts.push(entry.value);
        }).observe({ type: 'layout-shift', buffered: true });
    });
    await context.route('**/*', (route) =>
        route
            .request()
            .url()
            .startsWith(origin + '/')
            ? route.continue()
            : route.abort(),
    );
    const page = await context.newPage();
    page.setDefaultTimeout(5000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(
        origin +
            (scope === 'main' ? '/network/activity/' : '/network/groups/fixture-group/') +
            query,
    );
    return { context, page, errors };
}

for (const scope of ['main', 'group'])
    for (const width of [390, 1280]) {
        for (const empty of [false, true]) {
            test(`${scope} ${width}px keeps a ready pinned post fixed when the ${empty ? 'empty' : 'populated'} feed finishes`, async () => {
                const { context, page, errors } = await open(scope, width, { empty });
                try {
                    const label =
                        scope === 'main' ? 'Loading activity...' : 'Loading group activity...';
                    const loading = page.getByRole('status').filter({ hasText: label });
                    const skeleton = page.locator('.iarf-app-loading').filter({ hasText: label });
                    await skeleton.waitFor({ state: 'visible' });
                    await page.waitForTimeout(300);
                    current.pin.resolve();
                    const post = page.locator('#activity-9001');
                    await post.waitFor();
                    // Ready pinned content replaces the large skeleton; the pending read stays announced.
                    await skeleton.waitFor({ state: 'hidden' });
                    await page.waitForTimeout(1200);
                    assert.equal(current.feedRequested, true);
                    await loading.waitFor({ state: 'visible' });
                    assert.ok((await loading.getAttribute('class')).includes('sr-only'));
                    const before = await post.boundingBox();
                    current.feed.resolve();
                    await loading.waitFor({ state: 'hidden' });
                    if (!empty) await regularPost(page).waitFor();
                    await page.waitForTimeout(350);
                    const after = await post.boundingBox();
                    const cls = await page.evaluate(() =>
                        window.__feedLoadingShifts.reduce((sum, value) => sum + value, 0),
                    );
                    assert.ok(cls < 0.05, `initial feed CLS was ${cls}`);
                    assert.ok(
                        Math.abs(after.y - before.y) < 1,
                        `pinned post moved ${after.y - before.y}px`,
                    );
                    assert.deepEqual(errors, []);
                    assert.deepEqual(violations, []);
                } finally {
                    current.feed.resolve();
                    current.pin.resolve();
                    await context.close();
                }
            });
        }
        test(`${scope} ${width}px retains early regular content while the pinned read is pending`, async () => {
            const { context, page, errors } = await open(scope, width);
            try {
                current.feed.resolve();
                await regularPost(page).waitFor();
                assert.equal(await page.locator('#activity-9001').count(), 0);
                current.pin.resolve();
                await page.locator('#activity-9001').waitFor();
                assert.deepEqual(errors, []);
            } finally {
                current.feed.resolve();
                current.pin.resolve();
                await context.close();
            }
        });
    }

test('"Post" in the menu opens the composer, and closing it clears the address', async () => {
    const { context, page, errors } = await open('main', 1280, { query: '?focus_post=1' });
    current.pin.resolve();
    current.feed.resolve();
    const composer = page.getByRole('dialog', { name: 'Post Update' });
    await composer.waitFor();
    await composer.getByRole('button', { name: 'Close' }).first().click();
    await composer.waitFor({ state: 'detached' });
    assert.equal(new URL(page.url()).search, '');
    assert.deepEqual(errors, []);
    await context.close();
});
