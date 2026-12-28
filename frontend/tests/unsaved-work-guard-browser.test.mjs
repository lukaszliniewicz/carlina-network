import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The one guard for unsaved work, in a real browser: a small editor under the app's own router,
// a link inside the app, a link of the surrounding site, Back, and reloading. The question is the
// real dialog.
const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-unsaved-work-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { BrowserRouter, Link, Route, Routes, useNavigate } from 'react-router';
                import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
                import { confirmLeaving, installUnsavedWorkGuard } from './src/shared/unsaved/unsavedWork.ts';
                import { useUnsavedWork } from './src/shared/unsaved/useUnsavedWork.ts';
                installUnsavedWorkGuard();
                function Editor() {
                    const [text, setText] = React.useState('');
                    const [saved, setSaved] = React.useState('');
                    const saves = new URLSearchParams(location.search).has('saves');
                    useUnsavedWork(text !== saved, saves
                        ? { confirmLeave: async () => { window.kept = text; setSaved(text); return true; } }
                        : {});
                    return <>
                        <label>Text <textarea value={text} onChange={(event) => setText(event.target.value)} /></label>
                        <button onClick={() => setSaved(text)}>Save</button>
                        <button onClick={async () => { window.answer = await confirmLeaving(); }}>Close</button>
                        <Link to="/network/groups">Groups</Link>
                        <a href="#help">Help</a>
                    </>;
                }
                function Views() {
                    const [text, setText] = React.useState('');
                    const navigate = useNavigate();
                    useUnsavedWork(text !== '', { addressMoves: true });
                    return <>
                        <label>Text <textarea value={text} onChange={(event) => setText(event.target.value)} /></label>
                        <Link to="/network/views?tab=other">Other view</Link>
                        <a href="/network/views?tab=third" onClick={(event) => { event.preventDefault(); void confirmLeaving().then((leave) => leave && navigate('/network/views?tab=third')); }}>Third view</a>
                    </>;
                }
                createRoot(document.getElementById('root')).render(<>
                    <BrowserRouter><Routes>
                        <Route path="/network/start" element={<Link to={'/network/edit' + location.search}>Open the editor</Link>} />
                        <Route path="/network/edit" element={<Editor />} />
                        <Route path="/network/groups" element={<p>List of groups</p>} />
                        <Route path="/network/views" element={<Views />} />
                    </Routes></BrowserRouter>
                    <FeedbackHost />
                </>);
            `,
            resolveDir: root,
            sourcefile: 'unsaved-work-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    server = createServer(async (request, response) => {
        const { pathname } = new URL(request.url, 'http://localhost');
        if (pathname === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        response.setHeader('Content-Type', 'text/html');
        response.end(
            pathname.startsWith('/network/')
                ? `<!doctype html><nav><a href="/library/">Library</a></nav><div id="root"></div><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script>`
                : `<!doctype html><h1>The Library</h1>`,
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
    await new Promise((resolve) => server.close(resolve));
    await rm(directory, { recursive: true, force: true });
});

async function openEditor(query = '') {
    const page = await browser.newPage();
    page.setDefaultTimeout(5000);
    const native = [];
    page.on('dialog', async (dialog) => {
        native.push(dialog.type());
        await dialog.dismiss();
    });
    await page.goto(`${origin}/network/start${query}`);
    await page.getByRole('link', { name: 'Open the editor' }).click();
    const write = () => page.getByLabel('Text').fill('Half a letter');
    const question = page.getByRole('alertdialog').or(page.getByRole('dialog'));
    const stay = () => question.getByRole('button', { name: 'Cancel' }).click();
    const leave = () => question.getByRole('button', { name: 'Leave without saving' }).click();
    const kept = async () =>
        assert.equal(await page.getByLabel('Text').inputValue(), 'Half a letter');
    return { page, native, write, question, stay, leave, kept };
}

test('a link in the app asks first, and leaves only when told to', async () => {
    const { page, write, question, stay, leave, kept } = await openEditor();
    await write();
    await page.getByRole('link', { name: 'Groups' }).click();
    await question.waitFor();
    await stay();
    await kept();
    assert.equal(new URL(page.url()).pathname, '/network/edit');

    await page.getByRole('link', { name: 'Groups' }).click();
    await leave();
    await page.getByText('List of groups').waitFor();
    assert.equal(await page.evaluate(() => performance.getEntriesByType('navigation').length), 1);
    await page.close();
});

test('a link of the surrounding site asks once, without a second question from the browser', async () => {
    const { page, native, write, question, stay, leave, kept } = await openEditor();
    await write();
    await page.getByRole('link', { name: 'Library' }).click();
    await question.waitFor();
    await stay();
    await kept();
    await page.getByRole('link', { name: 'Library' }).click();
    await leave();
    await page.getByRole('heading', { name: 'The Library' }).waitFor();
    assert.deepEqual(native, []);
    await page.close();
});

test('Back asks, and goes back when told to', async () => {
    const { page, write, question, stay, leave, kept } = await openEditor();
    await write();
    await page.evaluate(() => history.back());
    await question.waitFor();
    await stay();
    await kept();
    await page.getByLabel('Text').click();
    await page.evaluate(() => history.back());
    await leave();
    await page.getByRole('link', { name: 'Open the editor' }).waitFor();
    await page.close();
});

test('closing or reloading brings the question of the browser', async () => {
    const { page, native, write, kept } = await openEditor();
    await write();
    await page.reload({ timeout: 1500 }).catch(() => undefined);
    assert.deepEqual(native, ['beforeunload']);
    await kept();
    await page.close();
});

test('nothing is asked once the text is saved, or for a link within the page', async () => {
    const { page, native, write, question } = await openEditor();
    await write();
    await page.getByRole('link', { name: 'Help' }).click();
    assert.equal(await question.count(), 0);
    await page.getByRole('button', { name: 'Save' }).click();
    await page.getByRole('link', { name: 'Groups' }).click();
    await page.getByText('List of groups').waitFor();
    assert.deepEqual(native, []);
    await page.close();
});

test('an editor that saves by itself is asked to, instead of the member', async () => {
    const { page, write, question } = await openEditor('?saves');
    await write();
    await page.getByRole('link', { name: 'Groups' }).click();
    await page.getByText('List of groups').waitFor();
    assert.equal(await page.evaluate(() => window.kept), 'Half a letter');
    assert.equal(await question.count(), 0);
    await page.close();
});

test('a button that closes the editor can ask the same question', async () => {
    const { page, write, leave } = await openEditor();
    await write();
    await page.getByRole('button', { name: 'Close' }).click();
    await leave();
    await page.waitForFunction(() => window.answer === true);
    await page.close();
});

async function openViews() {
    const page = await browser.newPage();
    page.setDefaultTimeout(5000);
    await page.goto(`${origin}/network/views?tab=one`);
    const question = page.getByRole('alertdialog').or(page.getByRole('dialog'));
    const text = page.getByLabel('Text');
    return { page, question, text };
}

test('a link to another view of the same page asks when the editor holds its views', async () => {
    const { page, question, text } = await openViews();
    await text.fill('Half a letter');
    await page.getByRole('link', { name: 'Other view' }).click();
    await question.waitFor();
    await question.getByRole('button', { name: 'Cancel' }).click();
    assert.equal(new URL(page.url()).search, '?tab=one');
    assert.equal(await text.inputValue(), 'Half a letter');

    await page.getByRole('link', { name: 'Other view' }).click();
    await question.getByRole('button', { name: 'Leave without saving' }).click();
    await page.waitForURL(/tab=other/);
    await page.close();
});

test('Back to another view of the same page asks first, and goes back when told to', async () => {
    const { page, question, text } = await openViews();
    await page.getByRole('link', { name: 'Other view' }).click();
    await page.waitForURL(/tab=other/);
    await text.fill('Half a letter');
    // Not page.goBack(): it waits for a load that a cancelled move never brings.
    await page.evaluate(() => history.back());
    await question.waitFor();
    await question.getByRole('button', { name: 'Cancel' }).click();
    assert.equal(new URL(page.url()).search, '?tab=other');

    await page.evaluate(() => history.back());
    await question.getByRole('button', { name: 'Leave without saving' }).click();
    await page.waitForURL(/tab=one/);
    await page.close();
});

test('a move between views asks nothing while there is no unsaved text', async () => {
    const { page, question } = await openViews();
    await page.getByRole('link', { name: 'Other view' }).click();
    await page.waitForURL(/tab=other/);
    assert.equal(await question.count(), 0);
    await page.close();
});

test('a view link that asks before it leaves asks once, though the editor guards its links too', async () => {
    const { page, question, text } = await openViews();
    await text.fill('Half a letter');
    await page.getByRole('link', { name: 'Third view' }).click();
    await question.waitFor();
    await question.getByRole('button', { name: 'Leave without saving' }).click();
    await page.waitForURL(/tab=third/);
    assert.equal(await question.count(), 0);
    await page.close();
});
