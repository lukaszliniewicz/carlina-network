import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, readdir, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-catalogue-image-'));
    await build({
        entryPoints: [path.join(root, 'e2e/harness/lms-catalogue-image.tsx')],
        bundle: true,
        minify: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    const assets = path.join(root, 'dist/assets');
    const names = (await readdir(assets)).filter(
        (name) => name.endsWith('.css') && !name.startsWith('shell-'),
    );
    assert.ok(names.length, 'build Network CSS before running browser checks');
    server = createServer(async (req, res) => {
        try {
            const url = new URL(req.url, 'http://fixture');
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
            if (url.pathname !== '/') {
                res.statusCode = 404;
                res.end();
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${names.map((name) => `<link rel="stylesheet" href="/css/${name}">`).join('')}</head><body><div id="root"></div><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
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

test('catalogue card uses dedicated image and crop while fallback keeps an independent crop', async () => {
    const page = await browser.newPage();
    try {
        await page.goto(origin);
        const custom = page.getByTestId('card-custom');
        await custom.waitFor();
        const customSrc = await custom.getAttribute('src');
        const fallback = page.getByTestId('card-fallback');
        const fallbackSrc = await fallback.getAttribute('src');
        assert.ok((customSrc || '').startsWith('data:image/svg+xml'));
        assert.notEqual(customSrc, fallbackSrc);
        assert.equal(await custom.getAttribute('style'), 'object-position: 90% 10%;');
        assert.equal(await fallback.getAttribute('style'), 'object-position: 5% 95%;');
        const legacy = page.getByTestId('card-legacy');
        assert.equal(await legacy.getAttribute('src'), fallbackSrc);
        assert.equal(await legacy.getAttribute('style'), 'object-position: 20% 80%;');
    } finally {
        await page.close();
    }
});

test('edit controls are hidden without manage permission', async () => {
    const page = await browser.newPage();
    try {
        await page.goto(origin);
        await page.getByRole('button', { name: 'Card image', exact: true }).waitFor();
        await page.getByRole('checkbox', { name: 'Can manage course' }).uncheck();
        assert.equal(
            await page.getByRole('button', { name: 'Card image', exact: true }).count(),
            0,
        );
        assert.equal(await page.getByRole('button', { name: 'Reposition cover' }).count(), 0);
        await page.getByRole('checkbox', { name: 'Can manage course' }).check();
        await page.getByRole('button', { name: 'Card image', exact: true }).waitFor();
    } finally {
        await page.close();
    }
});

test('card dialog explains its surface, cancel discards and save persists the crop', async () => {
    const page = await browser.newPage();
    try {
        await page.goto(origin);
        await page.getByRole('button', { name: 'Card image', exact: true }).click();
        await page.getByRole('heading', { name: 'Reposition catalogue thumbnail' }).waitFor();
        assert.ok(await page.getByText('Only the catalogue card thumbnail changes.').count());
        assert.equal(await page.getByRole('button', { name: 'Course page' }).count(), 0);
        await page.getByRole('button', { name: 'Reset to centre' }).click();
        await page.getByRole('button', { name: 'Cancel' }).click();
        assert.equal(await page.getByRole('listitem').count(), 0);
        await page.getByRole('button', { name: 'Card image', exact: true }).click();
        await page.getByRole('button', { name: 'Save to draft' }).waitFor({ state: 'visible' });
        await page.waitForFunction(() => {
            const save = Array.from(document.querySelectorAll('button')).find(
                (button) => button.textContent === 'Save to draft',
            );
            return save && !save.disabled;
        });
        await page.getByRole('button', { name: 'Save to draft' }).click();
        await page.locator('ul[aria-label="saved positions"] li', { hasText: '5,95' }).waitFor();
    } finally {
        await page.close();
    }
});

// The picture can be moved only once it has loaded; an arrow key pressed before that does nothing.
const untilMovable = (page) =>
    page
        .locator('[role="group"][aria-disabled="false"]')
        .and(page.getByRole('group', { name: 'Draggable catalogue thumbnail preview' }))
        .waitFor();

test('keyboard repositioning changes the card crop and failures keep the dialog open', async () => {
    const page = await browser.newPage();
    try {
        await page.goto(origin);
        await page.getByRole('button', { name: 'Card image conflict' }).click();
        const preview = page.getByRole('group', { name: 'Draggable catalogue thumbnail preview' });
        await preview.waitFor();
        await untilMovable(page);
        await preview.click();
        await preview.press('ArrowDown');
        await page.waitForFunction(() => {
            const save = Array.from(document.querySelectorAll('button')).find(
                (button) => button.textContent === 'Save to draft',
            );
            return save && !save.disabled;
        });
        await page.getByRole('button', { name: 'Save to draft' }).click();
        await page.getByRole('alert').waitFor();
        assert.equal(
            await page.getByRole('heading', { name: 'Reposition catalogue thumbnail' }).count(),
            1,
        );
        await page.getByRole('button', { name: 'Cancel' }).click();
        assert.equal(
            await page.getByRole('heading', { name: 'Reposition catalogue thumbnail' }).count(),
            0,
        );
    } finally {
        await page.close();
    }
});

const catalogueSaveRoute = (page, saves, status = 200) =>
    page.route(
        (url) => url.pathname.endsWith('/wp-json/iarf-lms/v1/courses/42'),
        async (route) => {
            if (route.request().method() === 'PUT') {
                saves.push(route.request().postDataJSON());
                if (status !== 200)
                    return route.fulfill({
                        status,
                        json: { message: 'Temporary save failure. Please try again.' },
                    });
                return route.fulfill({ json: { success: true, content_revision: 8 } });
            }
            return route.fulfill({ json: {} });
        },
    );

test('fallback catalogue reposition saves an empty identity with the preserved crop', async () => {
    const page = await browser.newPage();
    await page.addInitScript(() => {
        window.IARF_Settings = { root: '/wp-json/', nonce: 'test' };
    });
    const saves = [];
    await catalogueSaveRoute(page, saves);
    try {
        await page.goto(origin);
        await page.getByRole('button', { name: 'Open fallback catalogue editor' }).click();
        const dialog = page.getByRole('dialog', { name: 'Catalogue thumbnail', exact: true });
        await dialog.waitFor();
        assert.ok(
            await dialog
                .getByText('Using the page cover image with an independent card crop.')
                .count(),
        );
        await dialog.getByRole('button', { name: 'Reposition thumbnail' }).click();
        const recrop = page.getByRole('dialog', { name: 'Reposition catalogue thumbnail' });
        await recrop.waitFor();
        assert.equal(
            await page.getByRole('dialog', { name: 'Catalogue thumbnail', exact: true }).count(),
            0,
        );
        const preview = recrop.getByRole('group', {
            name: 'Draggable catalogue thumbnail preview',
        });
        await untilMovable(page);
        await preview.click();
        await preview.press('ArrowDown');
        await recrop.getByRole('button', { name: 'Use this position' }).click();
        await page.getByRole('dialog', { name: 'Catalogue thumbnail', exact: true }).waitFor();
        await page.getByRole('button', { name: 'Save Draft' }).click();
        await page.waitForFunction(() => document.querySelectorAll('[role="dialog"]').length === 0);
        assert.deepEqual(saves, [
            {
                catalogue_image_url: '',
                catalogue_image_attachment_id: 0,
                catalogue_image_thumbnail_path: '',
                catalogue_image_position: { x: 5, y: 93 },
                expected_revision: 7,
            },
        ]);
        assert.equal(
            await page
                .getByRole('button', { name: 'Open fallback catalogue editor' })
                .evaluate((el) => document.activeElement === el),
            true,
        );
    } finally {
        await page.close();
    }
});

test('catalogue dialog cancel and Escape write nothing and restore focus', async () => {
    const page = await browser.newPage();
    await page.addInitScript(() => {
        window.IARF_Settings = { root: '/wp-json/', nonce: 'test' };
    });
    const saves = [];
    await catalogueSaveRoute(page, saves);
    try {
        await page.goto(origin);
        await page.getByRole('button', { name: 'Open fallback catalogue editor' }).click();
        await page.getByRole('dialog', { name: 'Catalogue thumbnail', exact: true }).waitFor();
        await page.getByRole('button', { name: 'Cancel' }).click();
        assert.equal(await page.getByRole('dialog').count(), 0);
        await page.getByRole('button', { name: 'Open fallback catalogue editor' }).click();
        await page.getByRole('dialog', { name: 'Catalogue thumbnail', exact: true }).waitFor();
        await page.keyboard.press('Escape');
        await page.waitForFunction(() => document.querySelectorAll('[role="dialog"]').length === 0);
        assert.equal(saves.length, 0);
        assert.equal(
            await page
                .getByRole('button', { name: 'Open fallback catalogue editor' })
                .evaluate((el) => document.activeElement === el),
            true,
        );
    } finally {
        await page.close();
    }
});

test('custom catalogue switched to page cover keeps its stored crop, never the page crop', async () => {
    const page = await browser.newPage();
    await page.addInitScript(() => {
        window.IARF_Settings = { root: '/wp-json/', nonce: 'test' };
    });
    const saves = [];
    await catalogueSaveRoute(page, saves);
    try {
        await page.goto(origin);
        await page.getByRole('button', { name: 'Open custom catalogue editor' }).click();
        const dialog = page.getByRole('dialog', { name: 'Catalogue thumbnail', exact: true });
        await dialog.waitFor();
        assert.ok(
            await dialog.getByText('Using a dedicated catalogue image with its own crop.').count(),
        );
        await dialog.getByRole('button', { name: 'Use page cover' }).click();
        assert.ok(
            await dialog
                .getByText('Using the page cover image with an independent card crop.')
                .count(),
        );
        await dialog.getByRole('button', { name: 'Save Draft' }).click();
        await page.waitForFunction(() => document.querySelectorAll('[role="dialog"]').length === 0);
        assert.deepEqual(saves, [
            {
                catalogue_image_url: '',
                catalogue_image_attachment_id: 0,
                catalogue_image_thumbnail_path: '',
                catalogue_image_position: { x: 90, y: 10 },
                expected_revision: 7,
            },
        ]);
    } finally {
        await page.close();
    }
});

test('a changed catalogue thumbnail asks before Escape closes it, inside the window; discarding writes nothing', async () => {
    const page = await browser.newPage();
    await page.addInitScript(() => {
        window.IARF_Settings = { root: '/wp-json/', nonce: 'test' };
    });
    const saves = [];
    await catalogueSaveRoute(page, saves);
    try {
        await page.goto(origin);
        await page.getByRole('button', { name: 'Open custom catalogue editor' }).click();
        const dialog = page.getByRole('dialog', { name: 'Catalogue thumbnail', exact: true });
        await dialog.waitFor();
        await dialog.getByRole('button', { name: 'Use page cover' }).click();
        await page.keyboard.press('Escape');
        const question = dialog.getByRole('alert');
        await question.getByText('Save the draft to keep your edits, or discard them.').waitFor();
        await dialog.getByRole('button', { name: 'Keep editing', exact: true }).click();
        await question.waitFor({ state: 'detached' });
        assert.ok(
            await dialog
                .getByText('Using the page cover image with an independent card crop.')
                .count(),
        );
        await page.keyboard.press('Escape');
        await question.waitFor();
        await dialog.getByRole('button', { name: 'Discard unsaved changes', exact: true }).click();
        await page.waitForFunction(() => document.querySelectorAll('[role="dialog"]').length === 0);
        assert.deepEqual(saves, []);
    } finally {
        await page.close();
    }
});
