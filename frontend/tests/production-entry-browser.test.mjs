import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';
import { parseGeneratedPrecache } from '../scripts/precache-report.mjs';

// Execute the actual production chunks. Source fixtures bundled by esbuild do
// not reproduce Rolldown's cross-chunk initialization order.
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const dist = process.env.IARF_BUILD_DIR || path.join(root, 'dist');
const entries = [
    'index.html',
    'shell.html',
    'search.html',
    'early.html',
    'src/features/lms/pages/CourseCatalog/index.tsx',
    'src/features/lms/pages/CourseView/index.tsx',
    'src/features/groups/pages/GroupView.tsx',
    'src/features/groups/pages/GroupDiscussion.tsx',
    'src/features/groups/pages/GroupMembers.tsx',
    'src/features/groups/pages/GroupEmailSettings.tsx',
    'src/features/groups/pages/GroupLibrary.tsx',
    'src/features/calendar/pages/PersonalCalendar.tsx',
    'src/features/directory/pages/AdminStats.tsx',
    'src/features/directory/pages/AdminUsers.tsx',
    'src/features/directory/pages/AdminProfiles.tsx',
    'src/features/directory/pages/Register.tsx',
    'src/features/directory/pages/MembersList.tsx',
    'src/features/activity/pages/ActivityFeed.tsx',
    'shared-member-picker',
    'src/features/activity/components/ActivityEditModal.tsx',
    'src/features/messaging/components/ChatArea.tsx',
];
let browser, server, origin, manifest;

before(async () => {
    manifest = JSON.parse(await readFile(path.join(dist, '.vite/manifest.json'), 'utf8'));
    // A file that became part of another chunk has no entry: say so instead of waiting for a page.
    for (const entry of entries.filter((name) => name.startsWith('src/')))
        assert.ok(manifest[entry], `${entry} is not a chunk of its own in this build`);
    server = createServer(async (request, response) => {
        try {
            const url = new URL(request.url, 'http://fixture');
            if (url.pathname.startsWith('/assets/')) {
                const filename = path.basename(url.pathname);
                response.setHeader(
                    'Content-Type',
                    filename.endsWith('.css') ? 'text/css' : 'text/javascript',
                );
                response.end(await readFile(path.join(dist, 'assets', filename)));
                return;
            }
            const entry = url.searchParams.get('entry');
            if (!entries.includes(entry)) {
                response.writeHead(404).end();
                return;
            }
            response.setHeader('Content-Type', 'text/html');
            response.end(`<!doctype html><html><body><output id="result">Loading</output>
        <script>${wpI18nStubScript}window.IARF_Settings={user_id:0,base_path:'/',rest_url:'/wp-json/'};</script>
        <script type="module">
          try {
            await import(${JSON.stringify(
                '/' +
                    manifest[
                        entry === 'shared-member-picker'
                            ? Object.keys(manifest).find((key) =>
                                  /^_UserSearchModal-.*\.js$/.test(key),
                              )
                            : entry
                    ].file,
            )});
            document.querySelector('#result').textContent='Ready';
          } catch (error) {
            document.querySelector('#result').textContent=String(error);
          }
        </script></body></html>`);
        } catch (error) {
            response.writeHead(500).end(String(error));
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

test('the generated precache contains every local asset referenced by the current main HTML', async () => {
    const html = await readFile(path.join(dist, 'index.html'), 'utf8');
    const precache = parseGeneratedPrecache(await readFile(path.join(dist, 'sw.js'), 'utf8'));
    const urls = new Set(precache.map((entry) => entry.url));
    const references = [...html.matchAll(/(?:src|href)=["']\.\/(assets\/[^"']+)["']/g)];
    assert.ok(references.length > 0, 'the main HTML must reference local assets');
    for (const [, asset] of references) {
        assert.ok(
            urls.has('/wp-content/plugins/iarf-network/frontend/dist/' + asset),
            `the current main asset ${asset} is absent from the generated precache`,
        );
    }
});

for (const entry of entries) {
    test(`production ${entry} initializes without chunk-order errors`, async () => {
        const context = await browser.newContext({ serviceWorkers: 'block' });
        const errors = [];
        await context.route('**/*', (route) =>
            route
                .request()
                .url()
                .startsWith(origin + '/')
                ? route.continue()
                : route.abort(),
        );
        const page = await context.newPage();
        page.on('pageerror', (error) => errors.push(String(error)));
        try {
            await page.goto(`${origin}/?entry=${entry}`);
            await page.waitForFunction(
                () => document.querySelector('#result')?.textContent !== 'Loading',
            );
            assert.equal(await page.locator('#result').textContent(), 'Ready');
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });
}
