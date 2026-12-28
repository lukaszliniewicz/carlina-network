import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, readdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;
let writes = [],
    published = [],
    nextId = 501;

function previewFor(target) {
    let domain = '';
    try {
        domain = new URL(target).hostname;
    } catch {
        domain = '';
    }
    return {
        title: `Preview title for ${target}`,
        description: `Preview description for ${target}`,
        image: '',
        url: target,
        domain,
    };
}

const delay = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-link-preview-browser-'));
    await build({
        entryPoints: [path.join(root, 'e2e/harness/publishing.tsx')],
        bundle: true,
        minify: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        loader: { '.css': 'empty' },
    });
    const assets = path.join(root, 'dist/assets');
    const names = await readdir(assets);
    const pageStyles = names.filter((name) => name.endsWith('.css') && !name.startsWith('shell-'));
    server = createServer(async (req, res) => {
        try {
            const url = new URL(req.url, 'http://fixture');
            if (url.pathname.startsWith('/wp-json/')) {
                res.setHeader('Content-Type', 'application/json');
                if (req.method !== 'GET') {
                    let body = '';
                    for await (const chunk of req) body += chunk;
                    writes.push({
                        method: req.method,
                        path: url.pathname,
                        data: body ? JSON.parse(body) : null,
                    });
                    if (url.pathname === '/wp-json/iarf/v1/activity') {
                        const data = JSON.parse(body);
                        const activity = {
                            ...data,
                            id: nextId++,
                            user_id: 1,
                            user_name: 'Test member',
                            action: '',
                            date: new Date().toISOString(),
                            type: 'activity_update',
                            content: { rendered: data.content },
                            comments: [],
                            iarf_attachments: data.attachments || [],
                        };
                        published.unshift(activity);
                        res.end(JSON.stringify(activity));
                        return;
                    }
                    res.end(JSON.stringify({ id: 401, deleted: true }));
                    return;
                }
                if (url.pathname === '/wp-json/iarf/v1/link-preview') {
                    const target = url.searchParams.get('url') || '';
                    if (target.includes('too-large')) {
                        await delay(60);
                        res.statusCode = 413;
                        res.end(JSON.stringify({ message: 'Preview payload too large' }));
                        return;
                    }
                    if (target.includes('server-boom')) {
                        await delay(60);
                        res.statusCode = 500;
                        res.end(JSON.stringify({ message: 'Preview service unavailable' }));
                        return;
                    }
                    if (target.includes('slow-first')) await delay(900);
                    else await delay(60);
                    res.end(JSON.stringify(previewFor(target)));
                    return;
                }
                if (url.pathname === '/wp-json/wp/v2/media') {
                    res.end(JSON.stringify([]));
                    return;
                }
                if (url.pathname === '/wp-json/buddypress/v1/activity') {
                    res.end(JSON.stringify(published));
                    return;
                }
                if (url.pathname.includes('searches/books')) {
                    res.statusCode = 503;
                    res.end(JSON.stringify({ message: 'Book services are unavailable' }));
                    return;
                }
                if (url.pathname.endsWith('/collections')) {
                    res.end(JSON.stringify([]));
                    return;
                }
                res.end(JSON.stringify(url.pathname.includes('notification-prefs') ? {} : []));
                return;
            }
            if (url.pathname === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
                return;
            }
            if (url.pathname.startsWith('/css/') && names.includes(path.basename(url.pathname))) {
                res.setHeader('Content-Type', 'text/css');
                res.end(await readFile(path.join(assets, path.basename(url.pathname))));
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${pageStyles.map((n) => `<link rel="stylesheet" href="/css/${n}">`).join('')}</head><body><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:'/wp-json/',app_root:'/',user_id:1,user_name:'Test member',is_site_admin:true,has_free_library:true,undo_window:10};</script><script type="module" src="/main.js"></script></body></html>`,
            );
        } catch (error) {
            res.statusCode = 500;
            res.end(String(error));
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

async function openLinkComposer() {
    writes = [];
    published = [];
    nextId = 501;
    const page = await browser.newPage({ viewport: { width: 1100, height: 844 } });
    page.setDefaultTimeout(60000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(`${origin}/`, { waitUntil: 'domcontentloaded', timeout: 60000 });
    await page.getByRole('button', { name: 'Compose link' }).click();
    await page.locator('input[name="link_url"]').waitFor();
    return { page, errors };
}

test('preview succeeds for the entered URL and changing the URL drops the old card before posting', async () => {
    const { page, errors } = await openLinkComposer();
    try {
        const first = 'https://example.com/first-article';
        const second = 'https://example.com/second-article';
        const urlInput = page.locator('input[name="link_url"]');
        await urlInput.fill(first);
        await page.getByRole('button', { name: 'Preview', exact: true }).click();
        await page.getByText(`Preview title for ${first}`, { exact: true }).waitFor();
        assert.equal(
            await page.locator('input[name="link_title"]').inputValue(),
            `Preview title for ${first}`,
        );

        await urlInput.fill(second);
        // The stale card must disappear as soon as the URL no longer matches.
        await page
            .getByText(`Preview title for ${first}`, { exact: true })
            .waitFor({ state: 'detached' });
        // Blur issues the replacement request even though the field changed.
        await urlInput.press('Tab');
        await page.getByText(`Preview title for ${second}`, { exact: true }).waitFor();

        await page.getByRole('button', { name: 'Post', exact: true }).click();
        await page
            .getByRole('region', { name: 'Discussion feed' })
            .getByText(`Preview title for ${second}`, { exact: true })
            .waitFor();
        assert.equal(writes.length, 1);
        assert.match(writes[0].data.content, /second-article/);
        assert.doesNotMatch(
            writes[0].data.content,
            /first-article.*Preview title for https:\/\/example\.com\/first-article/s,
        );
        assert.match(
            writes[0].data.content,
            new RegExp(second.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')),
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('413 and server errors show retry and still allow posting the plain link', async () => {
    const { page, errors } = await openLinkComposer();
    try {
        const failing = 'https://example.com/too-large-page';
        const urlInput = page.locator('input[name="link_url"]');
        await urlInput.fill(failing);
        await page.getByRole('button', { name: 'Preview', exact: true }).click();
        const alert = page.getByRole('alert');
        await alert.waitFor();
        assert.match(await alert.innerText(), /too large/i);
        assert.match(await alert.innerText(), /still post the link/i);
        // Retry stays available through the explicit Preview action.
        await page.getByRole('button', { name: 'Preview', exact: true }).click();
        await alert.waitFor();

        await page.getByRole('button', { name: 'Post', exact: true }).click();
        await page
            .getByRole('region', { name: 'Discussion feed' })
            .getByText('example.com', { exact: false })
            .first()
            .waitFor();
        assert.equal(writes.length, 1);
        assert.match(writes[0].data.content, /too-large-page/);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('invalid non-http URLs are rejected and never claim the link can still post', async () => {
    const { page, errors } = await openLinkComposer();
    try {
        const urlInput = page.locator('input[name="link_url"]');
        await urlInput.fill('javascript:alert(1)');
        await page.getByRole('button', { name: 'Preview', exact: true }).click();
        const alert = page.getByRole('alert');
        await alert.waitFor();
        assert.match(await alert.innerText(), /valid public HTTP/i);
        assert.doesNotMatch(await alert.innerText(), /still post/i);

        await page.getByRole('button', { name: 'Post', exact: true }).click();
        await page.waitForTimeout(500);
        assert.equal(writes.length, 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a slow earlier request cannot overwrite a later URL, and closing drops the stale response', async () => {
    const { page, errors } = await openLinkComposer();
    try {
        const slow = 'https://example.com/slow-first-article';
        const fast = 'https://example.com/fast-second-article';
        const urlInput = page.locator('input[name="link_url"]');
        await urlInput.fill(slow);
        const firstRequest = page.getByRole('button', { name: 'Preview', exact: true }).click();
        await urlInput.fill(fast);
        // Blur while the slow request is in flight must still fetch the new URL.
        await urlInput.press('Tab');
        await page.getByText(`Preview title for ${fast}`, { exact: true }).waitFor();
        await firstRequest;
        // Let the slow response arrive; it must not replace the newer card.
        await page.waitForTimeout(1200);
        assert.equal(await page.getByText(`Preview title for ${slow}`, { exact: true }).count(), 0);
        assert.equal(await page.getByText(`Preview title for ${fast}`, { exact: true }).count(), 1);

        await page.getByRole('button', { name: 'Post', exact: true }).click();
        await page
            .getByRole('region', { name: 'Discussion feed' })
            .getByText(`Preview title for ${fast}`, { exact: true })
            .waitFor();
        assert.match(writes[0].data.content, /fast-second-article/);
        assert.doesNotMatch(writes[0].data.content, /slow-first-article/);

        // Reopened modal must not receive the stale slow response either.
        await page.getByRole('button', { name: 'Compose link' }).click();
        const reopenInput = page.locator('input[name="link_url"]');
        await reopenInput.waitFor();
        await reopenInput.fill('https://example.com/slow-first-reopen');
        await page.getByRole('button', { name: 'Preview', exact: true }).click();
        await page.getByRole('button', { name: 'Cancel', exact: true }).click();
        await page.getByRole('button', { name: 'Compose link' }).click();
        await page.locator('input[name="link_url"]').waitFor();
        assert.equal(
            await page
                .getByText('Preview title for https://example.com/slow-first-reopen', {
                    exact: true,
                })
                .count(),
            0,
        );
        await page.waitForTimeout(1200);
        assert.equal(
            await page
                .getByText('Preview title for https://example.com/slow-first-reopen', {
                    exact: true,
                })
                .count(),
            0,
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('manually edited titles survive new previews while auto titles refresh', async () => {
    const { page, errors } = await openLinkComposer();
    try {
        const first = 'https://example.com/first-article';
        const second = 'https://example.com/second-article';
        const urlInput = page.locator('input[name="link_url"]');
        const titleInput = page.locator('input[name="link_title"]');
        await urlInput.fill(first);
        await page.getByRole('button', { name: 'Preview', exact: true }).click();
        await page.getByText(`Preview title for ${first}`, { exact: true }).waitFor();
        assert.equal(await titleInput.inputValue(), `Preview title for ${first}`);

        await titleInput.fill('My custom title');
        await urlInput.fill(second);
        await page
            .getByText(`Preview title for ${first}`, { exact: true })
            .waitFor({ state: 'detached' });
        await urlInput.press('Tab');
        await page.getByText(`Preview title for ${second}`, { exact: true }).waitFor();
        // The manual edit is preserved instead of being overwritten.
        assert.equal(await titleInput.inputValue(), 'My custom title');

        await page.getByRole('button', { name: 'Post', exact: true }).click();
        await page
            .getByRole('region', { name: 'Discussion feed' })
            .getByText('My custom title', { exact: true })
            .waitFor();
        assert.match(writes[0].data.content, /My custom title/);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('clearing the URL drops auto titles but keeps manual edits for the next URL', async () => {
    const { page, errors } = await openLinkComposer();
    try {
        const first = 'https://example.com/clear-first-article';
        const second = 'https://example.com/clear-second-article';
        const urlInput = page.locator('input[name="link_url"]');
        const titleInput = page.locator('input[name="link_title"]');
        await urlInput.fill(first);
        await page.getByRole('button', { name: 'Preview', exact: true }).click();
        await page.getByText(`Preview title for ${first}`, { exact: true }).waitFor();
        assert.equal(await titleInput.inputValue(), `Preview title for ${first}`);

        // Emptying the field must not leave the previous auto suggestion behind.
        await urlInput.fill('');
        await page
            .getByText(`Preview title for ${first}`, { exact: true })
            .waitFor({ state: 'detached' });
        assert.equal(await titleInput.inputValue(), '');

        await urlInput.fill(second);
        await urlInput.press('Tab');
        await page.getByText(`Preview title for ${second}`, { exact: true }).waitFor();
        assert.equal(await titleInput.inputValue(), `Preview title for ${second}`);

        // A manual edit survives the same clear-and-retype path.
        await titleInput.fill('Kept by hand');
        await urlInput.fill('');
        await page
            .getByText(`Preview title for ${second}`, { exact: true })
            .waitFor({ state: 'detached' });
        assert.equal(await titleInput.inputValue(), 'Kept by hand');

        await urlInput.fill(first);
        await urlInput.press('Tab');
        await page.getByText(`Preview title for ${first}`, { exact: true }).waitFor();
        assert.equal(await titleInput.inputValue(), 'Kept by hand');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
