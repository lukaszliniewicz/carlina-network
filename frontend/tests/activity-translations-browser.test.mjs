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
const original = 'Please join our discussion.';
const polish = 'Zapraszamy do naszej dyskusji.';
const storedTitle = 'Translation fixture';
const translatedTitle = 'Temat tłumaczenia';
let server, browser, origin;
let enabled = true;
let readerLanguage = 'pl-PL';
const reads = [];
const violations = [];

const activity = (id, text, translation) => ({
    id,
    user_id: 7,
    type: 'activity_update',
    component: 'activity',
    user_name: 'Fixture member',
    name: 'Fixture member',
    user_avatar: { full: avatar, thumb: avatar },
    content: { rendered: `<p>${text}</p>` },
    ...(translation ? { content_translation: translation } : {}),
    iarf_topic_title: id === 9001 ? 'Translation fixture' : 'Fallback fixture',
    action: '',
    date: '2026-10-01T12:00:00',
    comments: [],
    comment_count: 0,
    iarf_activity_tags: [],
    attachments: [],
    can_delete: false,
    can_edit: false,
});

before(async () => {
    const manifest = JSON.parse(await readFile(path.join(dist, '.vite/manifest.json'), 'utf8'));
    const styles = collectStaticAssets(manifest, 'index.html').css;
    server = createServer(async (request, response) => {
        try {
            const url = new URL(request.url, 'http://fixture');
            if (url.pathname.startsWith('/assets/')) {
                const file = path.basename(url.pathname);
                response.setHeader(
                    'Content-Type',
                    file.endsWith('.css') ? 'text/css' : 'text/javascript',
                );
                response.end(await readFile(path.join(dist, 'assets', file)));
                return;
            }
            if (url.pathname.startsWith('/wp-json/')) {
                response.setHeader('Content-Type', 'application/json');
                // Bookkeeping posts; the Feed's full cards also report impressions.
                if (
                    request.method === 'POST' &&
                    /\/analytics\/(visit|impressions)$/.test(url.pathname)
                ) {
                    response.end('{"success":true}');
                    return;
                }
                if (request.method !== 'GET') {
                    violations.push(request.method + ' ' + url.pathname);
                    response.writeHead(405).end('{}');
                    return;
                }
                let data = [];
                if (url.pathname === '/wp-json/buddypress/v1/activity') {
                    reads.push(url.searchParams.get('translation_language'));
                    const translated =
                        enabled && url.searchParams.get('translation_language') === 'pl';
                    data = [
                        activity(
                            9001,
                            original,
                            translated
                                ? {
                                      status: 'active',
                                      language: 'pl',
                                      source_language: 'en',
                                      html: `<p>${polish}</p>`,
                                      title: 'Temat tłumaczenia',
                                      active_revision: 1,
                                  }
                                : null,
                        ),
                        activity(
                            9002,
                            'This post still uses its original text.',
                            translated
                                ? {
                                      status: 'stale',
                                      language: 'pl',
                                      source_language: 'en',
                                      title: 'Stale tytuł',
                                      active_revision: 1,
                                      reason: 'source_hash_changed',
                                  }
                                : null,
                        ),
                    ];
                    response.setHeader('X-WP-TotalPages', '1');
                } else if (url.pathname.endsWith('/activity/pinned')) data = null;
                else if (url.pathname.endsWith('/settings')) data = { forum_themes: [] };
                else if (url.pathname.endsWith('/unread-count')) data = { count: 0 };
                else if (url.pathname.endsWith('/capabilities')) data = { actions: {} };
                response.end(JSON.stringify(data));
                return;
            }
            response.setHeader('Content-Type', 'text/html');
            const settings = {
                root: '/wp-json/',
                app_root: '/network',
                base_path: '/',
                user_id: 7,
                user_name: 'Fixture member',
                user_avatar: avatar,
                approval_status: 'approved',
                activity_translation_enabled: enabled ? '1' : '',
                interface_language: readerLanguage,
                public_content_languages: ['de', 'hu', 'ja', 'nl', 'pl'],
                initial_groups: [],
                capabilities: { actions: {} },
            };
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
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
});

const openFeed = async (url) => {
    const context = await browser.newContext({
        viewport: { width: 1280, height: 1000 },
        serviceWorkers: 'block',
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
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(origin + url);
    // The hub opens on the Feed, where every post is a full card.
    await page.locator('#activity-9002').waitFor();
    return { context, page, errors };
};

for (const width of [390, 1280])
    test(`a Polish reader sees translated main-feed posts and can switch to the original at ${width}px`, async () => {
        enabled = true;
        readerLanguage = 'pl-PL';
        reads.length = 0;
        const context = await browser.newContext({
            viewport: { width, height: 1000 },
            serviceWorkers: 'block',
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
        const errors = [];
        page.on('pageerror', (error) => errors.push(String(error)));
        try {
            await page.goto(origin + '/network/activity/');
            await page.getByText(polish, { exact: true }).waitFor();
            await page
                .getByText('This post still uses its original text.', { exact: true })
                .waitFor();
            assert.equal(await page.getByLabel('Post language').count(), 0);
            const card = page.locator('#activity-9001');
            await card.getByText('Translated from English', { exact: true }).waitFor();
            const topicLink = card.locator('a[href*="?topic="]');
            assert.equal((await topicLink.textContent()).trim(), translatedTitle);
            assert.equal(await topicLink.getAttribute('lang'), 'pl');
            assert.equal(
                await topicLink.getAttribute('href'),
                `/network/activity/?topic=${encodeURIComponent(storedTitle)}`,
            );
            await card.getByRole('button', { name: 'Show original', exact: true }).click();
            await card.getByText(original, { exact: true }).waitFor();
            await card.getByText('Original text', { exact: true }).waitFor();
            assert.equal((await topicLink.textContent()).trim(), storedTitle);
            assert.equal(await topicLink.getAttribute('lang'), null);
            assert.equal(await card.getByText(translatedTitle, { exact: true }).count(), 0);
            await card.getByRole('button', { name: 'Show translation', exact: true }).click();
            await card.getByText(polish, { exact: true }).waitFor();
            assert.equal((await topicLink.textContent()).trim(), translatedTitle);
            assert.equal((await card.locator('[lang="pl"]').count()) > 0, true);
            assert.deepEqual(reads, ['pl']); // The switch uses the loaded original; no per-post request.
            if (width < 1024) {
                await page.getByRole('button', { name: 'View', exact: true }).click();
                await page.getByRole('menuitemradio', { name: 'Topics', exact: true }).click();
            } else await page.getByRole('button', { name: 'Topics', exact: true }).click();
            const compactHeading = page.getByRole('heading', {
                name: translatedTitle,
                exact: true,
            });
            await compactHeading.waitFor();
            assert.equal(
                (await compactHeading.locator('span[lang="pl"]').textContent())?.trim(),
                translatedTitle,
            );
            assert.equal(
                await page.getByRole('heading', { name: storedTitle, exact: true }).count(),
                0,
            );
            assert.deepEqual(errors, []);
            assert.deepEqual(violations, []);
            assert.ok(
                await page.evaluate(
                    () => document.documentElement.scrollWidth <= window.innerWidth,
                ),
            );
        } finally {
            await context.close();
        }
    });

test('a stale translation shows the original without a notice', async () => {
    enabled = true;
    readerLanguage = 'pl-PL';
    reads.length = 0;
    const { context, page } = await openFeed('/network/activity/');
    try {
        await page.getByText(polish, { exact: true }).waitFor();
        const card = page.locator('#activity-9002');
        await card.getByText('This post still uses its original text.', { exact: true }).waitFor();
        assert.equal(await card.getByText('Translated from English', { exact: true }).count(), 0);
        assert.equal(await card.getByRole('button', { name: 'Show original' }).count(), 0);
        const staleLink = card.locator('a[href*="?topic="]');
        assert.equal((await staleLink.textContent()).trim(), 'Fallback fixture');
        assert.equal(await staleLink.getAttribute('lang'), null);
        assert.equal(await card.getByText('Stale tytuł', { exact: true }).count(), 0);
    } finally {
        await context.close();
    }
});

for (const [label, language, url] of [
    ['an English reader', 'en-US', '/network/activity/'],
    ['?translation_language=original', 'pl-PL', '/network/activity/?translation_language=original'],
])
    test(`${label} reads originals without a translation request`, async () => {
        enabled = true;
        readerLanguage = language;
        reads.length = 0;
        const { context, page } = await openFeed(url);
        try {
            await page.getByText(original, { exact: true }).waitFor();
            assert.equal(await page.getByText('Translated from English').count(), 0);
            assert.deepEqual(reads, [null]);
            assert.deepEqual(violations, []);
        } finally {
            await context.close();
        }
    });

test('disabled feature makes no translation request even with a language URL', async () => {
    enabled = false;
    readerLanguage = 'pl-PL';
    reads.length = 0;
    const { context, page } = await openFeed('/network/activity/?translation_language=pl');
    try {
        await page.getByText(original, { exact: true }).waitFor();
        assert.equal(await page.getByText('Translated from English').count(), 0);
        assert.deepEqual(reads, [null]);
        assert.deepEqual(violations, []);
    } finally {
        await context.close();
    }
});
