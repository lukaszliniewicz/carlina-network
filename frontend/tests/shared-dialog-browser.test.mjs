import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// What every dialog and menu of the app does, whatever it looks like (useModalDialog, useMenuButton).
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const entry = `
import { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Dialog, useMenuButton, useModalDialog } from './src/shared/components/ui';
import { confirmDialog } from './src/shared/feedback';
import { mountFeedbackSystem } from './src/shared/feedback/mountFeedbackSystem';
import BrowserCapabilityNoticeDialog from './src/shared/components/BrowserCapabilityNoticeDialog';
import { showBrowserCapabilityNotice } from './src/shared/utils/browserCapabilityNotice';
mountFeedbackSystem();
window.said = [];
function Menu() {
    const menu = useMenuButton();
    return (
        <div>
            <button {...menu.button}>Options</button>
            {menu.isOpen && (
                <div {...menu.list} aria-label="Options">
                    <button role="menuitem" onClick={menu.choose(() => window.said.push('edit'))}>Edit</button>
                    <button role="menuitem" disabled>Move</button>
                    <button role="menuitem" onClick={menu.choose(() => window.said.push('delete'))}>Delete</button>
                </div>
            )}
        </div>
    );
}
function Plain({ onClose }) {
    const dialog = useModalDialog(onClose);
    return (
        <div {...dialog.backdrop} style={{ position: 'fixed', inset: 0, padding: 100 }}>
            <div {...dialog.frame} aria-label="Hand-made" style={{ background: 'white' }}>
                <label><input type="radio" name="kind" defaultChecked /> One</label>
                <label><input type="radio" name="kind" /> Two</label>
                <button disabled>Not yet</button>
            </div>
        </div>
    );
}
function App() {
    const [open, setOpen] = useState('');
    const [name, setName] = useState('');
    const close = async () => {
        if (!name || (await confirmDialog({ title: 'Leave?', message: 'Text is not saved.', tone: 'danger' }))) setOpen('');
    };
    return (
        <main style={{ height: 3000 }}>
            <button onClick={() => setOpen('form')}>New circle</button>
            <button onClick={() => setOpen('plain')}>Kinds</button>
            <button onClick={() => showBrowserCapabilityNotice({ title: 'Install the app', message: 'Two steps:\\n1. Open the menu.\\n2. Choose Install.' })}>Install</button>
            <BrowserCapabilityNoticeDialog />
            <Menu />
            <form onSubmit={(event) => { event.preventDefault(); window.said.push('post sent'); }}>
                <button type="button" onClick={() => setOpen('time')}>Insert time</button>
                {open === 'time' && (
                    <Dialog title="Time" onClose={() => setOpen('')} onSubmit={() => { window.said.push('time'); setOpen(''); }}>
                        <label>When <input data-autofocus /></label>
                    </Dialog>
                )}
            </form>
            {open === 'plain' && <Plain onClose={() => setOpen('')} />}
            {open === 'form' && (
                <Dialog title="New circle" description="Give it a name." onClose={close} onSubmit={() => { window.said.push(name); setOpen(''); }}>
                    <label>Name <input data-autofocus value={name} onChange={(event) => setName(event.target.value)} /></label>
                    <Menu />
                </Dialog>
            )}
        </main>
    );
}
createRoot(document.getElementById('root')).render(<App />);`;
let server, browser, origin;

