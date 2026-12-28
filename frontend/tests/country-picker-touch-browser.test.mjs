import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium, webkit } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// A new member could not pick "United States" on the registration form (3 Dec 2026). In
// WebKit (Safari on iPhone and iPad), cancelling an option's touch pointerdown also cancels
// the click, so the tap selected nothing; on other phones the field could blur and close the
// list before the click. Chromium runs in the gate; for WebKit, which needs Ubuntu libraries,
// run with IARF_BROWSER_ENGINE=webkit in the mcr.microsoft.com/playwright image.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let directory, server, browser, origin;
const entry = `
import { createElement, useState } from 'react';
import { createRoot } from 'react-dom/client';
import SearchableChoice from './src/features/directory/fields/controls/SearchableChoice';
const choices = ['Uganda', 'Ukraine', 'United Arab Emirates', 'United Kingdom', 'United States', 'Uruguay']
    .map((label) => ({ value: label, label }));
function Harness() {
    const [value, setValue] = useState('');
    window.fixture.value = value;
    return createElement(SearchableChoice, {
        field: { widget: 'country_picker' },
        value,
        onChange: (next) => setValue(next),
        input: { id: 'country', name: 'country', required: true },
        label: 'Country',
        choices,
        unavailable: [],
        excluded: [],
        preview: false,
    });
}
createRoot(document.getElementById('root')).render(createElement(Harness));
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-country-picker-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'country-picker-entry.ts',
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
        } else {
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body><div id="root" style="padding:24px;max-width:420px"></div><button id="elsewhere" type="button">Elsewhere</button><script>${wpI18nStubScript}window.fixture={value:''};</script><script type="module" src="/main.js"></script></body></html>`,
            );
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    const engine = process.env.IARF_BROWSER_ENGINE === 'webkit' ? webkit : chromium;
    browser = await engine.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});

const open = async (options = {}) => {
    const context = await browser.newContext(options);
    const page = await context.newPage();
    await page.goto(origin);
    const field = page.locator('input[role="combobox"]');
    await field.waitFor();
    return { context, page, field };
};
const picked = (page) => page.evaluate(() => window.fixture.value);

test('a mouse click on an option selects it', async () => {
    const { context, page, field } = await open();
    await field.click();
    await field.fill('United');
    await page.locator('[role="option"]', { hasText: 'United States' }).click();
    assert.equal(await picked(page), 'United States');
    assert.equal(await field.inputValue(), 'United States');
    await context.close();
});

test('a touch tap on an option selects it', async () => {
    const { context, page, field } = await open({
        hasTouch: true,
        isMobile: true,
        viewport: { width: 390, height: 844 },
    });
    await field.tap();
    await field.fill('United');
    await page.locator('[role="option"]', { hasText: 'United States' }).tap();
    assert.equal(await picked(page), 'United States');
    await context.close();
});

test('a tap still selects when the field blurs before the click, as Safari on iOS does', async () => {
    const { context, page, field } = await open({
        hasTouch: true,
        isMobile: true,
        viewport: { width: 390, height: 844 },
    });
    await field.tap();
    await field.fill('United');
    const option = page.locator('[role="option"]', { hasText: 'United States' });
    await option.waitFor();
    await page.evaluate(async () => {
        const target = [...document.querySelectorAll('[role="option"]')].find(
            (node) => node.textContent === 'United States',
        );
        const pointer = {
            bubbles: true,
            cancelable: true,
            pointerType: 'touch',
            isPrimary: true,
            pointerId: 7,
        };
        target.dispatchEvent(new PointerEvent('pointerdown', pointer));
        target.dispatchEvent(new PointerEvent('pointerup', pointer));
        // iOS moves focus away from the field here, then fires the click in a later task.
        document.querySelector('input[role="combobox"]').blur();
        await new Promise((resolve) => setTimeout(resolve, 30));
        target.click();
    });
    assert.equal(await picked(page), 'United States');
    await context.close();
});

test('leaving the field keeps a country typed in full and drops a partial one', async () => {
    const { context, page, field } = await open({
        hasTouch: true,
        isMobile: true,
        viewport: { width: 390, height: 844 },
    });
    await field.tap();
    await field.fill('United');
    await page.locator('#elsewhere').tap();
    assert.equal(await picked(page), '');
    assert.equal(await field.inputValue(), '');
    await field.tap();
    await field.fill('united states ');
    await page.locator('#elsewhere').tap();
    assert.equal(await picked(page), 'United States');
    assert.equal(await field.inputValue(), 'United States');
    await context.close();
});

test('Tab keeps a country typed in full, and drops a partial one', async () => {
    const { context, page, field } = await open();
    await field.click();
    await field.fill('uruguay');
    await page.keyboard.press('Tab');
    assert.equal(await picked(page), 'Uruguay');
    assert.equal(await field.inputValue(), 'Uruguay');
    await context.close();

    const partial = await open();
    await partial.field.click();
    await partial.field.fill('Urug');
    await partial.page.keyboard.press('Tab');
    assert.equal(await picked(partial.page), '');
    assert.equal(await partial.field.inputValue(), '');
    await partial.context.close();
});
