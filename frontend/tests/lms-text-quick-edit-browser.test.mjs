import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, readdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium, firefox } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, origin;
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-text-quick-edit-'));
    await build({
        stdin: {
            contents: `
        import React from 'react';
        import {createRoot} from 'react-dom/client';
        import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
        import {BrowserRouter} from 'react-router';
        import CourseTextQuickEdit from './src/features/lms/components/CourseTextQuickEdit.tsx';
        import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
        const canManage = new URLSearchParams(location.search).get('role') !== 'preview';
        const course = {id:42,title:'Translated title',description:'<p>Translated description</p>',source_language:'en',resolved_language:'de',content_revision:1,capabilities:{can_manage_course:canManage}};
        createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}><BrowserRouter>
          <h1>{course.title}<CourseTextQuickEdit course={course} field="title" /></h1>
          <h2>Description<CourseTextQuickEdit course={course} field="description" /></h2>
        </BrowserRouter><FeedbackHost /></QueryClientProvider>);
      `,
            resolveDir: root,
            sourcefile: 'text-edit-entry.tsx',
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
    const assets = path.join(root, 'dist/assets');
    const names = await readdir(assets);
    server = createServer(async (req, res) => {
        try {
            const pathname = new URL(req.url, 'http://localhost').pathname;
            if (pathname === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
                return;
            }
            if (pathname.startsWith('/css/') && names.includes(path.basename(pathname))) {
                res.setHeader('Content-Type', 'text/css');
                res.end(await readFile(path.join(assets, path.basename(pathname))));
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${names
                    .filter((n) => n.endsWith('.css'))
                    .map((n) => `<link rel="stylesheet" href="/css/${n}">`)
                    .join(
                        '',
                    )}</head><body><main class="iarf-network iarf-app--network" style="max-width:1000px;margin:auto;padding:16px"><div id="root"></div></main><script>${wpI18nStubScript}window.IARF_Settings={nonce:'fixture',user_id:1,rest_url:location.origin+'/wp-json/'};</script><script type="module" src="/main.js"></script></body></html>`,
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

async function fixture(
    browser,
    { role = 'editor', failFirst = 0, wrongLanguage = false, width = 1280 } = {},
) {
    const page = await browser.newPage({ viewport: { width, height: 900 } });
    const writes = [],
        reads = [],
        errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.route('**/*', async (route) => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname.endsWith('/iarf-lms/v1/courses/42')) {
            if (route.request().method() === 'GET') {
                reads.push(Object.fromEntries(url.searchParams));
                return route.fulfill({
                    json: {
                        id: 42,
                        title: 'Working title',
                        description: '<p>Working <strong>description</strong>.</p>',
                        source_language: 'en',
                        resolved_language: wrongLanguage ? 'de' : 'en',
                        content_revision: 12,
                        capabilities: { can_manage_course: role === 'editor' },
                    },
                });
            }
            const payload = route.request().postDataJSON();
            writes.push(payload);
            if (failFirst && writes.length === 1)
                return route.fulfill({
                    status: failFirst,
                    json: {
                        message:
                            failFirst === 409
                                ? 'Another editor changed the draft. Reload before saving.'
                                : 'Temporary save failure.',
                    },
                });
            return route.fulfill({ json: { success: true, content_revision: 13 } });
        }
        if (url.pathname === '/buddypress/v1/members')
            return route.fulfill({
                json: [{ id: 7, name: 'Anna Example', slug: 'anna', avatar_urls: {} }],
            });
        if (url.pathname.startsWith('/wp-json/')) return route.fulfill({ json: [] });
        return route.continue();
    });
    await page.goto(`${origin}/?role=${role}`);
    await page.getByRole('heading', { name: 'Translated title' }).waitFor();
    return { page, writes, reads, errors };
}

/** The question a changed text asks before it is closed, shown inside the window. */
const asksToDiscard = (dialog) =>
    dialog.getByText('Save the draft to keep your edits, or discard them.', { exact: true });

/** Whether the element is the one a person would hit at its centre (nothing is drawn over it). */
const shownOnTop = (locator) =>
    locator.evaluate((element) => {
        const box = element.getBoundingClientRect();
        const hit = document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2);
        return element.contains(hit);
    });

for (const [name, engine] of Object.entries({ chromium, firefox })) {
    test(`${name}: quick title edit uses fresh source text and a single revision-fenced field`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const { page, writes, reads, errors } = await fixture(browser);
            await page.getByRole('button', { name: 'Edit title', exact: true }).click();
            const dialog = page.getByRole('dialog', { name: 'Edit title', exact: true });
            const input = dialog.getByLabel('Title', { exact: true });
            await input.waitFor();
            assert.equal(await input.inputValue(), 'Working title');
            assert.equal(reads[0].lang, 'en');
            await input.fill('Corrected title');
            await dialog.getByRole('button', { name: 'Save Draft', exact: true }).click();
            await dialog.waitFor({ state: 'hidden' });
            assert.deepEqual(writes, [{ title: 'Corrected title', expected_revision: 12 }]);
            assert.deepEqual(errors, []);
            await page.close();
        } finally {
            await browser.close();
        }
    });
    test(`${name}: cancel, retry and conflicts keep unsaved text without publishing`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            for (const status of [500, 409]) {
                const { page, writes, errors } = await fixture(browser, {
                    failFirst: status,
                    width: 390,
                });
                const trigger = page.getByRole('button', { name: 'Edit title', exact: true });
                await trigger.click();
                const dialog = page.getByRole('dialog', { name: 'Edit title', exact: true });
                const input = dialog.getByLabel('Title', { exact: true });
                await input.waitFor();
                await input.fill('My correction');
                // Escape on a changed title asks first; keeping editing leaves the text in place.
                await dialog.press('Escape');
                await asksToDiscard(dialog).waitFor();
                await dialog.getByRole('button', { name: 'Keep editing', exact: true }).click();
                await asksToDiscard(dialog).waitFor({ state: 'detached' });
                assert.equal(await input.inputValue(), 'My correction');
                // Discarding closes it without a write, and the control that opened it has focus.
                await dialog
                    .getByRole('button', { name: 'Close title editor', exact: true })
                    .click();
                await dialog
                    .getByRole('button', { name: 'Discard unsaved changes', exact: true })
                    .click();
                await dialog.waitFor({ state: 'hidden' });
                assert.equal(writes.length, 0);
                assert.equal(await trigger.evaluate((el) => el === document.activeElement), true);
                await trigger.click();
                await input.waitFor();
                await input.fill('Keep this correction');
                await dialog.getByRole('button', { name: 'Save Draft', exact: true }).click();
                await dialog.getByRole('alert').waitFor();
                assert.equal(await input.inputValue(), 'Keep this correction');
                assert.equal(writes[0].expected_revision, 12);
                assert.equal(
                    await page.evaluate(() => document.documentElement.scrollWidth > innerWidth),
                    false,
                );
                if (status === 500) {
                    await dialog.getByRole('button', { name: 'Save Draft', exact: true }).click();
                    await dialog.waitFor({ state: 'hidden' });
                    assert.equal(writes.length, 2);
                } else {
                    // Cancel asks first as well: the conflict is not retried and the text stays.
                    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
                    await asksToDiscard(dialog).waitFor();
                    assert.equal(await input.inputValue(), 'Keep this correction');
                    assert.equal(
                        writes.length,
                        1,
                        'Conflict must not auto-retry against a fresh revision',
                    );
                }
                assert.deepEqual(errors, []);
                await page.close();
            }
        } finally {
            await browser.close();
        }
    });
    test(`${name}: rich description editing preserves HTML and remains a narrow patch`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const { page, writes, errors } = await fixture(browser);
            await page.getByRole('button', { name: 'Edit description', exact: true }).click();
            const dialog = page.getByRole('dialog', { name: 'Edit description', exact: true });
            const editor = dialog.locator('[contenteditable="true"]');
            await editor.waitFor();
            assert.match(await editor.innerHTML(), /<strong>description<\/strong>/);
            await editor.click();
            await editor.press('Control+End');
            await editor.pressSequentially(' A correction.');
            await dialog.getByRole('button', { name: 'Save Draft', exact: true }).click();
            await dialog.waitFor({ state: 'hidden' });
            assert.deepEqual(Object.keys(writes[0]).sort(), ['description', 'expected_revision']);
            assert.match(writes[0].description, /<strong>description<\/strong>/);
            assert.match(writes[0].description, /A correction/);
            assert.deepEqual(errors, []);
            await page.close();
        } finally {
            await browser.close();
        }
    });
    test(`${name}: a link and an @mention are chosen in the description window, where they show`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const { page, writes, errors } = await fixture(browser);
            await page.getByRole('button', { name: 'Edit description', exact: true }).click();
            const dialog = page.getByRole('dialog', { name: 'Edit description', exact: true });
            const editor = dialog.locator('[contenteditable="true"]');
            await editor.waitFor();
            await editor.click();
            await editor.press('Control+End');
            await editor.pressSequentially(' Read the notes');
            for (let step = 0; step < 5; step += 1) await editor.press('Shift+ArrowLeft');
            await dialog.getByRole('button', { name: 'Link', exact: true }).click();
            const prompt = page.getByRole('dialog', { name: 'Edit link', exact: true });
            await prompt.getByLabel('URL', { exact: true }).fill('https://example.org/notes');
            await prompt.getByRole('button', { name: 'Save', exact: true }).click();
            await prompt.waitFor({ state: 'hidden' });
            assert.equal(await editor.locator('a[href="https://example.org/notes"]').count(), 1);

            await editor.click();
            await editor.press('Control+End');
            await editor.pressSequentially(' Ask @ann');
            const list = page.getByRole('listbox', { name: 'Actions and mentions', exact: true });
            const anna = list.getByRole('option', { name: /Anna Example/ });
            await anna.waitFor();
            assert.equal(await shownOnTop(anna), true);
            await anna.click();
            await list.waitFor({ state: 'detached' });
            assert.match(await editor.innerText(), /Ask @anna/);
            assert.equal(writes.length, 0);
            assert.deepEqual(errors, []);
            await page.close();
        } finally {
            await browser.close();
        }
    });
    test(`${name}: preview-only users have no edit controls; mismatched-language loads fail closed`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const preview = await fixture(browser, { role: 'preview' });
            assert.equal(await preview.page.getByRole('button', { name: /^Edit / }).count(), 0);
            assert.equal(preview.reads.length, 0);
            await preview.page.close();
            const { page, writes } = await fixture(browser, { wrongLanguage: true });
            await page.getByRole('button', { name: 'Edit title', exact: true }).click();
            const dialog = page.getByRole('dialog', { name: 'Edit title', exact: true });
            await dialog.getByRole('alert').waitFor();
            assert.equal(
                await dialog.getByRole('button', { name: 'Save Draft', exact: true }).isDisabled(),
                true,
            );
            assert.equal(await dialog.getByLabel('Title', { exact: true }).count(), 0);
            assert.equal(writes.length, 0);
            await page.close();
        } finally {
            await browser.close();
        }
    });
}