before(async () => {
    const result = await build({
        stdin: { contents: entry, resolveDir: root, loader: 'tsx' },
        bundle: true,
        format: 'esm',
        write: false,
        outdir: '/out',
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    const script = result.outputFiles.find((file) => file.path.endsWith('.js')).text;
    server = createServer((request, response) => {
        const isScript = request.url === '/main.js';
        response.setHeader('Content-Type', isScript ? 'text/javascript' : 'text/html');
        response.end(
            isScript
                ? script
                : `<!doctype html><html lang="en"><body><div id="root"></div><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
});

async function open(t) {
    const page = await browser.newPage();
    page.setDefaultTimeout(5000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    t.after(async () => {
        await page.close();
        assert.deepEqual(errors, []);
    });
    await page.goto(origin);
    return page;
}
const focused = (page) =>
    page.evaluate(() => {
        const element = document.activeElement;
        return (
            element?.getAttribute('aria-label') ||
            element?.closest('label')?.textContent.trim() ||
            element?.textContent.trim()
        );
    });
const press = async (page, ...keys) => {
    for (const key of keys) await page.keyboard.press(key);
};

test('focus goes in, stays in and comes back, and the page behind does not scroll', async (t) => {
    const page = await open(t);
    await page.getByRole('button', { name: 'New circle' }).click();
    const dialog = page.getByRole('dialog', { name: 'New circle' });
    await dialog.waitFor();
    assert.equal(await dialog.getAttribute('aria-modal'), 'true');
    assert.equal(await focused(page), 'Name');
    assert.equal(
        await page.evaluate(() => getComputedStyle(document.documentElement).overflow),
        'hidden',
    );

    const stops = [];
    for (let index = 0; index < 5; index += 1) {
        await press(page, 'Tab');
        stops.push(await focused(page));
    }
    assert.deepEqual(stops, ['Options', 'Cancel', 'Save', 'Close', 'Name']);
    await press(page, 'Shift+Tab', 'Shift+Tab');
    assert.equal(await focused(page), 'Save');

    await press(page, 'Escape');
    await dialog.waitFor({ state: 'detached' });
    assert.equal(await focused(page), 'New circle');
    assert.notEqual(
        await page.evaluate(() => getComputedStyle(document.documentElement).overflow),
        'hidden',
    );
});

test('Escape answers the question on top and leaves the dialog below it open', async (t) => {
    const page = await open(t);
    await page.getByRole('button', { name: 'New circle' }).click();
    await page.keyboard.type('Readers');
    await press(page, 'Escape');
    const question = page.getByRole('alertdialog', { name: 'Leave?' });
    await question.waitFor();
    assert.equal(await focused(page), 'Cancel');
    await press(page, 'Escape');
    await question.waitFor({ state: 'detached' });
    assert.equal(await focused(page), 'Name');
    assert.equal(await page.getByLabel('Name').inputValue(), 'Readers');
    await press(page, 'Enter');
    await page.getByRole('dialog').waitFor({ state: 'detached' });
    assert.deepEqual(await page.evaluate(() => window.said), ['Readers']);
});

test('a dialog opened inside a form submits itself and leaves that form alone', async (t) => {
    const page = await open(t);
    await page.getByRole('button', { name: 'Insert time' }).click();
    await page.getByRole('dialog', { name: 'Time' }).waitFor();
    await press(page, 'Enter');
    await page.getByRole('dialog').waitFor({ state: 'detached' });
    assert.deepEqual(await page.evaluate(() => window.said), ['time']);
});

test('a hand-made window behaves the same, and a press beside it closes it', async (t) => {
    const page = await open(t);
    await page.getByRole('button', { name: 'Kinds' }).click();
    const dialog = page.getByRole('dialog', { name: 'Hand-made' });
    await dialog.waitFor();
    assert.equal(await focused(page), 'Hand-made');
    await press(page, 'Tab');
    assert.equal(await focused(page), 'One');
    await press(page, 'Tab');
    assert.equal(
        await focused(page),
        'One',
        'a group of radio buttons is one stop, here the only one',
    );
    await page.mouse.click(5, 5);
    await dialog.waitFor({ state: 'detached' });
    assert.equal(await focused(page), 'Kinds');
});

test('a menu opens on its first item, moves with the arrows and closes alone', async (t) => {
    const page = await open(t);
    await page.getByRole('button', { name: 'New circle' }).click();
    const button = page.getByRole('dialog').getByRole('button', { name: 'Options' });
    await button.focus();
    await press(page, 'Enter');
    assert.equal(await button.getAttribute('aria-expanded'), 'true');
    assert.equal(await focused(page), 'Edit');
    await press(page, 'ArrowDown');
    assert.equal(await focused(page), 'Delete');
    await press(page, 'ArrowDown');
    assert.equal(await focused(page), 'Edit');
    await press(page, 'Escape');
    await page.getByRole('menu').waitFor({ state: 'detached' });
    assert.equal(await focused(page), 'Options');
    assert.equal(await page.getByRole('dialog').count(), 1, 'the dialog stays');
    await press(page, 'Enter', 'End', 'Enter');
    assert.deepEqual(await page.evaluate(() => window.said), ['delete']);
    assert.equal(await focused(page), 'Options');
});

test('the browser notice is a dialog like the others: focus goes in and comes back', async (t) => {
    const page = await open(t);
    await page.getByRole('button', { name: 'Install' }).click();
    const notice = page.getByRole('dialog', { name: 'Install the app' });
    await notice.waitFor();
    assert.equal(await notice.getAttribute('aria-modal'), 'true');
    assert.ok(await notice.evaluate((dialog) => dialog.contains(document.activeElement)));
    assert.deepEqual(await notice.getByRole('listitem').allTextContents(), [
        'Open the menu.',
        'Choose Install.',
    ]);
    await press(page, 'Escape');
    await notice.waitFor({ state: 'detached' });
    assert.equal(await focused(page), 'Install');
});
